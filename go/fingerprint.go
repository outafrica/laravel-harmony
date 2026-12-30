package harmony

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/binary"
	"encoding/hex"
	"encoding/json"
	"strings"
)

// A login's fingerprint signs the user's password hash, so a new password ends
// every login. PHP and Laravel Rust sign the hash alone, and that is what
// sessions and remember cookies hold. Laravel Go 0.6 and later sign the hash
// and a two-factor identity, each after its length, so this package converts
// the fingerprint as Laravel Go reads and writes them. It converts only a
// fingerprint that is valid for the user: any other is left for the guard to
// refuse.

type direction bool

const (
	intoGo     direction = true
	intoShared direction = false
)

// lookup finds a user by ID, or returns nil.
type lookup func(ctx context.Context, id string) (*HostUser, error)

func findUser(ctx context.Context, id string) (*HostUser, error) {
	return users{}.Find(ctx, id)
}

// generationLength is the length of the prefix that Laravel Go's two-factor
// login puts before a colon in remember tokens.
const generationLength = 20

func sharedFingerprint(key []byte, user *HostUser) string {
	mac := hmac.New(sha256.New, key)
	mac.Write([]byte(user.AuthPassword()))

	return hex.EncodeToString(mac.Sum(nil))
}

func goFingerprint(key []byte, user *HostUser) string {
	mac := hmac.New(sha256.New, key)
	for _, part := range [][]byte{[]byte(user.AuthPassword()), twoFactorIdentity(user)} {
		mac.Write(binary.BigEndian.AppendUint32(nil, uint32(len(part))))
		mac.Write(part)
	}

	return hex.EncodeToString(mac.Sum(nil))
}

// twoFactorIdentity is what Laravel Go signs for a user without two-factor
// credentials, as the host's users are: the remember token's generation, or
// nothing.
func twoFactorIdentity(user *HostUser) []byte {
	generation, _, ok := strings.Cut(user.AuthRememberToken(), ":")
	if !ok || len(generation) != generationLength {
		return nil
	}

	return []byte(generation)
}

// convertFingerprint returns the fingerprint in the other format, signed with
// the current key, when it is valid for the user under any of the keys.
func convertFingerprint(keys [][]byte, user *HostUser, fingerprint string, d direction) (string, bool) {
	if user == nil || len(keys) == 0 {
		return "", false
	}
	from, to := sharedFingerprint, goFingerprint
	if d == intoShared {
		from, to = goFingerprint, sharedFingerprint
	}
	for _, key := range keys {
		if hmac.Equal([]byte(from(key, user)), []byte(fingerprint)) {
			return to(keys[0], user), true
		}
	}

	return "", false
}

// convertFields converts the fingerprint in fields, which hold the user's
// "id" and "fingerprint", and reports whether it did.
func convertFields(ctx context.Context, fields map[string]any, keys [][]byte, find lookup, d direction) (bool, error) {
	id, _ := fields["id"].(string)
	fingerprint, _ := fields["fingerprint"].(string)
	if id == "" || fingerprint == "" {
		return false, nil
	}
	user, err := find(ctx, id)
	if err != nil {
		return false, err
	}
	converted, ok := convertFingerprint(keys, user, fingerprint, d)
	if ok {
		fields["fingerprint"] = converted
	}

	return ok, nil
}

// object reads a JSON object, keeping its numbers as they are written.
func object(value []byte) map[string]any {
	decoder := json.NewDecoder(bytes.NewReader(value))
	decoder.UseNumber()
	var data map[string]any
	if decoder.Decode(&data) != nil || decoder.More() {
		return nil
	}

	return data
}

// convertSession converts the login in a session, in the shared layout.
func convertSession(ctx context.Context, payload []byte, keys [][]byte, find lookup, d direction) ([]byte, error) {
	data := object(payload)
	guards, _ := data["_auth"].(map[string]any)
	login, _ := guards["web"].(map[string]any)
	if login == nil {
		return payload, nil
	}
	if ok, err := convertFields(ctx, login, keys, find, d); err != nil || !ok {
		return payload, err
	}

	return json.Marshal(data)
}

// convertRemember converts a remember cookie's value.
func convertRemember(ctx context.Context, value string, keys [][]byte, find lookup, d direction) (string, error) {
	cookie := object([]byte(value))
	if cookie == nil {
		return value, nil
	}
	if ok, err := convertFields(ctx, cookie, keys, find, d); err != nil || !ok {
		return value, err
	}
	converted, err := json.Marshal(cookie)

	return string(converted), err
}
