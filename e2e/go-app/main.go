// A Laravel Go app. Blog, written in Go, is compiled in. Shop, written in PHP,
// and Payments, written in Rust, run beside it.
package main

import (
	"cmp"
	"context"
	"html"
	"os"

	harmony "github.com/outafrica/laravel-harmony/go"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/mysql"
	"go.laravel.com/db/postgres"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/hash"
	"go.laravel.com/middleware"
	"go.laravel.com/routing"
	"go.laravel.com/schema"
	"go.laravel.com/web"
	"modules"
	"modules/blog"
	"modules/comments"
)

func main() {
	laravel.Run(laravel.Options{
		Packages: []laravel.Package{harmony.New(), modules.New(
			modules.Module{Name: "Blog", Package: blog.New()},
			modules.Module{Name: "Comments", Package: comments.New()},
		)},
		Users: []laravel.UserProvider{harmony.Users()},
		Configure: func(cfg *config.Config, env *config.Env) {
			cfg.Database.ProhibitDestructiveCommands = env.Bool("PROHIBIT_DESTRUCTIVE_COMMANDS", false)
			if name := cfg.Session.Connection; name != "" && cfg.Session.Driver == "harmony" {
				cfg.Database.Connections = map[string]config.Connection{name: {URL: env.String("SESSION_DATABASE_URL", "")}}
			}
		},
		Drivers:    []db.Driver{sqlite.Driver, mysql.Driver, postgres.Driver},
		Migrations: []db.Migration{{Name: "0001_01_01_000000_create_users_table", Run: createUsersTable}},
		Seeders:    []laravel.Seeder{{Name: "users", Run: seedUsers}},
		Routes: laravel.Routes{Web: func(route *routing.Router, _ *config.Config) {
			route.Get("/", home)
		}},
		Middleware: func(m *laravel.Middleware, _ *config.Config) {
			m.Web.Append(auth.Session[harmony.HostUser]{})
			// Forward as soon as the host is checked. The companion runs the rest
			// of these middleware itself.
			m.Remove(middleware.TrustHosts{})
			m.Global.Prepend(middleware.TrustHosts{}, forwardToModules("../app/Modules"))
		},
	})
}

func home(r *web.Request) *web.Response {
	email := "guest"
	if user := auth.User[harmony.HostUser](r); user != nil {
		email = user.Email
	}

	return web.HTML("<!doctype html><title>Home</title><h1>Home</h1><p>Main app in Go</p><p id=user>" + html.EscapeString(email) +
		"</p><a href=/shop>Shop</a> <a href=/payments>Payments</a> <a href=/blog>Blog</a>")
}

func createUsersTable(ctx context.Context) error {
	err := schema.Create(ctx, "users", func(table *schema.Blueprint) {
		switch os.Getenv("HARMONY_USER_IDS") {
		case "uuid":
			table.UUID("id").Primary()
		case "ulid":
			table.ULID("id").Primary()
		default:
			table.ID()
			table.SoftDeletes() // So the tests run both with and without this column.
			table.Timestamp("banned_at").Nullable()
		}
		table.String("name")
		table.String("email").Unique()
		table.String("password")
		table.RememberToken()
		table.Timestamps()
	})
	if ids := os.Getenv("HARMONY_USER_IDS"); err != nil || ids == "uuid" || ids == "ulid" {
		return err
	}
	view := cmp.Or(os.Getenv("HARMONY_ALLOWED_USERS"), "harmony_allowed_users")
	if _, err := db.Exec(ctx, "drop view if exists "+view); err != nil {
		return err
	}
	_, err = db.Exec(ctx, "create view "+view+" as select id from users where banned_at is null")

	return err
}

// seedUsers adds the users that the tests log in as.
func seedUsers(ctx context.Context) error {
	ids := []any{1, 2}
	switch os.Getenv("HARMONY_USER_IDS") {
	case "uuid":
		ids = []any{"0190a3f2-7c1e-7abc-8def-0123456789a1", "0190a3f2-7c1e-7abc-8def-0123456789a2"}
	case "ulid":
		ids = []any{"01j1hz5k8v6m3n9p2q4r7s0t1a", "01j1hz5k8v6m3n9p2q4r7s0t1b"}
	}
	for i, name := range []string{"amina", "brian"} {
		password, err := hash.Make(ctx, "password-"+name)
		if err != nil {
			return err
		}
		err = db.Table("users").Insert(ctx, db.Values{"id": ids[i], "name": name, "email": name + "@example.test", "password": password})
		if err != nil {
			return err
		}
	}

	return nil
}
