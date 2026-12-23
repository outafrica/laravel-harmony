// The companion runs the modules written in Go. Change this file as you
// like: module:make only creates it.
package main

import (
	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/mysql"
	"go.laravel.com/db/postgres"
	"go.laravel.com/db/sqlite"
)

func main() {
	laravel.Run(configure(laravel.Options{
		Drivers: []db.Driver{sqlite.Driver, mysql.Driver, postgres.Driver},
		// The e2e's runs with the sessions in a database of their own.
		Configure: func(cfg *config.Config, env *config.Env) {
			if name := cfg.Session.Connection; name != "" && cfg.Session.Driver == "harmony" {
				cfg.Database.Connections = map[string]config.Connection{name: {URL: env.String("SESSION_DATABASE_URL", "")}}
			}
		},
	}))
}
