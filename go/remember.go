package harmony

import (
	"encoding/json"
	"errors"
	"net/http"
	"slices"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/session"
	"go.laravel.com/web"
)

const rememberCookie = "remember_web"

// rememberExpiry puts the expiry date in "remember me" cookies and refuses
// those without one. Laravel Go 0.3 leaves this to the browser, so a copied
// cookie would work until the user logs out.
type rememberExpiry struct{}

func (rememberExpiry) Handle(r *web.Request, next web.Next) *web.Response {
	if loggedInFirst(r) {
		// The cookie may already have logged someone in, expired or not.
		r.Session().Invalidate()

		return web.Fail(errWrongOrder)
	}
	r.SetCookies(slices.DeleteFunc(slices.Clone(r.Cookies()), func(c *http.Cookie) bool {
		return c.Name == rememberCookie && !remembers(c.Value, time.Now())
	}))

	res := next(r)

	cookies := res.Cookies()
	for i, c := range cookies {
		if c.Name == rememberCookie && c.MaxAge > 0 {
			dated := *c
			dated.Value = withExpiry(c.Value, time.Now().Add(time.Duration(c.MaxAge)*time.Second))
			cookies[i] = &dated
		}
	}

	return res
}

var errWrongOrder = errors.New("harmony: auth.Session ran before the check of \"remember me\" expiry, so an expired cookie could log in: add it to m.Web with Append")

// loggedInFirst reports whether auth.Session already ran and logged in the
// session's user. A user set with auth.WithUser, as tests do, doesn't count,
// since it isn't in the session.
func loggedInFirst(r *web.Request) bool {
	if !r.HasSession() {
		return false
	}
	id := auth.ID(r.Context())
	stored, _ := r.Session().Value[string](session.UserIDKey)

	return id != "" && id == stored
}

// remembers reports whether a cookie says that it expires after now.
func remembers(value string, now time.Time) bool {
	var cookie struct {
		Expires int64 `json:"expires"`
	}

	return json.Unmarshal([]byte(value), &cookie) == nil && cookie.Expires > now.Unix()
}

// withExpiry adds the date to a cookie that has none.
func withExpiry(value string, at time.Time) string {
	var cookie map[string]any
	if json.Unmarshal([]byte(value), &cookie) != nil || cookie == nil || cookie["expires"] != nil {
		return value
	}
	cookie["expires"] = at.Unix()
	dated, err := json.Marshal(cookie)
	if err != nil {
		return value
	}

	return string(dated)
}
