package harmony

import (
	"context"

	"go.laravel.com/crypt"
)

// codec converts between what the store holds and what Laravel Go's session
// middleware expects. With SESSION_ENCRYPT on, both sides are encrypted.
type codec struct{ encrypted bool }

// decode returns nil when the session can't be read, so the visitor starts a
// new one.
func (c codec) decode(ctx context.Context, stored []byte) ([]byte, error) {
	if !c.encrypted {
		payload, _ := toNative(stored)

		return payload, nil
	}
	encrypter, err := crypt.From(ctx)
	if err != nil {
		return nil, err
	}
	plain, err := encrypter.DecryptString(string(stored))
	if err != nil {
		return nil, nil
	}
	payload, err := toNative([]byte(plain))
	if err != nil {
		return nil, nil
	}

	return []byte(encrypter.EncryptString(string(payload))), nil
}

func (c codec) encode(ctx context.Context, payload []byte) ([]byte, error) {
	if !c.encrypted {
		return toShared(payload)
	}
	encrypter, err := crypt.From(ctx)
	if err != nil {
		return nil, err
	}
	plain, err := encrypter.DecryptString(string(payload))
	if err != nil {
		return nil, err
	}
	shared, err := toShared([]byte(plain))
	if err != nil {
		return nil, err
	}

	return []byte(encrypter.EncryptString(string(shared))), nil
}
