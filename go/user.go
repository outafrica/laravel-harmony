package harmony

import (
	"context"
	"database/sql/driver"
	"fmt"
	"regexp"
	"strconv"
	"sync/atomic"

	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/schema"
)

// userIDs is how the host's users table numbers its rows: number, uuid or
// ulid. Register sets it from HARMONY_USER_IDS.
var userIDs atomic.Value

var (
	uuid = regexp.MustCompile(`^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$`)
	ulid = regexp.MustCompile(`^[0-7][0-9a-hjkmnp-tv-zA-HJKMNP-TV-Z]{25}$`)
)

func setUserIDs(kind string) error {
	switch kind {
	case "number", "uuid", "ulid":
		userIDs.Store(kind)

		return nil
	}

	return fmt.Errorf("harmony: HARMONY_USER_IDS is %q, but must be number, uuid or ulid", kind)
}

// validID reports whether id is written exactly as the host's IDs are. A
// database is less strict: MySQL finds user 1 for "1abc", and PostgreSQL
// fails the query.
func validID(id string) bool {
	switch userIDs.Load() {
	case "uuid":
		return uuid.MatchString(id)
	case "ulid":
		return ulid.MatchString(id)
	}
	number, err := strconv.ParseInt(id, 10, 64)

	return err == nil && number > 0 && strconv.FormatInt(number, 10) == id
}

// UserID is the host's user ID as text, whether its table uses numbers, UUIDs
// or ULIDs.
type UserID string

// Scan reads the ID from the users table.
func (id *UserID) Scan(value any) error {
	switch value := value.(type) {
	case int64:
		*id = UserID(strconv.FormatInt(value, 10))
	case string:
		*id = UserID(value)
	case []byte:
		*id = UserID(value)
	default:
		return fmt.Errorf("harmony: a user ID can't be a %T", value)
	}

	return nil
}

// Value sends the ID as the type its column has.
func (id UserID) Value() (driver.Value, error) {
	switch userIDs.Load() {
	case "uuid", "ulid":
		return string(id), nil
	}

	return strconv.ParseInt(string(id), 10, 64)
}

// HostUser is the host application's user, as its users table stores it.
type HostUser struct {
	ID            UserID  `json:"id"`
	Name          string  `json:"name"`
	Email         string  `json:"email"`
	Password      string  `json:"-"`
	RememberToken *string `json:"-"`
}

var _ auth.Authenticatable = HostUser{}

func (HostUser) TableName() string        { return "users" }
func (u HostUser) AuthIdentifier() string { return string(u.ID) }

// AuthPassword is what Laravel Go signs a login with: the password's hash. Users
// without a password would all share one signature, so they each get a value
// made from their ID. It is no bcrypt hash, so no password matches it. PHP and
// Rust use the same value.
func (u HostUser) AuthPassword() string {
	if u.Password == "" {
		return noPassword + string(u.ID)
	}

	return u.Password
}

// noPassword is signed with a user's ID in place of an empty password hash.
const noPassword = "harmony-no-password:"

func (u HostUser) AuthRememberToken() string {
	if u.RememberToken == nil {
		return ""
	}

	return *u.RememberToken
}

type users struct{ auth.ModelUsers[HostUser] }

// allowedUsers is HARMONY_ALLOWED_USERS: the view or table that lists who may
// log in. Without it, a view named defaultView still counts.
var allowedUsers string

const defaultView = "harmony_allowed_users"

// rules says which users may log in, as the database showed at the first lookup.
type rules struct {
	softDeletes bool
	allowed     string
}

var known atomic.Pointer[rules]

func readRules(ctx context.Context) (*rules, error) {
	found := &rules{allowed: allowedUsers}
	var err error
	if found.softDeletes, err = schema.HasColumn(ctx, "users", "deleted_at"); err != nil || found.allowed != "" {
		return found, err
	}
	if has, err := schema.HasColumn(ctx, defaultView, "id"); err != nil {
		return nil, err
	} else if has {
		found.allowed = defaultView
	}

	return found, nil
}

// first finds a user, and leaves out those that PHP only marked as deleted and
// those that the view of allowed users doesn't list.
func first(ctx context.Context, column string, value any) (*HostUser, error) {
	rules := known.Load()
	if rules == nil {
		var err error
		if rules, err = readRules(ctx); err != nil {
			return nil, err
		}
	}
	query := db.Table("users").Select("id", "name", "email", "password", "remember_token").Where(column, "=", value)
	if rules.softDeletes {
		query = query.WhereNull("deleted_at")
	}
	if rules.allowed != "" {
		query = query.WhereIn("id", db.Table(rules.allowed).Select("id"))
	}
	user, err := query.First[HostUser](ctx)
	found, err := auth.Found(&user, err)
	if err == nil {
		known.Store(rules)
	}

	return found, err
}

func (users) Find(ctx context.Context, id string) (*HostUser, error) {
	if !validID(id) {
		return nil, nil
	}

	return first(ctx, "id", UserID(id))
}

func (users) FindForLogin(ctx context.Context, login string) (*HostUser, error) {
	return first(ctx, "email", login)
}

func (users) FindByEmail(ctx context.Context, email string) (*HostUser, error) {
	return first(ctx, "email", email)
}

// Users finds the host's users, for laravel.Options.Users.
func Users() laravel.UserProvider { return laravel.Users[HostUser](users{}) }
