use std::fmt;
use std::str::FromStr;
use std::sync::OnceLock;

use laravel::auth::{Authenticatable, RememberToken, UserProvider};
use laravel::container;
use laravel::db::{self, Builder, DatabaseManager, Decode, Row, Value, col, values};
use laravel::hash::PasswordHash;
use laravel::model::{KeySource, ModelKey, model};
use laravel::str::Uuid;
use laravel::url::RouteParam;
use serde::{Deserialize, Deserializer, Serialize};

/// How the host's users table numbers its rows.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub enum UserIds {
    #[default]
    Number,
    Uuid,
    Ulid,
}

static USER_IDS: OnceLock<UserIds> = OnceLock::new();

impl UserIds {
    pub(crate) fn set(self) {
        let chosen = *USER_IDS.get_or_init(|| self);
        assert!(chosen == self, "one process can't use both {chosen:?} and {self:?} user IDs");
    }

    /// Whether `id` is written exactly as this kind of ID is. A database is less strict: MySQL
    /// finds user 1 for "1abc", and PostgreSQL fails the query.
    fn accepts(self, id: &str) -> bool {
        match self {
            Self::Number => id.parse::<i64>().is_ok_and(|number| number > 0 && number.to_string() == id),
            Self::Uuid => Uuid::parse_str(id).is_ok_and(|uuid| uuid.to_string() == id),
            Self::Ulid => {
                id.len() == 26
                    && id.starts_with(|first: char| ('0'..='7').contains(&first))
                    && id
                        .bytes()
                        .all(|letter| letter.is_ascii_alphanumeric() && !b"ilou".contains(&letter.to_ascii_lowercase()))
            }
        }
    }
}

impl FromStr for UserIds {
    type Err = String;

    fn from_str(kind: &str) -> Result<Self, String> {
        match kind {
            "number" => Ok(Self::Number),
            "uuid" => Ok(Self::Uuid),
            "ulid" => Ok(Self::Ulid),
            _ => Err(format!("HARMONY_USER_IDS is {kind:?}, but must be number, uuid or ulid")),
        }
    }
}

/// The host's user ID as text, whether its table uses numbers, UUIDs or ULIDs.
#[derive(Clone, Debug, PartialEq, Eq, Hash, Serialize)]
pub struct UserId(String);

impl UserId {
    /// Returns `None` for text that the host's users table can't hold as an ID.
    #[must_use]
    pub fn parse(id: &str) -> Option<Self> {
        let kind = USER_IDS.get().copied().unwrap_or_default();
        kind.accepts(id).then(|| Self(id.to_owned()))
    }

    #[must_use]
    pub fn as_str(&self) -> &str {
        &self.0
    }
}

impl fmt::Display for UserId {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str(&self.0)
    }
}

impl<'de> Deserialize<'de> for UserId {
    fn deserialize<D: Deserializer<'de>>(deserializer: D) -> Result<Self, D::Error> {
        let id = String::deserialize(deserializer)?;
        Self::parse(&id).ok_or_else(|| serde::de::Error::custom("this isn't one of the host's user IDs"))
    }
}

impl Decode for UserId {
    fn decode(row: &Row, index: usize) -> laravel::Result<Self> {
        Ok(Self(match USER_IDS.get().copied().unwrap_or_default() {
            UserIds::Number => u64::decode(row, index)?.to_string(),
            UserIds::Uuid => Uuid::decode(row, index)?.to_string(),
            UserIds::Ulid => String::decode(row, index)?,
        }))
    }
}

impl From<&UserId> for Value<'_> {
    fn from(id: &UserId) -> Self {
        match USER_IDS.get().copied().unwrap_or_default() {
            UserIds::Number => Self::BigInteger(id.0.parse().ok()),
            UserIds::Uuid => Self::Uuid(id.0.parse().ok()),
            UserIds::Ulid => Self::Text(Some(id.0.clone().into())),
        }
    }
}

impl From<UserId> for Value<'_> {
    fn from(id: UserId) -> Self {
        <Self as From<&UserId>>::from(&id)
    }
}

impl RouteParam for UserId {
    fn to_route_param(&self) -> String {
        self.0.clone()
    }
}

impl ModelKey for UserId {
    const AGGREGATES: bool = false;

    fn source() -> KeySource<Self> {
        KeySource::Input
    }
}

/// The host application's user, as its `users` table stores it.
#[model(table = "users")]
#[derive(Authenticatable)]
pub struct HostUser {
    pub id: UserId,
    pub name: String,
    pub email: String,
    #[serde(skip)]
    pub password: PasswordHash,
    #[serde(skip)]
    pub remember_token: Option<RememberToken>,
}

/// Signed with a user's ID in place of an empty password hash. PHP and Go use the same text.
const NO_PASSWORD: &str = "harmony-no-password:";

/// Laravel Rust signs a login with the user's password hash. Users without a password would all share
/// one signature, so they each get a value made from their ID. It is no bcrypt hash, so no password
/// matches it.
fn sign_without_password(mut user: HostUser) -> HostUser {
    if let Some(stand_in) = stand_in(&user.id, user.password.as_str()) {
        user.password = stand_in.into();
    }
    user
}

fn stand_in(id: &UserId, password: &str) -> Option<String> {
    password.is_empty().then(|| format!("{NO_PASSWORD}{}", id.0))
}

/// `HARMONY_ALLOWED_USERS`: the view or table that lists who may log in. Without it, a view named
/// `DEFAULT_VIEW` still counts.
static ALLOWED: OnceLock<Option<String>> = OnceLock::new();

const DEFAULT_VIEW: &str = "harmony_allowed_users";

pub(crate) fn allow(users: Option<String>) {
    let _ = ALLOWED.set(users);
}

/// Which users may log in, as the database showed at the first lookup.
struct Rules {
    soft_deletes: bool,
    allowed: Option<String>,
}

static RULES: OnceLock<Rules> = OnceLock::new();

impl Rules {
    async fn read() -> laravel::Result<Self> {
        let database = container::resolve::<DatabaseManager>().await?.default_connection()?;
        let mut allowed = ALLOWED.get().cloned().flatten();
        if allowed.is_none() && database.schema().has_column(DEFAULT_VIEW, "id").await? {
            allowed = Some(DEFAULT_VIEW.to_owned());
        }
        Ok(Self { soft_deletes: database.schema().has_column("users", "deleted_at").await?, allowed })
    }
}

/// Finds the host's users, and leaves out those that PHP only marked as deleted and those that the
/// view of allowed users doesn't list. Register it with `auth.session::<HostUsers>()`.
#[derive(Clone, Copy, Debug, Default)]
pub struct HostUsers;

impl HostUsers {
    async fn first(column: &str, value: impl Into<Value<'static>>) -> laravel::Result<Option<HostUser>> {
        let query = HostUser::query().filter(col(column).eq(value.into()));
        if let Some(rules) = RULES.get() {
            return Ok(Self::allowed(query, rules).first().await?.map(sign_without_password));
        }
        let rules = Rules::read().await?;
        let user = Self::allowed(query, &rules).first().await?;
        // Only now, because a broken view must stay an error.
        let _ = RULES.set(rules);

        Ok(user.map(sign_without_password))
    }

    fn allowed(mut query: Builder<HostUser>, rules: &Rules) -> Builder<HostUser> {
        if rules.soft_deletes {
            query = query.filter(col("deleted_at").is_null());
        }
        if let Some(view) = &rules.allowed {
            query = query.filter(col("id").is_in(db::table(view.as_str()).select(["id"])));
        }
        query
    }
}

impl UserProvider for HostUsers {
    type User = HostUser;

    async fn find(&self, id: &UserId) -> laravel::Result<Option<HostUser>> {
        Self::first("id", id.clone()).await
    }

    async fn find_for_login(&self, login: &str) -> laravel::Result<Option<HostUser>> {
        Self::first("email", login.to_owned()).await
    }

    async fn update_password(&self, user: &HostUser, password: &PasswordHash) -> laravel::Result<()> {
        db::table("users").filter(col("id").eq(&user.id)).update(values! { password: password }).await?;
        Ok(())
    }

    async fn update_remember_token(&self, user: &HostUser, token: &str) -> laravel::Result<()> {
        db::table("users").filter(col("id").eq(&user.id)).update(values! { remember_token: token }).await?;
        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::UserIds::{Number, Ulid, Uuid};
    use super::{UserId, stand_in};

    #[test]
    fn users_without_a_password_are_signed_with_their_id() {
        let id = |id: &str| UserId(id.to_owned());
        assert_eq!(stand_in(&id("1"), "$2y$12$hash"), None);
        assert_eq!(stand_in(&id("1"), "").as_deref(), Some("harmony-no-password:1"));
        assert_eq!(stand_in(&id("2"), "").as_deref(), Some("harmony-no-password:2"));
    }

    #[test]
    fn only_exact_ids_are_accepted() {
        let uuid = "0190a3f2-7c1e-7abc-8def-0123456789ab";
        let ulid = "01j1hz5k8v6m3n9p2q4r7s0t1w";
        for (kind, id) in [(Number, "42"), (Uuid, uuid), (Ulid, ulid)] {
            assert!(kind.accepts(id), "{id}");
            for other in [Number, Uuid, Ulid].into_iter().filter(|other| *other != kind) {
                assert!(!other.accepts(id), "{other:?} {id}");
            }
        }
        for id in ["", "0", "-1", "01", "1 ", "+1", "1abc", "9999999999999999999999"] {
            assert!(!Number.accepts(id), "{id:?}");
        }
        for id in [uuid.to_uppercase(), uuid.replace('-', ""), format!("{{{uuid}}}"), format!("urn:uuid:{uuid}")] {
            assert!(!Uuid.accepts(&id), "{id:?}");
        }
        for id in ["01j1hz5k8v6m3n9p2q4r7s0t1u", "81j1hz5k8v6m3n9p2q4r7s0t1w", "01j1hz5k8v6m3n9p2q4r7s0t1"] {
            assert!(!Ulid.accepts(id), "{id:?}");
        }
    }
}
