//! The Rust companion. Generated from the enabled Rust modules.

use laravel_harmony::{HostUser, HarmonyServiceProvider};
use modules::Modules;
use laravel::config::database::ConnectionConfig;
use laravel::foundation::ApplicationBuilder;
use laravel::{Application, model};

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
        .with_middleware(|middleware, _| {
            middleware.trust_proxies(["127.0.0.1"]);
        })
}
