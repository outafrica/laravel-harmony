use serde_json::{Map, Value, json};

use crate::user::UserId;

/// The shared layout keeps validation errors as PHP does. A login with an ID that the host's users
/// table can't hold makes the whole session unreadable, so the visitor starts a new one.
pub(crate) fn to_native(shared: &str) -> Option<String> {
    let mut data: Map<String, Value> = serde_json::from_str(shared).ok()?;
    if let Some(auth) = data.get("_auth")
        && let Some(login) = auth.as_object()?.get("web")
    {
        UserId::parse(login.get("id")?.as_str()?)?;
    }
    convert_errors(&mut data, |bag| bag.get("messages").cloned().unwrap_or_else(|| json!({})));
    serde_json::to_string(&data).ok()
}

pub(crate) fn to_shared(native: &str) -> Option<String> {
    let mut data: Map<String, Value> = serde_json::from_str(native).ok()?;
    convert_errors(&mut data, |bag| json!({"format": ":message", "messages": bag}));
    serde_json::to_string(&data).ok()
}

/// PHP stores a bag of validation errors as `{"format", "messages": {field: [message]}}`, and
/// Laravel Rust as `{field: [message]}`.
fn convert_errors(data: &mut Map<String, Value>, convert: impl Fn(&Value) -> Value) {
    if let Some(errors) = data.get_mut("errors") {
        *errors = match errors.as_object() {
            Some(bags) => Value::Object(bags.iter().map(|(name, bag)| (name.clone(), convert(bag))).collect()),
            None => json!({}),
        };
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn errors_round_trip_in_phps_shape() {
        let shared = r#"{"_auth":{"web":{"fingerprint":"f","id":"42"}},"errors":{"default":{"format":":message","messages":{"email":["Bad."]}}}}"#;
        let native = to_native(shared).unwrap();
        assert!(native.contains(r#""errors":{"default":{"email":["Bad."]}}"#));
        assert_eq!(to_shared(&native).unwrap(), shared);
    }

    #[test]
    fn ambiguous_logins_are_refused() {
        for login in [json!({"id": "01"}), json!({"id": 1}), json!({}), json!("1"), json!(null)] {
            let shared = json!({"_auth": {"web": login}}).to_string();
            assert!(to_native(&shared).is_none(), "{shared}");
        }
    }
}
