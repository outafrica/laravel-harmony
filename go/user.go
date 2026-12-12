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
func (u HostUser) AuthPassword() string   { return u.Password }
func (u HostUser) AuthRememberToken() string {
	if u.RememberToken == nil {
		return ""
	}

	return *u.RememberToken
}

type users struct{ auth.ModelUsers[HostUser] }

func (u users) Find(ctx context.Context, id string) (*HostUser, error) {
	if !validID(id) {
		return nil, nil
	}

	return u.ModelUsers.Find(ctx, id)
}

// Users finds the host's users, for laravel.Options.Users.
func Users() laravel.UserProvider { return laravel.Users[HostUser](users{}) }
