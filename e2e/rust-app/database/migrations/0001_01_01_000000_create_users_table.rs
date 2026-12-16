use laravel::db::{AssertSqlSafe, Transaction};

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("users", |table| {
            match std::env::var("HARMONY_USER_IDS").as_deref() {
                Ok("uuid") => {
                    table.uuid("id").primary();
                }
                Ok("ulid") => {
                    table.ulid("id").primary();
                }
                _ => {
                    table.id();
                    table.soft_deletes(); // So the tests run both with and without this column.
                    table.timestamp("banned_at").nullable();
                }
            }
            table.string("name");
            table.string("email").unique();
            table.string("password");
            table.remember_token();
            table.timestamps();
        })
        .await?;
    if !matches!(std::env::var("HARMONY_USER_IDS").as_deref(), Ok("uuid" | "ulid")) {
        let view = std::env::var("HARMONY_ALLOWED_USERS").unwrap_or_else(|_| "harmony_allowed_users".to_owned());
        tx.query(AssertSqlSafe(format!("drop view if exists {view}"))).statement().await?;
        tx.query(AssertSqlSafe(format!("create view {view} as select id from users where banned_at is null"))).statement().await?;
    }
    Ok(())
}
