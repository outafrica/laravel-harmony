use std::sync::Arc;
use std::time::Duration;

use laravel::container::Registrar;
use laravel::redis::client::{ExistenceCheck, SetExpiry, SetOptions};
use laravel::redis::{Commands, Connection, RedisManager};
use laravel::session::{Identity, SessionStore, Write};

use crate::codec::Codec;

struct Store {
    redis: Arc<RedisManager>,
    connection: Option<String>,
    codec: Codec,
}

pub(crate) fn register(app: &mut Registrar, codec: Codec) {
    let connection = app.config().session.connection.clone();
    app.sessions().extend("harmony-redis", move |app| {
        let connection = connection.clone();
        async move { Ok(Store { redis: app.resolve::<RedisManager>().await?, connection, codec }) }
    });
}

impl Store {
    fn connection(&self) -> laravel::Result<Connection> {
        match &self.connection {
            Some(name) => self.redis.connection(name),
            None => self.redis.default_connection(),
        }
    }
}

fn key(id: &str) -> String {
    format!("harmony_session:{id}")
}

impl SessionStore for Store {
    async fn read(&self, id: &str, _lifetime: Duration) -> laravel::Result<Option<String>> {
        // Read bytes, so a session that isn't valid text is missing rather than an error.
        let stored: Option<Vec<u8>> =
            laravel::redis::client::AsyncCommands::get(&mut self.connection()?, key(id)).await?;

        match stored.map(String::from_utf8) {
            Some(Ok(stored)) => self.codec.decode(&stored),
            _ => Ok(None),
        }
    }

    async fn write(
        &self,
        id: &str,
        payload: String,
        lifetime: Duration,
        _identity: &Identity,
        write: Write,
    ) -> laravel::Result<()> {
        let payload = self.codec.encode(&payload)?;
        let mut options = SetOptions::default().with_expiration(SetExpiry::EX(lifetime.as_secs()));
        if write == Write::Existing {
            options = options.conditional_set(ExistenceCheck::XX);
        }
        self.connection()?.set_options(key(id), payload, options).await?;

        Ok(())
    }

    async fn destroy(&self, id: &str) -> laravel::Result<()> {
        self.connection()?.del(key(id)).await?;

        Ok(())
    }
}
