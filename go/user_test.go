package harmony

import (
	"strings"
	"testing"
)

func TestOnlyExactIDsAreAccepted(t *testing.T) {
	defer setUserIDs("number")
	good := map[string]string{"number": "42", "uuid": "0190a3f2-7c1e-7abc-8def-0123456789ab", "ulid": "01j1hz5k8v6m3n9p2q4r7s0t1w"}
	bad := []string{"", "0", "-1", "01", "1 ", "+1", "1abc", "1\n", "9999999999999999999999",
		strings.ToUpper(good["uuid"]), good["uuid"] + "\n", "{" + good["uuid"] + "}", good["ulid"] + "\n", "81j1hz5k8v6m3n9p2q4r7s0t1w"}
	for kind, id := range good {
		if err := setUserIDs(kind); err != nil {
			t.Fatal(err)
		}
		for other, otherID := range good {
			if validID(otherID) != (other == kind) {
				t.Errorf("%s: wrong answer for %q", kind, id)
			}
		}
		for _, id := range bad {
			if validID(id) {
				t.Errorf("%s: accepted %q", kind, id)
			}
		}
	}
	if setUserIDs("text") == nil {
		t.Error("accepted an unknown kind")
	}
}

func TestUsersWithoutAPasswordAreSignedWithTheirID(t *testing.T) {
	for _, try := range []struct {
		user HostUser
		want string
	}{
		{HostUser{ID: "1", Password: "$2y$12$hash"}, "$2y$12$hash"},
		{HostUser{ID: "1"}, "harmony-no-password:1"},
		{HostUser{ID: "2"}, "harmony-no-password:2"},
	} {
		if got := try.user.AuthPassword(); got != try.want {
			t.Errorf("%+v: got %q, want %q", try.user.ID, got, try.want)
		}
	}
}
