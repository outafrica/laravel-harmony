//! The Payments module, written in Rust.

use laravel_harmony::{HostUser, Passport, Sanctum};
use laravel::auth::{Auth, Authenticate, Authenticated};
use laravel::console::{Console, command};
use laravel::container::Registrar;
use laravel::foundation::ServiceProvider;
use laravel::hash::Password;
use laravel::http::{Method, UploadedFile};
use laravel::view::Html;
use laravel::prelude::*;
use laravel::session::Session;
use sha2::{Digest, Sha256};

laravel_harmony_modules::migrations!(fn migrations = "database/migrations");

pub struct PaymentsServiceProvider;

impl ServiceProvider for PaymentsServiceProvider {
    fn register(&self, app: &mut Registrar) {
        app.discover(env!("CARGO_CRATE_NAME"));
        migrations().register(app);
        app.routing().web(|route| {
            route.get("/payments", show);
            route.post("/payments/login", login);
            route.post("/payments/logout", logout);
            route.post("/payments/note", note);
            route.get("/payments/slow", slow);
            route.put("/payments/name", name);
            route.post("/payments/upload", upload);
        });
        app.routing().api(|route| {
            route.get("/payments/sanctum", email).middleware(Authenticate::via::<Sanctum>());
            route
                .get("/payments/sanctum/write", email)
                .middleware(Authenticate::via::<Sanctum>())
                .middleware(Sanctum::can(["read", "write"]));
            route.get("/payments/passport", email).middleware(Authenticate::via::<Passport>());
            route
                .get("/payments/passport/write", email)
                .middleware(Authenticate::via::<Passport>())
                .middleware(Passport::can(["read", "write"]));
        });
    }
}

pub async fn show(auth: Auth<HostUser>, session: Session) -> laravel::Result<Html> {
    let user = auth.user().await?.map_or_else(|| "guest".to_owned(), |user| user.email.clone());
    let note: String = session.get("note").unwrap_or_default();
    let error: String = session.get("errors.default.email.0").unwrap_or_default();
    let status: String = session.get("status").unwrap_or_default();

    Ok(Html::raw(format!(
        "<!doctype html><title>Payments</title><h1>Payments</h1><p>Rendered by Rust</p>\
         <p id=user>{}</p><p id=note>{}</p><p id=status>{}</p><p id=error>{}</p><form>{}</form><a href=/>Home</a>",
        escape(&user), escape(&note), escape(&status), escape(&error), laravel::session::csrf_field()?.as_str(),
    )))
}

pub async fn email(user: Authenticated<HostUser>) -> String {
    user.email.clone()
}

fn escape(text: &str) -> String {
    text.replace('&', "&amp;").replace('<', "&lt;").replace('>', "&gt;").replace('"', "&quot;")
}

#[laravel::input]
#[validate(anyone)]
pub struct Login {
    #[validate(required, email)]
    email: String,
    #[validate(required)]
    password: Password,
    #[serde(default)]
    remember: bool,
}

pub async fn login(auth: Auth<HostUser>, form: Valid<Login>) -> laravel::Result<Redirect> {
    auth.attempt(&form.email, &form.password).remember(form.remember).await?;
    Ok(Redirect::to("/payments"))
}

pub async fn logout(auth: Auth<HostUser>) -> laravel::Result<Redirect> {
    auth.logout().await?;
    Ok(Redirect::to("/payments"))
}

pub async fn note(session: Session) -> Redirect {
    session.put("note", "written by rust");
    session.flash("status", "flashed by rust");
    Redirect::to("/payments")
}

pub async fn slow(session: Session) -> String {
    tokio::time::sleep(std::time::Duration::from_secs(1)).await;
    session.put("slow", true);
    "slow".to_owned()
}

#[laravel::input]
#[validate(anyone)]
pub struct Name {
    #[validate(required)]
    name: String,
}

pub async fn name(method: Method, form: Valid<Name>) -> String {
    format!("{method} {}", form.name)
}

#[laravel::input]
#[validate(anyone)]
pub struct Upload {
    #[validate(required)]
    name: String,
    #[validate(required)]
    file: UploadedFile,
}

pub async fn upload(form: Valid<Upload>) -> laravel::Result<String> {
    let hash: String = Sha256::digest(form.file.bytes().await?).iter().map(|byte| format!("{byte:02x}")).collect();
    Ok(format!("{} {} {hash}", form.name, form.file.client_name()))
}

/// Print a greeting from the Payments module.
#[command("payments:hello")]
pub async fn hello(console: &mut Console) {
    console.line("hello from rust");
}

/// What a card payment costs in fees, in cents. PHP can call this through the native extension.
pub fn fee(cents: i64) -> i64 {
    cents.saturating_mul(29) / 1000 + 30
}
