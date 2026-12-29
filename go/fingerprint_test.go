package harmony

import (
	"context"
	"encoding/json"
	"errors"
	"strings"
	"testing"
)

// The RFC 4231 key and message, as a password hash, so the shared signature is the RFC's.
var (
	jefe    = []byte("Jefe")
	amina   = &HostUser{ID: "1", Password: "what do ya want for nothing?"}
	shared  = "5bdcc146bf60754e6a042426089575c75a003f089d2739839dec58b964ec3843"
	goStyle = "ce3960e988e9a9776b826fa6fc027505c6c858764d5a2544df381e85a499e6de"
)

func TestTheSharedFingerprintIsPHPs(t *testing.T) {
	if got := sharedFingerprint(jefe, amina); got != shared {
		t.Error(got)
	}
}

func TestTheGoFingerprintIsLaravelGos(t *testing.T) {
	if got := goFingerprint(jefe, amina); got != goStyle {
		t.Error(got)
	}
	// A remember token with Laravel Go's generation prefix is signed with it.
	token := "abcdefghijklmnopqrst:rest"
	withGeneration := &HostUser{ID: "1", Password: amina.Password, RememberToken: &token}
	if got := goFingerprint(jefe, withGeneration); got != "72b6b980a73fe2eaf90414909b82d2f193772476ca8f475fcb81150fe02dd966" {
		t.Error(got)
	}
	// A prefix of another length isn't a generation.
	other := "abc:rest"
	if got := goFingerprint(jefe, &HostUser{ID: "1", Password: amina.Password, RememberToken: &other}); got != goStyle {
		t.Error(got)
	}
}

func TestOnlyAValidFingerprintIsConverted(t *testing.T) {
	current, old := []byte("current"), jefe
	keys := [][]byte{current, old}

	got, ok := convertFingerprint(keys, amina, shared, intoGo)
	if !ok || got != goFingerprint(current, amina) {
		t.Errorf("signed with the old key: %q %t", got, ok)
	}
	got, ok = convertFingerprint(keys, amina, goFingerprint(old, amina), intoShared)
	if !ok || got != sharedFingerprint(current, amina) {
		t.Errorf("back: %q %t", got, ok)
	}

	brian := &HostUser{ID: "2", Password: "another hash"}
	for name, try := range map[string]struct {
		user        *HostUser
		fingerprint string
		direction   direction
	}{
		"another user's":             {brian, shared, intoGo},
		"changed":                    {amina, shared[:63] + "0", intoGo},
		"cut short":                  {amina, shared[:40], intoGo},
		"empty":                      {amina, "", intoGo},
		"signed with an unknown key": {amina, sharedFingerprint([]byte("unknown"), amina), intoGo},
		"already Go's":               {amina, goStyle, intoGo},
		"already shared":             {amina, shared, intoShared},
		"no user":                    {nil, shared, intoGo},
	} {
		if got, ok := convertFingerprint(keys, try.user, try.fingerprint, try.direction); ok || got != "" {
			t.Errorf("%s: converted to %q", name, got)
		}
	}
}

func find(users ...*HostUser) lookup {
	return func(_ context.Context, id string) (*HostUser, error) {
		for _, u := range users {
			if string(u.ID) == id {
				return u, nil
			}
		}

		return nil, nil
	}
}

func login(t *testing.T, payload []byte) (id, fingerprint string) {
	t.Helper()
	var data struct {
		Auth struct {
			Web struct{ ID, Fingerprint string }
		} `json:"_auth"`
	}
	if err := json.Unmarshal(payload, &data); err != nil {
		t.Fatal(err)
	}

	return data.Auth.Web.ID, data.Auth.Web.Fingerprint
}

func TestTheSessionsLoginIsConverted(t *testing.T) {
	keys := [][]byte{jefe}
	payload := []byte(`{"_auth":{"web":{"id":"1","fingerprint":"` + shared + `"}},"big":12345678901234567890,"_token":"t"}`)

	native, err := convertSession(context.Background(), payload, keys, find(amina), intoGo)
	if err != nil {
		t.Fatal(err)
	}
	if id, fingerprint := login(t, native); id != "1" || fingerprint != goStyle {
		t.Fatalf("%s %s", id, fingerprint)
	}
	if !json.Valid(native) || !contains(native, `"big":12345678901234567890`) || !contains(native, `"_token":"t"`) {
		t.Errorf("the rest changed: %s", native)
	}
	back, err := convertSession(context.Background(), native, keys, find(amina), intoShared)
	if err != nil {
		t.Fatal(err)
	}
	if _, fingerprint := login(t, back); fingerprint != shared {
		t.Error(fingerprint)
	}

	// Without a valid login, the session is as it was: the guard refuses the login itself.
	for _, unchanged := range []string{
		`{"_token":"t"}`,
		`{"_auth":{"web":{"id":"2","fingerprint":"` + shared + `"}}}`,
		`{"_auth":{"web":{"id":"1","fingerprint":"bad"}}}`,
		`{"_auth":{"web":{"id":"1"}}}`,
		`{"_auth":{"web":{"id":1,"fingerprint":"` + shared + `"}}}`,
		`{"_auth":"web"}`,
		`not json`,
	} {
		got, err := convertSession(context.Background(), []byte(unchanged), keys, find(amina), intoGo)
		if err != nil || string(got) != unchanged {
			t.Errorf("%s became %s (%v)", unchanged, got, err)
		}
	}

	failing := func(context.Context, string) (*HostUser, error) { return nil, errors.New("down") }
	if _, err := convertSession(context.Background(), payload, keys, failing, intoGo); err == nil {
		t.Error("a failed lookup was ignored")
	}
}

func TestRememberCookiesAreConverted(t *testing.T) {
	keys := [][]byte{jefe}
	value := `{"id":"1","token":"secret","fingerprint":"` + shared + `","expires":1700000000}`

	native, err := convertRemember(context.Background(), value, keys, find(amina), intoGo)
	if err != nil {
		t.Fatal(err)
	}
	var cookie struct {
		ID, Token, Fingerprint string
		Expires                int64
	}
	if err := json.Unmarshal([]byte(native), &cookie); err != nil {
		t.Fatal(err)
	}
	if cookie.ID != "1" || cookie.Token != "secret" || cookie.Fingerprint != goStyle || cookie.Expires != 1700000000 {
		t.Errorf("%+v", cookie)
	}
	back, err := convertRemember(context.Background(), native, keys, find(amina), intoShared)
	if err != nil || !contains([]byte(back), `"fingerprint":"`+shared+`"`) {
		t.Errorf("%s %v", back, err)
	}

	for _, unchanged := range []string{
		`{"id":"2","token":"secret","fingerprint":"` + shared + `","expires":1}`,
		`{"id":"1","token":"secret","fingerprint":"bad","expires":1}`,
		`{"id":"1"}`, `null`, `{`, ``,
	} {
		got, err := convertRemember(context.Background(), unchanged, keys, find(amina), intoGo)
		if err != nil || got != unchanged {
			t.Errorf("%s became %s (%v)", unchanged, got, err)
		}
	}
}

func contains(haystack []byte, needle string) bool {
	return strings.Contains(string(haystack), needle)
}
