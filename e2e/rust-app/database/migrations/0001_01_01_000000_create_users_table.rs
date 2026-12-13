use laravel::db::Transaction;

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
                }
            }
            table.string("name");
            table.string("email").unique();
            table.string("password");
            table.remember_token();
            table.timestamps();
        })
        .await
}
