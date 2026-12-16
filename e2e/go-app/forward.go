package main

import (
	"encoding/json"
	"log/slog"
	"net"
	"net/http"
	"net/http/httputil"
	"net/url"
	"os"
	"path/filepath"
	"strings"

	"go.laravel.com/web"
)

// forwardToModules sends requests for modules in other languages to the
// companion that runs them.
//
// The session cookie passes through untouched. This runs before the web group,
// so this app never opens the session that the companion is using.
func forwardToModules(folder string) web.Middleware {
	// The companion that owns each URL prefix.
	companions := map[string]*url.URL{}
	files, _ := filepath.Glob(filepath.Join(folder, "*", "module.json"))
	for _, file := range files {
		var module struct {
			Language string
			Routes   struct {
				Prefix string
				Also   []string
			}
		}
		content, err := os.ReadFile(file)
		if err == nil {
			err = json.Unmarshal(content, &module)
		}
		if err != nil {
			panic(err)
		}
		if port, ok := map[string]string{"rust": "8701", "php": "8703"}[module.Language]; ok {
			for _, prefix := range append(module.Routes.Also, module.Routes.Prefix, "api/"+module.Routes.Prefix) {
				companions[prefix] = &url.URL{Scheme: "http", Host: "127.0.0.1:" + port}
			}
		}
	}
	// The zero Proxy ignores HTTP_PROXY, which must not see these requests.
	transport := &http.Transport{DisableCompression: true, MaxIdleConnsPerHost: 100}

	return web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		prefix, rest, _ := strings.Cut(strings.TrimPrefix(r.URL.Path, "/"), "/")
		if prefix == "api" {
			name, _, _ := strings.Cut(rest, "/")
			prefix += "/" + name
		}
		companion, ok := companions[prefix]
		if !ok {
			return next(r)
		}

		return web.WrapHandler(&httputil.ReverseProxy{
			Transport:     transport,
			FlushInterval: -1,
			// ReverseProxy has already removed the headers that describe one
			// connection, and the client's own Forwarded and X-Forwarded-*.
			Rewrite: func(proxy *httputil.ProxyRequest) {
				proxy.SetURL(companion)
				// ReverseProxy drops the parts of a query that Go can't read.
				proxy.Out.URL.RawQuery = proxy.In.URL.RawQuery
				for name := range proxy.Out.Header {
					if strings.HasPrefix(name, "X-Forwarded-") || strings.HasPrefix(name, "X-Module-") {
						proxy.Out.Header.Del(name)
					}
				}
				scheme, port := "http", "80"
				if r.IsSecure() {
					scheme, port = "https", "443"
				}
				if _, own, err := net.SplitHostPort(r.Host); err == nil {
					port = own
				}
				proxy.Out.Host = r.Host
				proxy.Out.Header.Set("X-Forwarded-For", r.IP())
				proxy.Out.Header.Set("X-Forwarded-Host", r.Host)
				proxy.Out.Header.Set("X-Forwarded-Proto", scheme)
				proxy.Out.Header.Set("X-Forwarded-Port", port)
				proxy.Out.Header.Set(web.RequestIDHeader, r.ID())
			},
			// This app sends the same request ID itself.
			ModifyResponse: func(res *http.Response) error {
				res.Header.Del(web.RequestIDHeader)
				return nil
			},
			ErrorHandler: func(w http.ResponseWriter, _ *http.Request, err error) {
				slog.Warn("forwarding to a module failed", "error", err)
				http.Error(w, "This module isn't running.", http.StatusBadGateway)
			},
		})(r)
	})
}
