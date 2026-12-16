//! Sends requests for modules in other languages to the companion that runs them.

use std::collections::HashMap;
use std::fs;

use axum::body::Body;
use http::{HeaderMap, HeaderName, HeaderValue, Uri, header};
use hyper_util::client::legacy::Client;
use hyper_util::client::legacy::connect::HttpConnector;
use hyper_util::rt::TokioExecutor;
use laravel::http::{IntoResponse, Middleware, Next, Request, Response, StatusCode};
use serde::Deserialize;

const MODULES: &str = concat!(env!("CARGO_MANIFEST_DIR"), "/../app/Modules");

#[derive(Deserialize)]
struct Module {
    language: String,
    routes: Routes,
}

#[derive(Deserialize)]
struct Routes {
    prefix: String,
    #[serde(default)]
    also: Vec<String>,
}

/// The session cookie passes through untouched. This runs before the `web` group, so this app never
/// opens the session that the companion is using.
pub struct ForwardToModules {
    /// The port of the companion that owns each URL prefix.
    ports: HashMap<String, u16>,
    client: Client<HttpConnector, Body>,
}

impl ForwardToModules {
    pub fn enabled() -> Self {
        let ports = fs::read_dir(MODULES)
            .expect("the Modules folder")
            .filter_map(|folder| fs::read(folder.ok()?.path().join("module.json")).ok())
            .map(|json| serde_json::from_slice::<Module>(&json).expect("a valid module.json"))
            .filter_map(|module| match module.language.as_str() {
                "go" => Some((module.routes, 8702)),
                "php" => Some((module.routes, 8703)),
                _ => None,
            })
            .flat_map(|(routes, port)| {
                let api = format!("api/{}", routes.prefix);
                routes.also.into_iter().chain([routes.prefix, api]).map(move |prefix| (prefix, port))
            })
            .collect();

        Self { ports, client: Client::builder(TokioExecutor::new()).build_http() }
    }
}

impl Middleware for ForwardToModules {
    async fn handle(&self, request: Request, next: Next) -> laravel::Result<Response> {
        let mut parts = request.path().split('/').skip(1);
        let prefix = match parts.next().unwrap_or_default() {
            "api" => format!("api/{}", parts.next().unwrap_or_default()),
            prefix => prefix.to_owned(),
        };
        let Some(port) = self.ports.get(&prefix).copied() else {
            return Ok(next.run(request).await);
        };

        let ip = request.ip().to_string();
        let id = request.id().unwrap_or_default().to_owned();
        let origin = request.origin();
        let (scheme, host) = origin.split_once("://").unwrap_or(("http", &origin));
        let (scheme, host) = (scheme.to_owned(), host.to_owned());

        let mut request = request.into_http();
        let path = request.uri().path_and_query().map_or("/", |path| path.as_str());
        *request.uri_mut() = format!("http://127.0.0.1:{port}{path}").parse::<Uri>()?;
        *request.version_mut() = http::Version::HTTP_11;

        let headers = request.headers_mut();
        remove_connection_headers(headers);
        let untrusted: Vec<HeaderName> = headers
            .keys()
            .filter(|name| {
                let name = name.as_str();
                name == "forwarded" || name.starts_with("x-forwarded-") || name.starts_with("x-module-")
            })
            .cloned()
            .collect();
        for name in untrusted {
            headers.remove(name);
        }
        let forwarded_port = host.rsplit_once(':').map(|(_, port)| port.to_owned()).filter(|port| port.parse::<u16>().is_ok());
        let forwarded_port = forwarded_port.unwrap_or_else(|| if scheme == "https" { "443" } else { "80" }.to_owned());
        for (name, value) in [
            ("host", host.clone()),
            ("x-forwarded-for", ip),
            ("x-forwarded-host", host),
            ("x-forwarded-proto", scheme),
            ("x-forwarded-port", forwarded_port),
            ("x-request-id", id),
        ] {
            headers.insert(HeaderName::from_static(name), HeaderValue::from_str(&value)?);
        }

        match self.client.request(request).await {
            Ok(mut response) => {
                remove_connection_headers(response.headers_mut());
                Ok(Response::new(response.map(Body::new)))
            }
            Err(_) => Ok((StatusCode::BAD_GATEWAY, "This module isn't running.").into_response()),
        }
    }
}

/// Removes the headers that describe one connection, including any that `Connection` names.
fn remove_connection_headers(headers: &mut HeaderMap) {
    let named: Vec<HeaderName> = headers
        .get_all(header::CONNECTION)
        .iter()
        .filter_map(|value| value.to_str().ok())
        .flat_map(|value| value.split(','))
        .filter_map(|name| name.trim().parse().ok())
        .collect();
    for name in named {
        headers.remove(name);
    }
    for name in ["connection", "keep-alive", "proxy-authenticate", "proxy-authorization", "te", "trailer", "transfer-encoding", "upgrade"] {
        headers.remove(name);
    }
}
