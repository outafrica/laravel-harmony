package harmony

import (
	"context"
	"errors"
	"time"

	goredis "github.com/redis/go-redis/v9"
	"go.laravel.com/redis"
	"go.laravel.com/session"
)

const prefix = "harmony_session:"

type redisStore struct {
	codec
	connection string
	lifetime   time.Duration
}

func (s *redisStore) Read(ctx context.Context, id string) ([]byte, error) {
	stored, err := redis.Connection(ctx, s.connection).Get(ctx, prefix+id).Bytes()
	if errors.Is(err, goredis.Nil) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}

	return s.decode(ctx, stored)
}

func (s *redisStore) Write(ctx context.Context, id string, payload []byte, write session.Write) error {
	shared, err := s.encode(ctx, payload)
	if err != nil {
		return err
	}
	args := goredis.SetArgs{TTL: s.lifetime}
	if write.Existing {
		args.Mode = "XX"
	}
	err = redis.Connection(ctx, s.connection).SetArgs(ctx, prefix+id, shared, args).Err()
	if errors.Is(err, goredis.Nil) {
		return nil
	}

	return err
}

func (s *redisStore) Destroy(ctx context.Context, id string) error {
	return redis.Connection(ctx, s.connection).Del(ctx, prefix+id).Err()
}
