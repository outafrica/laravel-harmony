// Package comments is the Comments module, a second one written in Go. It only
// has migrations, dated before and after the one of Blog.
package comments

import (
	"context"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/schema"
)

type Comments struct{}

func New() *Comments { return &Comments{} }

func (c *Comments) Register(app *laravel.Registrar) error {
	app.Migrations(
		table("2026_12_12_090001_create_comments_table", "comments"),
		table("2026_12_12_110001_create_comment_votes_table", "comment_votes"),
	)

	return nil
}

func table(migration, name string) db.Migration {
	return db.Migration{
		Name: migration,
		Run: func(ctx context.Context) error {
			return schema.Create(ctx, name, func(table *schema.Blueprint) { table.ID() })
		},
		Down: func(ctx context.Context) error { return schema.Drop(ctx, name) },
	}
}
