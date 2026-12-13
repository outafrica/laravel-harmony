//! A Laravel Rust app. Payments, written in Rust, is compiled in. Shop, written in PHP, and Blog,
//! written in Go, run beside it.

mod forward;

use laravel::auth::Auth;
use laravel::config::database::ConnectionConfig;
use laravel::db::{seeder, values};
use laravel::foundation::ApplicationBuilder;
use laravel::http::middleware::TrustHosts;
use laravel::view::Html;
use laravel::{Application, db, hash, model};
use laravel_harmony::{HarmonyServiceProvider, HostUser};
use modules::Modules;

use crate::forward::ForwardToModules;

laravel::db::migrations!(fn migrations = "database/migrations");

pub fn configure() -> ApplicationBuilder {
    Application::configure()
        .with_config(|config, env| {
            config.console.prohibit_destructive_commands = env.get("PROHIBIT_DESTRUCTIVE_COMMANDS").unwrap_or(false);
            if let (Some(name), Some(url)) =
                (config.session.connection.clone(), env.get::<String>("SESSION_DATABASE_URL"))
            {
                config.database.add_connection(name, ConnectionConfig::new(url));
            }
        })
        .with_migrations(migrations())
        .with_providers(|providers| {
            providers.add(HarmonyServiceProvider::from_env());
            providers.add(
                Modules::default()
                    .with("Payments", module_payments::PaymentsServiceProvider)
                    .with("Refunds", module_refunds::RefundsServiceProvider),
            );
        })
        .with_auth(|auth, _| {
            auth.session::<model::Users<HostUser>>();
        })
        .with_routing(|routing, _| {
            routing.web(|route| {
                route.get("/", home);
            });
        })
        .with_middleware(|middleware, _| {
            // Forward as soon as the host is checked. The companion runs the rest of these middleware
            // itself.
            middleware.remove::<TrustHosts>();
            middleware.prepend(ForwardToModules::enabled()).prepend(TrustHosts::new());
        })
}

async fn home(auth: Auth<HostUser>) -> laravel::Result<Html> {
    let user = auth.user().await?.map_or_else(|| "guest".to_owned(), |user| user.email.clone());

    Ok(Html::raw(format!(
        "<!doctype html><title>Home</title><h1>Home</h1><p>Main app in Rust</p><p id=user>{}</p>\
         <a href=/shop>Shop</a> <a href=/payments>Payments</a> <a href=/blog>Blog</a>",
        user.replace('&', "&amp;").replace('<', "&lt;"),
    )))
}

/// The users that the tests log in as.
#[seeder(default)]
pub async fn users() -> laravel::Result<()> {
    let ids = match std::env::var("HARMONY_USER_IDS").as_deref() {
        Ok("uuid") => ["0190a3f2-7c1e-7abc-8def-0123456789a1", "0190a3f2-7c1e-7abc-8def-0123456789a2"],
        Ok("ulid") => ["01j1hz5k8v6m3n9p2q4r7s0t1a", "01j1hz5k8v6m3n9p2q4r7s0t1b"],
        _ => ["1", "2"],
    };
    for (name, id) in ["amina", "brian"].into_iter().zip(ids) {
        let id = laravel_harmony::UserId::parse(id).expect("a valid ID");
        let password = hash::make(format!("password-{name}")).await?;
        db::table("users")
            .insert(values! { id: id, name: name, email: format!("{name}@example.test"), password: password })
            .await?;
    }

    Ok(())
}
