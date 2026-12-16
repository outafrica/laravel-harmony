package harmony

import (
	"errors"
	"net/http"
	"net/http/httptest"
	"testing"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/session"
	"go.laravel.com/web"
)

func TestRememberCookiesExpire(t *testing.T) {
	now := time.Unix(1_000, 0)
	for value, want := range map[string]bool{
		`{"id":"1","expires":1001}`: true, `{"id":"1","expires":1000}`: false, `{"id":"1","expires":-1}`: false,
		`{"id":"1","expires":"1001"}`: false, `{"id":"1","expires":1001.5}`: false, `{"id":"1","expires":null}`: false,
		`{"id":"1"}`: false, `[]`: false, `null`: false, `{`: false, ``: false,
	} {
		if got := remembers(value, now); got != want {
			t.Errorf("%s: got %t", value, got)
		}
	}
	if got := withExpiry(`{"id":"1"}`, now); got != `{"expires":1000,"id":"1"}` {
		t.Error(got)
	}
	for _, unchanged := range []string{`{"id":"1","expires":5}`, `null`, `{`, ``} {
		if got := withExpiry(unchanged, now); got != unchanged {
			t.Errorf("%s became %s", unchanged, got)
		}
	}
}

func TestAuthSessionMustRunAfterTheExpiryCheck(t *testing.T) {
	next := func(*web.Request) *web.Response { return web.Text("ok") }
	request := func(acting, stored string) *web.Request {
		r := web.NewRequest(httptest.NewRequest(http.MethodGet, "/", nil))
		r.SetSession(session.New(session.NewID(), nil))
		if stored != "" {
			r.Session().Put(session.UserIDKey, stored)
		}
		if acting != "" {
			r = r.WithContext(auth.WithUser(r.Context(), &HostUser{ID: UserID(acting)}))
		}

		return r
	}

	// auth.Session ran first and logged in the session's user.
	r := request("1", "1")
	if res := (rememberExpiry{}).Handle(r, next); !errors.Is(res.Cause(), errWrongOrder) {
		t.Fatalf("got %d", res.Status)
	}
	if r.Session().Has(session.UserIDKey) {
		t.Error("the session kept its user")
	}

	// In the right order, or with a user from auth.WithUser, nothing changes.
	for _, c := range [][2]string{{"", ""}, {"", "1"}, {"1", ""}, {"2", "1"}} {
		if res := (rememberExpiry{}).Handle(request(c[0], c[1]), next); res.Cause() != nil {
			t.Errorf("%v: %v", c, res.Cause())
		}
	}
}
