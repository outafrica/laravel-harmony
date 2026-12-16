use cookie::Cookie;
use http::{HeaderValue, header};
use laravel::crypt;
use laravel::http::{Middleware, Next, Request, Response};
use serde_json::Value;

use crate::now;

const COOKIE: &str = "remember_web";

/// How long the MAC of the cookie's name is, which `EncryptCookies` puts in front of the value.
const PREFIX: usize = 41;

/// Puts the expiry date in "remember me" cookies and refuses those without one. Laravel Rust 0.3
/// leaves this to the browser, so a copied cookie would work until the user logs out.
///
/// Runs outside `EncryptCookies`, which adds the cookie to the response and encrypts it in one go.
#[derive(Clone, Copy, Debug)]
pub(crate) struct RememberExpiry;

impl Middleware for RememberExpiry {
    async fn handle(&self, mut request: Request, next: Next) -> laravel::Result<Response> {
        drop_expired(&mut request);

        let mut response = next.run(request).await;
        let headers = response.headers_mut();
        if let header::Entry::Occupied(entry) = headers.entry(header::SET_COOKIE) {
            let cookies: Vec<HeaderValue> = entry.remove_entry_mult().1.collect();
            for cookie in cookies {
                headers.append(header::SET_COOKIE, dated(&cookie)?.unwrap_or(cookie));
            }
        }

        Ok(response)
    }
}

/// Reads cookies as `EncryptCookies` does, so that no other spelling gets past this.
fn drop_expired(request: &mut Request) {
    let cookies: Vec<Cookie<'static>> = request
        .headers()
        .get_all(header::COOKIE)
        .iter()
        .filter_map(|value| std::str::from_utf8(value.as_bytes()).ok())
        .flat_map(Cookie::split_parse_encoded)
        .filter_map(Result::ok)
        .map(Cookie::into_owned)
        .collect();
    let kept: Vec<String> = cookies
        .iter()
        .filter(|cookie| cookie.name() != COOKIE || remembers(cookie.value()))
        .map(|cookie| Cookie::new(cookie.name(), cookie.value()).encoded().to_string())
        .collect();
    if kept.len() == cookies.len() {
        return;
    }
    request.headers_mut().remove(header::COOKIE);
    if let Ok(value) = HeaderValue::try_from(kept.join("; "))
        && !kept.is_empty()
    {
        request.headers_mut().insert(header::COOKIE, value);
    }
}

fn remembers(value: &str) -> bool {
    crypt::decrypt_string(value).is_ok_and(|plain| {
        plain
            .get(PREFIX..)
            .and_then(|json| serde_json::from_str::<Value>(json).ok())
            .and_then(|cookie| cookie.get("expires")?.as_i64())
            .is_some_and(|at| at > now())
    })
}

/// The same cookie with an expiry date, or `None` if it is another cookie or has one.
fn dated(header: &HeaderValue) -> laravel::Result<Option<HeaderValue>> {
    let Some(mut cookie) = std::str::from_utf8(header.as_bytes())
        .ok()
        .and_then(|value| Cookie::parse_encoded(value).ok())
        .filter(|cookie| cookie.name() == COOKIE)
    else {
        return Ok(None);
    };
    let Some(age) = cookie.max_age().map(|age| age.whole_seconds()).filter(|age| *age > 0) else { return Ok(None) };
    let plain = crypt::decrypt_string(cookie.value())?;
    let Some((prefix, json)) = plain.split_at_checked(PREFIX) else { return Ok(None) };
    let Ok(Value::Object(mut value)) = serde_json::from_str(json) else { return Ok(None) };
    if value.contains_key("expires") {
        return Ok(None);
    }
    value.insert("expires".to_owned(), (now() + age).into());
    cookie.set_value(crypt::encrypt_string(&format!("{prefix}{}", Value::Object(value)))?);

    Ok(Some(HeaderValue::try_from(cookie.encoded().to_string())?))
}
