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
