package harmony

import (
	"testing"
	"time"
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
