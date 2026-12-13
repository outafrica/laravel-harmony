// Package modules adds modules to a Laravel Go app by name, and rolls back one
// of them with module:migrate-rollback.
package modules

import (
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io/fs"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/console"
	"go.laravel.com/db"
	"go.laravel.com/str"
)

// Module is a module written in Go. Name is its folder's name.
type Module struct {
	Name    string
	Package laravel.Package
}

type modules []Module

// New returns a package that adds the modules to the app.
func New(list ...Module) laravel.Package { return modules(list) }

func (m modules) Register(app *laravel.Registrar) error {
	for _, module := range m {
		app.Packages(module.Package)
	}
	app.Commands(&rollback{modules: m, env: app.Env()})

	return nil
}

// rollback undoes the latest batch of one module's migrations. Other modules'
// migrations stay, even those that ran in the same batch.
type rollback struct {
	modules modules
	env     *config.Env

	force bool
	step  int
}

func (*rollback) Name() string        { return "module:migrate-rollback" }
func (*rollback) Description() string { return "Undo the latest batch of one module's migrations" }

func (r *rollback) Arguments() []laravel.Argument {
	return []laravel.Argument{{Name: "MODULE", Description: "The module's name, such as Blog", Required: true}}
}

func (r *rollback) Flags(flags *flag.FlagSet) {
	flags.BoolVar(&r.force, "force", false, "Run without asking in production")
	flags.Func("step", "Undo this `number` of the module's migrations, instead of its latest batch", func(value string) error {
		step, err := strconv.Atoi(value)
		if err != nil || step < 1 {
			return errors.New("expected a whole number, 1 or more")
		}
		r.step = step

		return nil
	})
}

func (r *rollback) Run(ctx context.Context, c *console.Console) error {
	cfg := config.From(ctx)
	if cfg.Database.ProhibitDestructiveCommands {
		c.Warn("This command is prohibited from running in this environment.")

		return console.Exit(1)
	}
	var names []string
	name := c.Args[0]
	for _, module := range r.modules {
		if module.Name == name {
			return r.undo(ctx, c, cfg, module)
		}
		names = append(names, module.Name)
	}
	if language := language(name); language != "" && language != "go" {
		return r.handOver(ctx, c, language, name)
	}

	return fmt.Errorf("there's no module `%s` here; the modules are `%s`", name, strings.Join(names, "`, `"))
}

func (r *rollback) undo(ctx context.Context, c *console.Console, cfg *config.Config, module Module) error {
	if ok, err := c.ConfirmToProceed(ctx, r.force); err != nil {
		return err
	} else if !ok {
		return console.Exit(1)
	}
	// What this module registers on its own.
	migrations, err := laravel.Migrations(laravel.Options{Config: cfg, Env: r.env, Packages: []laravel.Package{module.Package}})
	if err != nil {
		return err
	}

	undone, err := db.Migrator{
		DB:         db.From(ctx),
		Migrations: migrations,
		Starting:   func(name string) { c.Step("Rolling back `" + name + "`...") },
	}.Rollback(ctx, r.step)
	if err != nil {
		return err
	}
	if undone == 0 {
		c.Info("No migrations to roll back.")
	} else {
		c.Successf("%d %s rolled back.", undone, str.Plural("migration", undone))
	}

	return nil
}

// handOver runs the same command in the companion that has the module, which
// asks in production and respects the prohibition itself.
func (r *rollback) handOver(ctx context.Context, c *console.Console, language, name string) error {
	arguments := []string{"exec", language, r.Name(), name}
	if r.step > 0 {
		arguments = append(arguments, "--step="+strconv.Itoa(r.step))
	}
	if r.force {
		arguments = append(arguments, "--force")
	}
	command := exec.CommandContext(ctx, os.Getenv("MODULES_RUNNER"), arguments...)
	command.Stdin, command.Stdout, command.Stderr = os.Stdin, c.Stdout(), c.Stderr()
	err := command.Run()
	if exit, ok := errors.AsType[*exec.ExitError](err); ok {
		return console.Exit(max(exit.ExitCode(), 1))
	}

	return err
}

// language reads the language of a module from its module.json. Only the main
// app knows the folder, so only it hands a module over.
func language(name string) string {
	folder := os.Getenv("MODULES_PATH")
	if folder == "" || !fs.ValidPath(name) || strings.Contains(name, "/") {
		return ""
	}
	content, err := os.ReadFile(filepath.Join(folder, name, "module.json"))
	if err != nil {
		return ""
	}
	module := struct{ Language string }{Language: "php"}
	if json.Unmarshal(content, &module) != nil {
		return ""
	}

	return module.Language
}
