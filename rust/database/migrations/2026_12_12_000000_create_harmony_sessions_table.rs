//! The PHP and Go packages have a migration with the same name. It is recorded in the shared
//! `migrations` table, so whichever app runs first creates the table and the others skip it.

use laravel::config::session::Driver;
use laravel::db::{Connection, default_connection};

pub async fn migrate(_: &Connection) -> laravel::Result<()> {
    let config = laravel::config::config();
    let connection = match (&config.session.driver, &config.session.connection) {
        (Driver::Custom(driver), Some(name)) if driver == "harmony" => laravel::db::connection(name)?,
        _ => default_connection()?,
    };

    connection
        .schema()
        .create("harmony_sessions", |table| {
            table.string("id").primary();
            table.string("user_id").nullable().index();
            table.string("ip_address").length(45).nullable();
            table.text("user_agent").nullable();
            table.long_text("payload");
            table.big_integer("last_activity").index();
        })
        .await
}
