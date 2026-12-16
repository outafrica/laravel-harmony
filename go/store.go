package harmony

import (
	"cmp"
	"context"
	"strings"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/session"
)

const table = "harmony_sessions"

// Package registers the "harmony" session driver, which uses the database, and
// "harmony-redis".
type Package struct{}

func New() *Package { return &Package{} }

func (*Package) Register(app *laravel.Registrar) error {
	if err := setUserIDs(app.Env().String("HARMONY_USER_IDS", "number")); err != nil {
		return err
	}
	if err := setTokens(app.Env()); err != nil {
		return err
	}
	allowedUsers = app.Env().String("HARMONY_ALLOWED_USERS", "")
	// Inside EncryptCookies, and outside the app's auth.Session.
	app.Middleware(func(m *laravel.Middleware) { m.Web.Append(rememberExpiry{}) })
	app.Migrations(db.Migration{Name: "2026_12_12_000000_create_harmony_sessions_table", Run: createTable})
	config := app.Config().Session
	codec := codec{encrypted: config.Encrypt}
	app.SessionStore("harmony", &store{codec, config.Connection, config.Lifetime})
	app.SessionStore("harmony-redis", &redisStore{codec, cmp.Or(config.Connection, "default"), config.Lifetime})

	return nil
}

type store struct {
	codec
	// connection is SESSION_CONNECTION, or "" for the default database.
	connection string
	lifetime   time.Duration
}

func (s *store) query(ctx context.Context) *db.Query {
	if s.connection != "" {
		ctx = db.Connection(ctx, s.connection)
	}

	return db.Table(table).On(db.From(ctx).Writer())
}

func (s *store) Read(ctx context.Context, id string) ([]byte, error) {
	type row struct{ Payload string }
	rows, err := s.query(ctx).Select("payload").
		Where("id", "=", id).
		Where("last_activity", ">=", time.Now().Add(-s.lifetime).Unix()).
		Get[row](ctx)
	if err != nil || len(rows) == 0 {
		return nil, err
	}

	return s.decode(ctx, []byte(rows[0].Payload))
}

func (s *store) Write(ctx context.Context, id string, payload []byte, write session.Write) error {
	shared, err := s.encode(ctx, payload)
	if err != nil {
		return err
	}
	row := db.Values{
		"payload":    string(shared),
		"user_id":    nullable(write.UserID),
		"ip_address": nullable(write.IP),
		// MySQL and PostgreSQL refuse bytes that aren't valid text.
		"user_agent":    nullable(strings.ToValidUTF8(write.UserAgent, "\uFFFD")),
		"last_activity": time.Now().Unix(),
	}
	if write.Existing {
		_, err := s.query(ctx).Where("id", "=", id).Update(ctx, row)

		return err
	}
	row["id"] = id
	_, err = s.query(ctx).Upsert(ctx, []db.Values{row}, []string{"id"}, nil)

	return err
}

func (s *store) Destroy(ctx context.Context, id string) error {
	_, err := s.query(ctx).Where("id", "=", id).Delete(ctx)

	return err
}

func (s *store) DestroyOthers(ctx context.Context, userID, except string) error {
	_, err := s.query(ctx).Where("user_id", "=", userID).Where("id", "<>", except).Delete(ctx)

	return err
}

func (s *store) CollectGarbage(ctx context.Context) error {
	_, err := s.query(ctx).Where("last_activity", "<", time.Now().Add(-s.lifetime).Unix()).Delete(ctx)

	return err
}

func nullable(value string) any {
	if value == "" {
		return nil
	}

	return value
}
