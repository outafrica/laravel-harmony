//! The Refunds module, a second one written in Rust. It only has migrations, dated before and after
//! the one of Payments.

use laravel::container::Registrar;
use laravel::foundation::ServiceProvider;

laravel_harmony_modules::migrations!(fn migrations = "database/migrations");

pub struct RefundsServiceProvider;

impl ServiceProvider for RefundsServiceProvider {
    fn register(&self, app: &mut Registrar) {
        migrations().register(app);
    }
}
