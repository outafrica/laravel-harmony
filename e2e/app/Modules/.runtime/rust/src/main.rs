//! Runs the modules written in Rust. Change this file as you like: module:make only creates it.

mod modules;

use laravel::config::database::ConnectionConfig;

fn main() -> std::process::ExitCode {
    modules::configure(laravel::Application::configure().with_config(|config, env| {
        // The e2e's runs with the sessions in a database of their own.
        if let (Some(name), Some(url)) = (config.session.connection.clone(), env.get::<String>("SESSION_DATABASE_URL")) {
            config.database.add_connection(name, ConnectionConfig::new(url));
        }
    }))
    .run()
}
