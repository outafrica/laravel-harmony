// The Go companion. Generated from the enabled Go modules.
package main

import (
	harmony "github.com/outafrica/laravel-harmony/go"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/mysql"
	"go.laravel.com/db/postgres"
	"go.laravel.com/db/sqlite"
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
		Drivers: []db.Driver{sqlite.Driver, mysql.Driver, postgres.Driver},
		Middleware: func(m *laravel.Middleware, _ *config.Config) {
			m.Proxies = []string{"127.0.0.1"}
			m.Web.Append(auth.Session[harmony.HostUser]{})
		},
	})
}
