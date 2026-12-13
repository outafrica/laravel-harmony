//! Adds modules to a Laravel Rust app by name, and runs or rolls back one module's migrations
//! with `module:migrate` and `module:migrate-rollback`.

use std::collections::BTreeMap;
use std::num::NonZeroUsize;
use std::ops::ControlFlow;
use std::path::Path;
use std::pin::Pin;
use std::process::Command;

use laravel::config::{Config, Env};
use laravel::console::{Console, clap};
use laravel::container::{Container, Inject, Registrar};
use laravel::db::{DatabaseManager, Migrations};
use laravel::foundation::{Providers, ServiceProvider};
use laravel_database::db::migrations::Migrator;

/// The modules written in Rust, by the names of their folders.
#[derive(Default)]
pub struct Modules(Vec<(&'static str, Box<dyn Module>)>);

impl Modules {
    #[must_use]
    pub fn with(mut self, name: &'static str, provider: impl ServiceProvider) -> Self {
        self.0.push((name, Box::new(provider)));
        self
    }
}

/// A [`ServiceProvider`] of any type.
trait Module: Send + Sync {
    fn providers(&self, providers: &mut Providers);
    fn config(&self, config: &mut Config, env: &Env);
    fn register(&self, app: &mut Registrar);
    fn boot<'a>(
        &'a self,
        app: &'a Container,
    ) -> Pin<Box<dyn Future<Output = laravel::Result<()>> + Send + 'a>>;
}

impl<P: ServiceProvider> Module for P {
    fn providers(&self, providers: &mut Providers) {
        ServiceProvider::providers(self, providers);
    }

    fn config(&self, config: &mut Config, env: &Env) {
        ServiceProvider::config(self, config, env);
    }

    fn register(&self, app: &mut Registrar) {
        ServiceProvider::register(self, app);
    }

    fn boot<'a>(
        &'a self,
        app: &'a Container,
    ) -> Pin<Box<dyn Future<Output = laravel::Result<()>> + Send + 'a>> {
        Box::pin(ServiceProvider::boot(self, app))
    }
}

/// What each module registered.
struct ModuleMigrations(BTreeMap<&'static str, Migrations>);

impl ServiceProvider for Modules {
    fn providers(&self, providers: &mut Providers) {
        for (_, module) in &self.0 {
            module.providers(providers);
        }
    }

    fn config(&self, config: &mut Config, env: &Env) {
        for (_, module) in &self.0 {
            module.config(config, env);
        }
    }

    fn register(&self, app: &mut Registrar) {
        let mut migrations = BTreeMap::new();
        for (name, module) in &self.0 {
            // Set the others aside, so that what is there afterwards is this module's own.
            let others = std::mem::take(app.migrations());
            module.register(app);
            let own = std::mem::replace(app.migrations(), others);
            app.migrations().add(own.clone());
            migrations.insert(*name, own);
        }
        app.instance(ModuleMigrations(migrations));
        app.commands().add::<Migrate>();
        app.commands().add::<Rollback>();
    }

    async fn boot(&self, app: &Container) -> laravel::Result<()> {
        for (_, module) in &self.0 {
            module.boot(app).await?;
        }
        Ok(())
    }
}

/// Run one module's pending migrations.
///
/// Other modules' migrations stay pending.
#[derive(clap::Parser)]
#[command(name = "module:migrate")]
struct Migrate {
    #[command(flatten)]
    target: Target,
}

#[laravel::console::command]
impl Migrate {
    async fn handle(
        self,
        modules: Inject<ModuleMigrations>,
        manager: Inject<DatabaseManager>,
        console: &mut Console,
    ) -> laravel::Result<u8> {
        let migrations = match self
            .target
            .find(&modules, "module:migrate", None, console)
            .await?
        {
            ControlFlow::Continue(migrations) => migrations,
            ControlFlow::Break(status) => return Ok(status),
        };

        let migrator = Migrator {
            connection: manager.default_connection()?,
            migrations,
        };
        let ran = migrator
            .migrate(|name| console.step(format!("Migrating `{name}`...")))
            .await?;
        match ran {
            0 => console.info("No pending migrations found."),
            1 => console.success("1 migration ran."),
            count => console.success(format!("{count} migrations ran.")),
        }
        Ok(0)
    }
}

/// Undo the latest batch of one module's migrations.
///
/// Other modules' migrations stay, even those that ran in the same batch.
#[derive(clap::Parser)]
#[command(name = "module:migrate-rollback")]
struct Rollback {
    #[command(flatten)]
    target: Target,
    /// Undo this many of the module's migrations, instead of its latest batch.
    #[arg(long, value_name = "COUNT")]
    step: Option<NonZeroUsize>,
}

#[laravel::console::command]
impl Rollback {
    async fn handle(
        self,
        modules: Inject<ModuleMigrations>,
        manager: Inject<DatabaseManager>,
        console: &mut Console,
    ) -> laravel::Result<u8> {
        if laravel::config().console.prohibit_destructive_commands {
            console.warn("This command is prohibited from running in this environment.");
            return Ok(1);
        }
        let option = self.step.map(|step| format!("--step={step}"));
        let migrations = match self
            .target
            .find(&modules, "module:migrate-rollback", option, console)
            .await?
        {
            ControlFlow::Continue(migrations) => migrations,
            ControlFlow::Break(status) => return Ok(status),
        };

        let migrator = Migrator {
            connection: manager.default_connection()?,
            migrations,
        };
        let undone = migrator
            .rollback(self.step, |name| {
                console.step(format!("Rolling back `{name}`..."))
            })
            .await?;
        match undone {
            0 => console.info("No migrations to roll back."),
            1 => console.success("1 migration rolled back."),
            count => console.success(format!("{count} migrations rolled back.")),
        }
        Ok(0)
    }
}

/// The module that a command is for.
#[derive(clap::Args)]
struct Target {
    /// The module's name, such as `Payments`.
    module: String,
    /// Run without asking for confirmation in production.
    #[arg(long)]
    force: bool,
}

impl Target {
    /// The module's migrations, once someone agrees in production. It breaks with the exit status
    /// when they don't, or when the module is in another language and its companion ran `command`.
    async fn find<'m>(
        &self,
        modules: &'m ModuleMigrations,
        command: &str,
        option: Option<String>,
        console: &mut Console,
    ) -> laravel::Result<ControlFlow<u8, &'m Migrations>> {
        let Some(migrations) = modules.0.get(self.module.as_str()) else {
            return match language(&self.module) {
                Some(language) if language != "rust" => Ok(ControlFlow::Break(
                    self.hand_over(&language, command, option)?,
                )),
                _ => Err(laravel::Error::msg(format!(
                    "there's no module `{}` here; the modules are `{}`",
                    self.module,
                    modules.0.keys().copied().collect::<Vec<_>>().join("`, `"),
                ))),
            };
        };
        if console.confirm_to_proceed(self.force).await? {
            Ok(ControlFlow::Continue(migrations))
        } else {
            Ok(ControlFlow::Break(1))
        }
    }

    /// Run the same command in the companion that has the module, which asks in production and
    /// respects the prohibition itself.
    fn hand_over(
        &self,
        language: &str,
        command: &str,
        option: Option<String>,
    ) -> laravel::Result<u8> {
        let mut companion = Command::new(std::env::var("MODULES_RUNNER")?);
        companion
            .args(["exec", language, command, &self.module])
            .args(option);
        if self.force {
            companion.arg("--force");
        }
        let status = companion.status()?;
        Ok(status
            .code()
            .and_then(|code| u8::try_from(code).ok())
            .unwrap_or(1))
    }
}

/// The language of a module, from its `module.json`. Only the main app knows the folder, so only it
/// hands a module over.
fn language(name: &str) -> Option<String> {
    if name.contains(['/', '\\']) || name.starts_with('.') {
        return None;
    }
    let folder = std::env::var_os("MODULES_PATH")?;
    let content = std::fs::read(Path::new(&folder).join(name).join("module.json")).ok()?;
    let module: serde_json::Value = serde_json::from_slice(&content).ok()?;
    Some(module["language"].as_str().unwrap_or("php").to_owned())
}
