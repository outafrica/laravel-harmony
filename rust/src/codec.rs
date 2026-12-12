use laravel::crypt;

use crate::layout;

/// Converts between what the store holds and what Laravel Rust's session middleware expects. With
/// `SESSION_ENCRYPT` on, both sides are encrypted.
#[derive(Clone, Copy)]
pub(crate) struct Codec {
    pub(crate) encrypted: bool,
}

impl Codec {
    /// Returns `None` when the session can't be read, so the visitor starts a new one.
    pub(crate) fn decode(self, stored: &str) -> laravel::Result<Option<String>> {
        if !self.encrypted {
            return Ok(layout::to_native(stored));
        }
        let Some(native) = crypt::decrypt_string(stored).ok().as_deref().and_then(layout::to_native) else {
            return Ok(None);
        };

        crypt::encrypt_string(&native).map(Some)
    }

    pub(crate) fn encode(self, payload: &str) -> laravel::Result<String> {
        let convert = |payload: &str| {
            layout::to_shared(payload).ok_or_else(|| laravel::Error::msg("the session isn't a JSON object"))
        };
        if self.encrypted {
            crypt::encrypt_string(&convert(&crypt::decrypt_string(payload)?)?)
        } else {
            convert(payload)
        }
    }
}
