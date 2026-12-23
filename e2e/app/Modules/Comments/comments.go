// Package comments is the Comments module, a second one written in Go. It only
// has migrations, dated before and after the one of Blog.
package comments

import (
	"context"

	modules "github.com/outafrica/laravel-harmony-modules/go"
	laravel "go.laravel.com"
	"go.laravel.com/schema"
)

type Comments struct{}

func New() *Comments { return &Comments{} }

func (c *Comments) Register(*laravel.Registrar) error { return nil }

// Migrations are the module's migrations, which the package runs and rolls back.
func (c *Comments) Migrations() []modules.Migration {
	return []modules.Migration{
		table("2026_12_12_090001_create_comments_table", "comments"),
		table("2026_12_12_110001_create_comment_votes_table", "comment_votes"),
	}
}

func table(migration, name string) modules.Migration {
	return modules.Migration{
		Name: migration,
		Run: func(ctx context.Context) error {
			return schema.Create(ctx, name, func(table *schema.Blueprint) { table.ID() })
		},
		Down: func(ctx context.Context) error { return schema.Drop(ctx, name) },
	}
}
