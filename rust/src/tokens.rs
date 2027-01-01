use std::marker::PhantomData;
use std::time::{Duration, SystemTime, UNIX_EPOCH};

use base64::Engine;
use base64::engine::general_purpose::{STANDARD, URL_SAFE_NO_PAD};
use laravel::auth::{RequestGuard, UserProvider};
use laravel::container;
use laravel::db::{self, FromRow, col, values};
use laravel::http::{Middleware, Next, Request, Response};
use laravel::time::civil::DateTime;
use laravel::time::tz::TimeZone;
use laravel::time::{SignedDuration, Timestamp};
use ring::digest::{SHA256, digest};
use ring::signature::{RSA_PKCS1_2048_8192_SHA256, UnparsedPublicKey};
use serde::Deserialize;
use serde::de::DeserializeOwned;
use subtle::ConstantTimeEq;

use crate::clock::Clock;
use crate::user::{HostUser, HostUsers, UserId};

/// Which API tokens belong to the host's users.
#[derive(Clone, Debug)]
pub struct TokenSettings {
    /// What Sanctum calls the users table. Tokens of any other kind of user are refused, because
    /// their IDs may be the same as a host user's.
    pub user_model: String,
    /// What Passport calls it.
    pub user_provider: String,
    /// Sanctum's own limit on a token's age.
    pub sanctum_expiration: Option<Duration>,
    /// Passport's public key.
    pub passport_key: Option<PassportKey>,
    /// PHP's `app.timezone`, which Sanctum writes its dates in.
    pub timezone: TimeZone,
    /// The `timezone` option of PHP's MySQL connection, if it has one.
    pub database_timezone: Option<String>,
}

impl Default for TokenSettings {
    fn default() -> Self {
        Self {
            user_model: r"App\Models\User".to_owned(),
            user_provider: "users".to_owned(),
            sanctum_expiration: None,
            passport_key: None,
            timezone: TimeZone::UTC,
            database_timezone: None,
        }
    }
}

impl TokenSettings {
    fn clock(&self) -> Clock {
        Clock { zone: self.timezone.clone(), database: self.database_timezone.clone() }
    }

    pub(crate) fn from_env() -> Result<Self, String> {
        let read = |name| std::env::var(name).ok().filter(|value| !value.is_empty());
        let defaults = Self::default();
        let minutes = read("SANCTUM_EXPIRATION")
            .map_or(Ok(0), |minutes| minutes.parse::<u32>())
            .map_err(|_| "SANCTUM_EXPIRATION must be a number of minutes")?;

        Ok(Self {
            user_model: read("HARMONY_USER_MODEL").unwrap_or(defaults.user_model),
            user_provider: read("HARMONY_USER_PROVIDER").unwrap_or(defaults.user_provider),
            sanctum_expiration: (minutes > 0).then(|| Duration::from_secs(u64::from(minutes) * 60)),
            timezone: read("HARMONY_TIMEZONE")
                .map_or(Ok(TimeZone::UTC), |name| TimeZone::get(&name))
                .map_err(|error| format!("HARMONY_TIMEZONE: {error}"))?,
            database_timezone: read("HARMONY_DATABASE_TIMEZONE"),
            passport_key: read("PASSPORT_PUBLIC_KEY").map(|key| PassportKey::parse(&key)).transpose()?,
        })
    }
}

/// The public half of the key that Passport signs its tokens with.
#[derive(Clone, Debug)]
pub struct PassportKey(Vec<u8>);

impl PassportKey {
    /// Reads `PASSPORT_PUBLIC_KEY` as Passport does: the key itself, in which `\n` may stand for a
    /// line break, or `file://` and the path of one.
    ///
    /// # Errors
    ///
    /// Fails when there is no RSA public key there.
    pub fn parse(setting: &str) -> Result<Self, String> {
        let text = match setting.strip_prefix("file://") {
            Some(path) => std::fs::read_to_string(path).map_err(|error| format!("PASSPORT_PUBLIC_KEY: {error}"))?,
            None => setting.replace(r"\n", "\n"),
        };
        Self::from_pem(&text).ok_or_else(|| "PASSPORT_PUBLIC_KEY isn't an RSA public key".to_owned())
    }

    fn from_pem(text: &str) -> Option<Self> {
        let (_, text) = text.split_once("-----BEGIN PUBLIC KEY-----")?;
        let (text, _) = text.split_once("-----END PUBLIC KEY-----")?;
        let text: String = text.split_whitespace().collect();
        let der = STANDARD.decode(text).ok()?;

        // The key is wrapped in a note that says it is an RSA one. ring wants it without.
        const RSA: [u8; 15] =
            [0x30, 0x0d, 0x06, 0x09, 0x2a, 0x86, 0x48, 0x86, 0xf7, 0x0d, 0x01, 0x01, 0x01, 0x05, 0x00];
        let key = contents(0x30, &der)?.strip_prefix(&RSA)?;
        let key = contents(0x03, key)?.strip_prefix(&[0])?;
        contents(0x30, key)?;

        Some(Self(key.to_vec()))
    }
}

/// What a DER value of this kind holds, if nothing follows it.
fn contents(kind: u8, der: &[u8]) -> Option<&[u8]> {
    let (&found, der) = der.split_first()?;
    let (&length, der) = der.split_first()?;
    let (length, der) = if length < 0x80 {
        (usize::from(length), der)
    } else {
        let (bytes, der) = der.split_at_checked(usize::from(length & 0x7f)).filter(|(bytes, _)| bytes.len() <= 4)?;
        (bytes.iter().fold(0, |length, byte| length << 8 | usize::from(*byte)), der)
    };
    (found == kind && der.len() == length).then_some(der)
}

/// Finds the user of a request's Sanctum token:
///
/// ```no_run
/// # async fn orders() {}
/// # fn routes(route: &mut laravel::routing::Router) {
/// use laravel::auth::Authenticate;
/// use laravel_harmony::Sanctum;
///
/// route
///     .get("/orders", orders)
///     .middleware(Authenticate::via::<Sanctum>())
///     .middleware(Sanctum::can(["orders:read"]));
/// # }
/// ```
#[derive(Debug)]
pub struct Sanctum(pub(crate) TokenSettings);

impl Sanctum {
    /// Lets through only requests whose Sanctum token has every one of these abilities.
    #[must_use]
    pub fn can(abilities: impl IntoIterator<Item = impl Into<String>>) -> TokenCan<Self> {
        TokenCan::new(abilities)
    }
}

/// Finds the user of a request's Passport token:
///
/// ```no_run
/// # async fn orders() {}
/// # fn routes(route: &mut laravel::routing::Router) {
/// use laravel::auth::Authenticate;
/// use laravel_harmony::Passport;
///
/// route
///     .get("/orders", orders)
///     .middleware(Authenticate::via::<Passport>())
///     .middleware(Passport::can(["orders:read"]));
/// # }
/// ```
#[derive(Debug)]
pub struct Passport(pub(crate) TokenSettings);

impl Passport {
    /// Lets through only requests whose Passport token has every one of these scopes.
    #[must_use]
    pub fn can(scopes: impl IntoIterator<Item = impl Into<String>>) -> TokenCan<Self> {
        TokenCan::new(scopes)
    }
}

/// A token that is valid now.
pub struct Token {
    user_id: UserId,
    can: Vec<String>,
    /// The row to mark as used.
    sanctum_id: Option<i64>,
}

#[doc(hidden)]
pub trait Tokens: Send + Sync + 'static {
    fn find(&self, text: &str) -> impl Future<Output = laravel::Result<Option<Token>>> + Send;
}

#[derive(FromRow)]
struct SanctumRow {
    id: i64,
    tokenable_type: String,
    tokenable_id: UserId,
    token: String,
    abilities: Option<String>,
    created_at: Option<DateTime>,
    expires_at: Option<DateTime>,
}

impl SanctumRow {
    async fn has_expired(&self, settings: &TokenSettings) -> laravel::Result<bool> {
        let (clock, now) = (settings.clock(), Timestamp::now());
        if let Some(date) = self.expires_at
            && clock.read(date).await? <= now
        {
            return Ok(true);
        }
        let Some(age) = settings.sanctum_expiration else { return Ok(false) };
        let Some(date) = self.created_at else { return Ok(true) };

        Ok(clock.read(date).await? + SignedDuration::try_from(age)? <= now)
    }
}

impl Tokens for Sanctum {
    /// The token is `id|secret`, or only the secret.
    async fn find(&self, text: &str) -> laravel::Result<Option<Token>> {
        let (id, secret) = match text.split_once('|') {
            Some((id, secret)) => match id.parse::<i64>() {
                Ok(id) if id > 0 && !secret.is_empty() => (Some(id), secret),
                _ => return Ok(None),
            },
            None => (None, text),
        };
        let hash: String =
            digest(&SHA256, secret.as_bytes()).as_ref().iter().map(|byte| format!("{byte:02x}")).collect();
        let row: Option<SanctumRow> = db::table("personal_access_tokens")
            .select(["id", "tokenable_type", "tokenable_id", "token", "abilities", "created_at", "expires_at"])
            .filter(match id {
                Some(id) => col("id").eq(id),
                None => col("token").eq(hash.clone()),
            })
            .filter(col("tokenable_type").eq(self.0.user_model.clone()))
            .use_write_connection()
            .first()
            .await?;
        // A database may ignore the difference between capital and small letters.
        let Some(row) = row.filter(|row| {
            bool::from(row.token.as_bytes().ct_eq(hash.as_bytes())) && row.tokenable_type == self.0.user_model
        }) else {
            return Ok(None);
        };
        if row.has_expired(&self.0).await? {
            return Ok(None);
        }

        Ok(Some(Token {
            user_id: row.tokenable_id,
            // A damaged list allows nothing.
            can: row.abilities.and_then(|list| serde_json::from_str(&list).ok()).unwrap_or_default(),
            sanctum_id: Some(row.id),
        }))
    }
}

#[derive(FromRow)]
struct PassportRow {
    user_id: Option<UserId>,
    provider: Option<String>,
}

impl Tokens for Passport {
    async fn find(&self, text: &str) -> laravel::Result<Option<Token>> {
        let Some(key) = &self.0.passport_key else {
            return Err(laravel::Error::new(500, NoKey));
        };
        let Some(claims) = read_passport_token(key, text, seconds()) else {
            return Ok(None);
        };

        // The signature says who the token was given to. The tables say whether it, or the app that
        // holds it, has been revoked since.
        let row: Option<PassportRow> = db::table("oauth_access_tokens")
            .join("oauth_clients", col("oauth_clients.id").eq(col("oauth_access_tokens.client_id")))
            .select(["oauth_access_tokens.user_id", "oauth_clients.provider"])
            .filter(col("oauth_access_tokens.id").eq(claims.jti))
            .filter(col("oauth_access_tokens.revoked").eq(false))
            .filter(col("oauth_clients.revoked").eq(false))
            .use_write_connection()
            .first()
            .await?;

        Ok(row
            .filter(|row| row.provider.as_ref().is_none_or(|provider| *provider == self.0.user_provider))
            .and_then(|row| row.user_id)
            .filter(|id| id.as_str() == claims.sub)
            .map(|user_id| Token { user_id, can: claims.scopes, sanctum_id: None }))
    }
}

#[derive(Debug)]
struct NoKey;

impl std::fmt::Display for NoKey {
    fn fmt(&self, formatter: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        formatter.write_str("set PASSPORT_PUBLIC_KEY to accept Passport's tokens")
    }
}

impl std::error::Error for NoKey {}

async fn user_of<T: Tokens>(
    tokens: &T,
    settings: &TokenSettings,
    request: &Request,
) -> laravel::Result<Option<HostUser>> {
    let Some(text) = request.bearer_token() else { return Ok(None) };
    let Some(token) = tokens.find(text).await? else { return Ok(None) };
    let user = HostUsers.find(&token.user_id).await?;
    if let (Some(_), Some(id)) = (&user, token.sanctum_id) {
        let now = settings.clock().write(Timestamp::now()).await?;
        db::table("personal_access_tokens").filter(col("id").eq(id)).update(values! { last_used_at: now }).await?;
    }
    Ok(user)
}

impl RequestGuard for Sanctum {
    type User = HostUser;

    async fn user(&self, request: &mut Request) -> laravel::Result<Option<HostUser>> {
        user_of(self, &self.0, request).await
    }
}

impl RequestGuard for Passport {
    type User = HostUser;

    async fn user(&self, request: &mut Request) -> laravel::Result<Option<HostUser>> {
        user_of(self, &self.0, request).await
    }
}

/// Lets through only requests whose token may do all of something. See [`Sanctum::can`] and
/// [`Passport::can`].
#[derive(Debug)]
pub struct TokenCan<T> {
    needs: Vec<String>,
    kind: PhantomData<fn() -> T>,
}

impl<T> TokenCan<T> {
    fn new(needs: impl IntoIterator<Item = impl Into<String>>) -> Self {
        Self { needs: needs.into_iter().map(Into::into).collect(), kind: PhantomData }
    }
}

impl<T: Tokens> Middleware for TokenCan<T> {
    /// Looks the token and its user up itself, so it is safe even without the guard before it.
    async fn handle(&self, request: Request, next: Next) -> laravel::Result<Response> {
        let token = match request.bearer_token() {
            Some(text) => container::resolve::<T>().await?.find(text).await?,
            None => None,
        };
        // A deleted user's token, or one of a user the allowed-users view leaves out, lets no one in.
        let token = match token {
            Some(token) if HostUsers.find(&token.user_id).await?.is_some() => Some(token),
            _ => None,
        };
        match token {
            None => Err(laravel::abort_with(401, "Unauthenticated.")),
            Some(token) if !has_all(&token.can, &self.needs) => {
                Err(laravel::abort_with(403, "This token isn't allowed to do that."))
            }
            Some(_) => Ok(next.run(request).await),
        }
    }
}

fn has_all(has: &[String], needs: &[String]) -> bool {
    has.iter().any(|ability| ability == "*") || needs.iter().all(|need| has.contains(need))
}

#[derive(Deserialize)]
struct Header {
    alg: String,
}

#[derive(Debug, Deserialize)]
struct Claims {
    jti: String,
    sub: String,
    exp: f64,
    #[serde(default)]
    nbf: f64,
    #[serde(default)]
    scopes: Vec<String>,
}

/// Checks the token's signature and dates. It only knows the one algorithm that Passport uses, so
/// the token can't choose a weaker one.
fn read_passport_token(key: &PassportKey, text: &str, now: f64) -> Option<Claims> {
    let (signed, signature) = text.rsplit_once('.')?;
    let (header, claims) = signed.split_once('.')?;
    let signature = URL_SAFE_NO_PAD.decode(signature).ok()?;
    if decode::<Header>(header)?.alg != "RS256" {
        return None;
    }
    UnparsedPublicKey::new(&RSA_PKCS1_2048_8192_SHA256, &key.0).verify(signed.as_bytes(), &signature).ok()?;

    decode::<Claims>(claims).filter(|claims| !claims.jti.is_empty() && claims.exp > now && claims.nbf <= now)
}

fn decode<T: DeserializeOwned>(part: &str) -> Option<T> {
    serde_json::from_slice(&URL_SAFE_NO_PAD.decode(part).ok()?).ok()
}

fn seconds() -> f64 {
    SystemTime::now().duration_since(UNIX_EPOCH).map_or(0.0, |since| since.as_secs_f64())
}

#[cfg(test)]
mod tests {
    use super::*;

    fn samples() -> serde_json::Value {
        serde_json::from_str(include_str!("passport_tokens.json")).unwrap()
    }

    #[test]
    fn only_a_token_signed_by_passport_is_read() {
        let samples = samples();
        let key = PassportKey::parse(samples["key"].as_str().unwrap()).unwrap();
        let good = samples["good"].as_str().unwrap();

        let claims = read_passport_token(&key, good, 1500.0).unwrap();
        assert_eq!(
            (claims.jti.as_str(), claims.sub.as_str(), claims.scopes.as_slice()),
            ("t", "1", &["read".to_owned()][..])
        );
        for (name, now) in [("too early", 1000.0), ("expired", 2000.5), ("long expired", 9999.0)] {
            assert!(read_passport_token(&key, good, now).is_none(), "{name}");
        }
        for (name, token) in samples["bad"].as_object().unwrap() {
            assert!(read_passport_token(&key, token.as_str().unwrap(), 1500.0).is_none(), "{name}");
        }
    }

    #[test]
    fn the_public_key_is_read_as_passport_does() {
        let samples = samples();
        let text = samples["key"].as_str().unwrap();
        let key = PassportKey::parse(text).unwrap().0;
        assert_eq!(PassportKey::parse(&text.replace('\n', r"\n")).unwrap().0, key);
        let file = std::env::temp_dir().join(format!("harmony-{}.key", std::process::id()));
        std::fs::write(&file, text).unwrap();
        let read = PassportKey::parse(&format!("file://{}", file.display()));
        std::fs::remove_file(&file).unwrap();
        assert_eq!(read.unwrap().0, key);
        for wrong in ["x", "file:///missing", "-----BEGIN PUBLIC KEY-----\nAAAA\n-----END PUBLIC KEY-----"] {
            assert!(PassportKey::parse(wrong).is_err(), "{wrong}");
        }
    }

    #[test]
    fn a_token_needs_every_ability() {
        let list = |text: &str| text.split_whitespace().map(str::to_owned).collect::<Vec<_>>();
        for (has, needs, wanted) in [
            ("", "", true),
            ("", "read", false),
            ("read", "read", true),
            ("read", "write", false),
            ("read", "read write", false),
            ("read write", "write read", true),
            ("*", "anything", true),
            ("read*", "read", false),
        ] {
            assert_eq!(has_all(&list(has), &list(needs)), wanted, "{has:?} {needs:?}");
        }
    }
}
