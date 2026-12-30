package harmony

import (
	"context"

	"go.laravel.com/crypt"
)

// codec converts between what the store holds and what Laravel Go's session
// middleware expects: the layout and the login's fingerprint. With
// SESSION_ENCRYPT on, both sides are encrypted.
type codec struct{ encrypted bool }

// decode returns nil when the session can't be read, so the visitor starts a
// new one.
func (c codec) decode(ctx context.Context, stored []byte) ([]byte, error) {
	encrypter, err := crypt.From(ctx)
	if err != nil {
		return nil, err
	}
	if !c.encrypted {
		converted, err := convertSession(ctx, stored, encrypter.Keys(), findUser, intoGo)
		if err != nil {
			return nil, err
		}
		payload, _ := toNative(converted)

		return payload, nil
	}
	plain, err := encrypter.DecryptString(string(stored))
	if err != nil {
		return nil, nil
	}
	converted, err := convertSession(ctx, []byte(plain), encrypter.Keys(), findUser, intoGo)
	if err != nil {
		return nil, err
	}
	payload, err := toNative(converted)
	if err != nil {
		return nil, nil
	}

	return []byte(encrypter.EncryptString(string(payload))), nil
}

func (c codec) encode(ctx context.Context, payload []byte) ([]byte, error) {
	encrypter, err := crypt.From(ctx)
	if err != nil {
		return nil, err
	}
	plain := payload
	if c.encrypted {
		decrypted, err := encrypter.DecryptString(string(payload))
		if err != nil {
			return nil, err
		}
		plain = []byte(decrypted)
	}
	shared, err := toShared(plain)
	if err != nil {
		return nil, err
	}
	if shared, err = convertSession(ctx, shared, encrypter.Keys(), findUser, intoShared); err != nil || !c.encrypted {
		return shared, err
	}

	return []byte(encrypter.EncryptString(string(shared))), nil
}
