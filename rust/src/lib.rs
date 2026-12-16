//! Lets Laravel Rust read and write sessions shared with Laravel PHP and Laravel Go.

mod clock;
mod codec;
mod layout;
#[cfg(test)]
mod random_input;
#[cfg(feature = "redis")]
mod redis;
mod remember;
mod tokens;
mod user;

use std::sync::Arc;
use std::time::{Duration, SystemTime, UNIX_EPOCH};

use laravel::container::Registrar;
use laravel::db::{Builder, DatabaseManager, col, values};
use laravel::foundation::ServiceProvider;
use laravel::session::{Identity, SessionStore, Write};

use crate::codec::Codec;
pub use crate::tokens::{Passport, PassportKey, Sanctum, TokenCan, TokenSettings};
pub use crate::user::{HostUser, HostUsers, UserId, UserIds};

laravel::db::migrations!(fn migrations = "database/migrations");

/// Registers the `harmony` session driver, which uses the database, and `harmony-redis`.
#[derive(Clone, Debug, Default)]
pub struct HarmonyServiceProvider {
    /// How the host's users table numbers its rows.
    pub user_ids: UserIds,
    /// The view or table whose `id` column lists who may log in, or `None` for everyone.
    pub allowed_users: Option<String>,
    /// For routes that accept the host's Sanctum or Passport tokens.
    pub tokens: TokenSettings,
}

impl HarmonyServiceProvider {
    /// Reads the settings that the README lists from the process environment.
    ///
    /// # Panics
    ///
    /// Panics when one of them isn't valid.
    #[must_use]
    pub fn from_env() -> Self {
        let user_ids = std::env::var("HARMONY_USER_IDS")
            .map_or_else(|_| Ok(UserIds::default()), |kind| kind.parse())
            .unwrap_or_else(|problem| panic!("{problem}"));
        let tokens = TokenSettings::from_env().unwrap_or_else(|problem| panic!("{problem}"));
        let allowed_users = std::env::var("HARMONY_ALLOWED_USERS").ok().filter(|name| !name.is_empty());
        Self { user_ids, allowed_users, tokens }
    }
}

impl ServiceProvider for HarmonyServiceProvider {
    fn register(&self, app: &mut Registrar) {
        self.user_ids.set();
        user::allow(self.allowed_users.clone());
        app.middleware().web(|web| {
            web.prepend(remember::RememberExpiry);
        });
        app.instance(HostUsers);
        app.instance(Sanctum(self.tokens.clone()));
        app.instance(Passport(self.tokens.clone()));
        app.migrations().add(migrations());
        let codec = Codec { encrypted: app.config().session.encrypt };
        let connection = app.config().session.connection.clone();
        app.sessions().extend("harmony", move |app| {
            let connection = connection.clone();
            async move { Ok(Store { database: app.resolve::<DatabaseManager>().await?, connection, codec }) }
        });
        #[cfg(feature = "redis")]
        redis::register(app, codec);
    }
}

struct Store {
    database: Arc<DatabaseManager>,
    /// `SESSION_CONNECTION`, or `None` for the default database.
    connection: Option<String>,
    codec: Codec,
}

impl Store {
    fn sessions(&self) -> laravel::Result<Builder> {
        let database = match &self.connection {
            Some(name) => self.database.connection(name)?,
            None => self.database.default_connection()?,
        };
        Ok(database.table("harmony_sessions"))
    }
}

fn now() -> i64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map_or(0, |since| since.as_secs().cast_signed())
}

fn idle_since(lifetime: Duration) -> i64 {
    now() - lifetime.as_secs().cast_signed()
}

impl SessionStore for Store {
    async fn read(&self, id: &str, lifetime: Duration) -> laravel::Result<Option<String>> {
        let payload: Option<String> = self
            .sessions()?
            .select(["payload"])
            .filter(col("id").eq(id) & col("last_activity").ge(idle_since(lifetime)))
            .use_write_connection()
            .into_query()
            .scalar()
            .await?;

        match payload {
            Some(payload) => self.codec.decode(&payload),
            None => Ok(None),
        }
    }

    async fn write(
        &self,
        id: &str,
        payload: String,
        _lifetime: Duration,
        identity: &Identity,
        write: Write,
    ) -> laravel::Result<()> {
        let payload = self.codec.encode(&payload)?;
        let user_id = identity.user_id().map(|id| match id {
            serde_json::Value::String(id) => id.clone(),
            other => other.to_string(),
        });
        let row = values! {
            user_id: user_id,
            ip_address: identity.ip_address().map(|ip| ip.to_string()),
            user_agent: identity.user_agent(),
            payload: payload,
            last_activity: now(),
        };

        match write {
            Write::Existing => self.sessions()?.filter(col("id").eq(id)).update(row).await?,
            Write::New => {
                let updates = ["user_id", "ip_address", "user_agent", "payload", "last_activity"];
                self.sessions()?.upsert(row.set("id", id), ["id"], updates).await?
            }
        };

        Ok(())
    }

    async fn destroy(&self, id: &str) -> laravel::Result<()> {
        self.sessions()?.filter(col("id").eq(id)).delete().await?;
        Ok(())
    }

    async fn destroy_others(&self, user_id: &serde_json::Value, except: &str) -> laravel::Result<()> {
        let user_id = user_id.as_str().map_or_else(|| user_id.to_string(), str::to_owned);
        self.sessions()?
            .filter(col("user_id").eq(user_id) & col("id").ne(except))
            .delete()
            .await?;
        Ok(())
    }

    async fn collect_garbage(&self, lifetime: Duration) -> laravel::Result<()> {
        self.sessions()?
            .filter(col("last_activity").lt(idle_since(lifetime)))
            .delete()
            .await?;
        Ok(())
    }
}
