package harmony

import (
	"encoding/json"
	"reflect"
	"testing"
)

const example = `{"_token":"t","_flash":{"new":[],"old":["errors"]},"_previous":{"url":"http://a.test"},"_auth":{"web":{"id":"42","fingerprint":"f"}},"errors":{"default":{"format":":message","messages":{"email":["Bad."]}}},"note":"hi"}`

func TestRoundTrip(t *testing.T) {
	encoded, err := toNative([]byte(example))
	if err != nil {
		t.Fatal(err)
	}
	back, err := toShared(encoded)
	if err != nil {
		t.Fatal(err)
	}
	var want, got any
	json.Unmarshal([]byte(example), &want)
	json.Unmarshal(back, &got)
	if !reflect.DeepEqual(want, got) {
		t.Fatalf("got %s", back)
	}
}

// Whatever the store holds, converting it never panics, and a login only
// survives with an ID that is the exact text of a positive number.
func FuzzToNative(f *testing.F) {
	for _, seed := range []string{example, `{}`, `null`, `[]`, `{"_auth":{"web":{"id":"01"}}}`, `{"_auth":5}`, `{"errors":5}`} {
		f.Add([]byte(seed))
	}
	f.Fuzz(func(t *testing.T, stored []byte) {
		encoded, err := toNative(stored)
		if err != nil {
			return
		}
		if _, err := toShared(encoded); err != nil {
			t.Fatal(err)
		}
		var n struct{ Data map[string]any }
		json.Unmarshal(encoded, &n)
		if !validLogin(n.Data) {
			t.Fatalf("kept an invalid login: %s", encoded)
		}
	})
}
