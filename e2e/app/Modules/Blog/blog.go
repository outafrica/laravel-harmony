// Package blog is the Blog module, written in Go.
package blog

import (
	"context"
	"crypto/sha256"
	"fmt"
	"html"
	"io"
	"time"

	modules "github.com/outafrica/laravel-harmony-modules/go"
	harmony "github.com/outafrica/laravel-harmony/go"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/console"
	"go.laravel.com/routing"
	"go.laravel.com/schema"
	"go.laravel.com/web"
)

type Blog struct{}

func New() *Blog { return &Blog{} }

func (b *Blog) Register(app *laravel.Registrar) error {
	app.Web(func(route *routing.Router, _ *config.Config) {
		route.Get("/blog", show)
		route.Post("/blog/login", login)
		route.Post("/blog/logout", logout)
		route.Post("/blog/note", note)
		route.Get("/blog/slow", slow)
		route.Put("/blog/name", name)
		route.Post("/blog/upload", upload)
	})
	app.API(func(route *routing.Router, _ *config.Config) {
		route.Middleware(auth.Via(harmony.Sanctum())).Get("/blog/sanctum", email)
		route.Middleware(auth.Via(harmony.Sanctum("read", "write"))).Get("/blog/sanctum/write", email)
		route.Middleware(auth.Via(harmony.Passport())).Get("/blog/passport", email)
		route.Middleware(auth.Via(harmony.Passport("read", "write"))).Get("/blog/passport/write", email)
	})
	app.Commands(hello{})

	return nil
}

// Migrations are the module's migrations, which the package runs and rolls back.
func (b *Blog) Migrations() []modules.Migration {
	return []modules.Migration{{
		Name: "2026_12_12_100001_create_posts_table",
		Run: func(ctx context.Context) error {
			return schema.Create(ctx, "posts", func(table *schema.Blueprint) {
				table.ID()
				table.String("title")
			})
		},
		Down: func(ctx context.Context) error { return schema.Drop(ctx, "posts") },
	}}
}

func show(r *web.Request) *web.Response {
	email := "guest"
	if user := auth.User[harmony.HostUser](r); user != nil {
		email = user.Email
	}
	note, _ := r.Session().Value[string]("note")
	status, _ := r.Session().Value[string]("status")

	message := ""
	if list, ok := r.Session().Value[[]struct {
		Field    string
		Messages []string
	}]("errors.default"); ok {
		for _, e := range list {
			if e.Field == "email" && len(e.Messages) > 0 {
				message = e.Messages[0]
			}
		}
	}

	return web.HTML("<!doctype html><title>Blog</title><h1>Blog</h1><p>Rendered by Go</p>" +
		"<p id=user>" + html.EscapeString(email) + "</p><p id=note>" + html.EscapeString(note) +
		"</p><p id=status>" + html.EscapeString(status) + "</p><p id=error>" + html.EscapeString(message) + "</p><form><input type=\"hidden\" name=\"_token\" value=\"" +
		html.EscapeString(r.Session().Token()) + "\"></form><a href=/>Home</a>")
}

func email(r *web.Request) *web.Response {
	return web.Text(auth.User[harmony.HostUser](r).Email)
}

type credentials struct {
	Email    string `json:"email"`
	Password string `json:"password"`
	Remember bool   `json:"remember"`
}

func login(r *web.Request) *web.Response {
	form, err := r.Validate[credentials]()
	if err != nil {
		return web.Fail(err)
	}
	if err := auth.Attempt(r, form.Email, form.Password, form.Remember); err != nil {
		return web.Fail(err)
	}

	return web.Redirect("/blog")
}

func logout(r *web.Request) *web.Response {
	if err := auth.Logout(r); err != nil {
		return web.Fail(err)
	}

	return web.Redirect("/blog")
}

func note(r *web.Request) *web.Response {
	r.Session().Put("note", "written by go")
	r.Session().Flash("status", "flashed by go")

	return web.Redirect("/blog")
}

func slow(r *web.Request) *web.Response {
	time.Sleep(time.Second)
	r.Session().Put("slow", true)

	return web.Text("slow")
}

type details struct {
	Name string      `json:"name"`
	File *web.Upload `json:"file"`
}

func name(r *web.Request) *web.Response {
	form, err := r.Bind[details]()
	if err != nil {
		return web.Fail(err)
	}

	return web.Text(r.Method + " " + form.Name)
}

func upload(r *web.Request) *web.Response {
	form, err := r.Bind[details]()
	if err != nil {
		return web.Fail(err)
	}
	file, err := form.File.Open()
	if err != nil {
		return web.Fail(err)
	}
	defer file.Close()
	hash := sha256.New()
	if _, err := io.Copy(hash, file); err != nil {
		return web.Fail(err)
	}

	return web.Text(fmt.Sprintf("%s %s %x", form.Name, form.File.Name, hash.Sum(nil)))
}

type hello struct{}

func (hello) Name() string        { return "blog:hello" }
func (hello) Description() string { return "Print a greeting from the Blog module" }
func (hello) Run(_ context.Context, c *console.Console) error {
	c.Line("hello from go")

	return nil
}
