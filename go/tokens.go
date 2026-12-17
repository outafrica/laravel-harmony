package harmony

import (
	"context"
	"crypto"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/subtle"
	"crypto/x509"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"os"
	"slices"
	"strconv"
	"strings"
	"sync/atomic"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/web"
)

// tokenSettings say which API tokens belong to the host's users.
type tokenSettings struct {
	// userModel and userProvider are what Sanctum and Passport call the users
	// table. Tokens of any other kind of user are refused: their IDs may be
	// the same as a host user's.
	userModel    string
	userProvider string
	// expiration is Sanctum's own limit on a token's age, or 0.
	expiration  time.Duration
	clock       clock
	passportKey *rsa.PublicKey
}

var tokens atomic.Pointer[tokenSettings]

func setTokens(env *config.Env) error {
	minutes, err := strconv.Atoi(env.String("SANCTUM_EXPIRATION", "0"))
	if err != nil || minutes < 0 {
		return errors.New("harmony: SANCTUM_EXPIRATION must be a number of minutes")
	}
	key, err := publicKey(env.String("PASSPORT_PUBLIC_KEY", ""))
	if err != nil {
		return err
	}
	clock, err := newClock(env)
	if err != nil {
		return err
	}
	tokens.Store(&tokenSettings{
		userModel:    env.String("HARMONY_USER_MODEL", `App\Models\User`),
		userProvider: env.String("HARMONY_USER_PROVIDER", "users"),
		expiration:   time.Duration(minutes) * time.Minute,
		clock:        clock,
		passportKey:  key,
	})

	return nil
}

// publicKey reads PASSPORT_PUBLIC_KEY as Passport does: the key itself, in
// which \n may stand for a line break, or file:// and the path of one.
func publicKey(setting string) (*rsa.PublicKey, error) {
	if setting == "" {
		return nil, nil
	}
	text := []byte(strings.ReplaceAll(setting, `\n`, "\n"))
	if path, ok := strings.CutPrefix(setting, "file://"); ok {
		var err error
		if text, err = os.ReadFile(path); err != nil {
			return nil, fmt.Errorf("harmony: PASSPORT_PUBLIC_KEY: %w", err)
		}
	}
	if block, _ := pem.Decode(text); block != nil {
		if key, err := x509.ParsePKIXPublicKey(block.Bytes); err == nil {
			if key, ok := key.(*rsa.PublicKey); ok {
				// The same floor as Rust's ring. Passport makes 4096-bit keys.
				if key.N.BitLen() < 2048 {
					return nil, errors.New("harmony: PASSPORT_PUBLIC_KEY is shorter than 2048 bits")
				}

				return key, nil
			}
		}
	}

	return nil, errors.New("harmony: PASSPORT_PUBLIC_KEY isn't an RSA public key")
}

// Sanctum finds the user of a request's Sanctum token. The token must have
// every one of the abilities. Use it with auth.Via:
//
//	route.Middleware(auth.Via(harmony.Sanctum("orders:read"))).Get("/orders", orders)
func Sanctum(abilities ...string) func(r *web.Request) (*HostUser, error) {
	return func(r *web.Request) (*HostUser, error) {
		token, err := sanctumToken(r, r.BearerToken())
		if err != nil || token == nil {
			return nil, err
		}

		var has []string
		if token.Abilities != nil {
			_ = json.Unmarshal([]byte(*token.Abilities), &has) // A damaged list allows nothing.
		}

		return owner(r, token.TokenableID, has, abilities, func() error {
			_, err := db.Table("personal_access_tokens").WhereEq("id", token.ID).
				Update(r, db.Values{"last_used_at": tokens.Load().clock.write(r, time.Now())})

			return err
		})
	}
}

// Passport finds the user of a request's Passport token. The token must have
// every one of the scopes. Use it with auth.Via:
//
//	route.Middleware(auth.Via(harmony.Passport("orders:read"))).Get("/orders", orders)
func Passport(scopes ...string) func(r *web.Request) (*HostUser, error) {
	return func(r *web.Request) (*HostUser, error) {
		settings := tokens.Load()
		if settings == nil || settings.passportKey == nil {
			return nil, errors.New("harmony: set PASSPORT_PUBLIC_KEY to accept Passport's tokens")
		}
		token, ok := readPassportToken(settings.passportKey, r.BearerToken(), time.Now())
		if !ok {
			return nil, nil
		}

		// The signature says who the token was given to. The tables say
		// whether it, or the app that holds it, has been revoked since.
		type row struct {
			UserID   *UserID
			Provider *string
		}
		rows, err := db.Table("oauth_access_tokens").On(db.From(r).Writer()).
			Join("oauth_clients", "oauth_clients.id", "=", "oauth_access_tokens.client_id").
			Select("oauth_access_tokens.user_id", "oauth_clients.provider").
			WhereEq("oauth_access_tokens.id", token.ID).
			WhereEq("oauth_access_tokens.revoked", false).
			WhereEq("oauth_clients.revoked", false).
			Get[row](r)
		if err != nil || len(rows) != 1 || rows[0].UserID == nil || string(*rows[0].UserID) != token.Subject {
			return nil, err
		}
		if provider := rows[0].Provider; provider != nil && *provider != settings.userProvider {
			return nil, nil
		}

		return owner(r, *rows[0].UserID, token.Scopes, scopes, nil)
	}
}

// owner returns the token's user, after checking what the token may do.
func owner(r *web.Request, id UserID, has, needs []string, used func() error) (*HostUser, error) {
	user, err := (users{}).Find(r, string(id))
	if err != nil || user == nil {
		return nil, err
	}
	if used != nil {
		if err := used(); err != nil {
			return nil, err
		}
	}
	if !hasAll(has, needs) {
		return nil, auth.Deny("This token isn't allowed to do that.")
	}

	return user, nil
}

func hasAll(has, needs []string) bool {
	return slices.Contains(has, "*") || !slices.ContainsFunc(needs, func(need string) bool { return !slices.Contains(has, need) })
}

type personalToken struct {
	ID            int64
	TokenableType string
	TokenableID   UserID
	Token         string
	Abilities     *string
	CreatedAt     *time.Time
	ExpiresAt     *time.Time
}

// sanctumToken returns the host user's token that text belongs to, or nil. It
// is "id|secret", or only the secret.
func sanctumToken(ctx context.Context, text string) (*personalToken, error) {
	settings := tokens.Load()
	if text == "" || settings == nil {
		return nil, nil
	}
	query := db.Table("personal_access_tokens").On(db.From(ctx).Writer())
	number, secret, split := strings.Cut(text, "|")
	if !split {
		secret = text
	}
	sum := sha256.Sum256([]byte(secret))
	hash := hex.EncodeToString(sum[:])
	if split {
		id, err := strconv.ParseInt(number, 10, 64)
		if err != nil || id < 1 || secret == "" {
			return nil, nil
		}
		query = query.WhereEq("id", id)
	} else {
		query = query.WhereEq("token", hash)
	}
	rows, err := query.WhereEq("tokenable_type", settings.userModel).
		Select("id", "tokenable_type", "tokenable_id", "token", "abilities", "created_at", "expires_at").
		Get[personalToken](ctx)
	if err != nil || len(rows) != 1 {
		return nil, err
	}

	token, now := rows[0], time.Now()
	// A database may ignore the difference between capital and small letters.
	if subtle.ConstantTimeCompare([]byte(token.Token), []byte(hash)) != 1 || token.TokenableType != settings.userModel {
		return nil, nil
	}
	if token.ExpiresAt != nil {
		if ends, err := settings.clock.read(ctx, *token.ExpiresAt); err != nil || !ends.After(now) {
			return nil, err
		}
	}
	if settings.expiration > 0 {
		if token.CreatedAt == nil {
			return nil, nil
		}
		if made, err := settings.clock.read(ctx, *token.CreatedAt); err != nil || !made.Add(settings.expiration).After(now) {
			return nil, err
		}
	}

	return &token, nil
}

type passportToken struct {
	ID        string   `json:"jti"`
	Subject   string   `json:"sub"`
	Scopes    []string `json:"scopes"`
	Expires   *float64 `json:"exp"`
	NotBefore float64  `json:"nbf"`
}

// readPassportToken checks the token's signature and dates. It only knows the
// one algorithm that Passport uses, so the token can't choose a weaker one.
func readPassportToken(key *rsa.PublicKey, text string, now time.Time) (token passportToken, ok bool) {
	parts := strings.Split(text, ".")
	if len(parts) != 3 {
		return token, false
	}
	var decoded [3][]byte
	for i, part := range parts {
		var err error
		if decoded[i], err = base64.RawURLEncoding.Strict().DecodeString(part); err != nil {
			return token, false
		}
	}
	var header struct {
		Algorithm string `json:"alg"`
	}
	if json.Unmarshal(decoded[0], &header) != nil || header.Algorithm != "RS256" {
		return token, false
	}
	hash := sha256.Sum256([]byte(parts[0] + "." + parts[1]))
	if rsa.VerifyPKCS1v15(key, crypto.SHA256, hash[:], decoded[2]) != nil || json.Unmarshal(decoded[1], &token) != nil {
		return token, false
	}
	seconds := float64(now.UnixMicro()) / 1e6

	return token, token.ID != "" && token.Subject != "" && token.Expires != nil && *token.Expires > seconds && token.NotBefore <= seconds
}
