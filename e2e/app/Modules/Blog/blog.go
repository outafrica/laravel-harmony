// Package blog is the Blog module, written in Go.
package blog

import (
	"context"
	"html"
	"time"

	harmony "github.com/outafrica/laravel-harmony/go"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/console"
	"go.laravel.com/db"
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
	})
	app.Migrations(db.Migration{Name: "2026_12_12_100001_create_posts_table", Run: func(ctx context.Context) error {
		return schema.Create(ctx, "posts", func(table *schema.Blueprint) {
			table.ID()
			table.String("title")
		})
	}})
	app.Commands(hello{})

	return nil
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

type hello struct{}

func (hello) Name() string        { return "blog:hello" }
func (hello) Description() string { return "Print a greeting from the Blog module" }
func (hello) Run(_ context.Context, c *console.Console) error {
	c.Line("hello from go")

	return nil
}
