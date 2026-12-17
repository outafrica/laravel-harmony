package harmony

import (
	"crypto"
	"crypto/rand"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/pem"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func signed(t *testing.T, key *rsa.PrivateKey, header, claims string) string {
	t.Helper()
	text := base64.RawURLEncoding.EncodeToString([]byte(header)) + "." + base64.RawURLEncoding.EncodeToString([]byte(claims))
	hash := sha256.Sum256([]byte(text))
	signature, err := rsa.SignPKCS1v15(rand.Reader, key, crypto.SHA256, hash[:])
	if err != nil {
		t.Fatal(err)
	}

	return text + "." + base64.RawURLEncoding.EncodeToString(signature)
}

func publicPEM(t *testing.T, key *rsa.PrivateKey) string {
	t.Helper()
	der, err := x509.MarshalPKIXPublicKey(&key.PublicKey)
	if err != nil {
		t.Fatal(err)
	}

	return string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}))
}

func TestOnlyATokenSignedByPassportIsRead(t *testing.T) {
	key, _ := rsa.GenerateKey(rand.Reader, 2048)
	other, _ := rsa.GenerateKey(rand.Reader, 2048)
	now := time.Now()
	rs256 := `{"typ":"JWT","alg":"RS256"}`
	claims := func(nbf, exp int) string {
		return fmt.Sprintf(`{"aud":"c","jti":"t","iat":%d.25,"nbf":%d.25,"exp":%d.5,"sub":"1","scopes":["read"]}`, int(now.Unix())+nbf, int(now.Unix())+nbf, int(now.Unix())+exp)
	}
	good := signed(t, key, rs256, claims(-5, 60))

	read, ok := readPassportToken(&key.PublicKey, good, now)
	if !ok || read.ID != "t" || read.Subject != "1" || len(read.Scopes) != 1 {
		t.Fatalf("refused a good token: %+v", read)
	}

	parts := strings.Split(good, ".")
	none := base64.RawURLEncoding.EncodeToString([]byte(`{"alg":"none"}`))
	changed := base64.RawURLEncoding.EncodeToString([]byte(strings.Replace(claims(-5, 60), `"sub":"1"`, `"sub":"2"`, 1)))
	for name, token := range map[string]string{
		"nothing":              "",
		"only dots":            "..",
		"a Sanctum token":      "1|abc",
		"a changed user":       parts[0] + "." + changed + "." + parts[2],
		"no signature":         parts[0] + "." + parts[1] + ".",
		"alg none":             none + "." + parts[1] + ".",
		"alg none, signed":     none + "." + parts[1] + "." + parts[2],
		"an extra part":        good + ".x",
		"padding":              good + "==",
		"another key":          signed(t, other, rs256, claims(-5, 60)),
		"HS256 in the header":  signed(t, key, `{"alg":"HS256"}`, claims(-5, 60)),
		"an expired token":     signed(t, key, rs256, claims(-60, -1)),
		"a token from later":   signed(t, key, rs256, claims(30, 60)),
		"no expiry":            signed(t, key, rs256, `{"jti":"t","sub":"1"}`),
		"a text expiry":        signed(t, key, rs256, `{"jti":"t","sub":"1","exp":"9999999999"}`),
		"a number as the user": signed(t, key, rs256, `{"jti":"t","sub":1,"exp":9999999999}`),
		"a list":               signed(t, key, rs256, `[]`),
	} {
		if _, ok := readPassportToken(&key.PublicKey, token, now); ok {
			t.Errorf("accepted %s", name)
		}
	}
}

func TestThePublicKeyIsReadAsPassportDoes(t *testing.T) {
	key, _ := rsa.GenerateKey(rand.Reader, 2048)
	text := publicPEM(t, key)
	file := filepath.Join(t.TempDir(), "oauth-public.key")
	if err := os.WriteFile(file, []byte(text), 0o600); err != nil {
		t.Fatal(err)
	}
	for _, setting := range []string{text, strings.ReplaceAll(text, "\n", `\n`), "file://" + file} {
		if got, err := publicKey(setting); err != nil || !got.Equal(&key.PublicKey) {
			t.Errorf("%.30s: %v", setting, err)
		}
	}
	if got, err := publicKey(""); got != nil || err != nil {
		t.Error("an unset key is not a mistake")
	}
	for _, setting := range []string{"x", "file:///missing", "-----BEGIN PUBLIC KEY-----\nAAAA\n-----END PUBLIC KEY-----"} {
		if _, err := publicKey(setting); err == nil {
			t.Errorf("accepted %.30s", setting)
		}
	}
	small, _ := rsa.GenerateKey(rand.Reader, 1024)
	if _, err := publicKey(publicPEM(t, small)); err == nil {
		t.Error("accepted a 1024-bit key, which Rust refuses")
	}
}

func TestATokenNeedsEveryAbility(t *testing.T) {
	for _, try := range []struct {
		has, needs string
		want       bool
	}{{"", "", true}, {"", "read", false}, {"read", "read", true}, {"read", "write", false}, {"read", "read write", false}, {"read write", "write read", true}, {"*", "anything", true}, {"read*", "read", false}} {
		if got := hasAll(strings.Fields(try.has), strings.Fields(try.needs)); got != try.want {
			t.Errorf("%+v: %v", try, got)
		}
	}
}
