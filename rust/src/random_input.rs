//! Damages sessions at random. Whatever the store holds, converting it never panics, and a login
//! only survives with an ID that is the exact text of a positive number.
//!
//! Set `FUZZ_SECONDS` to run for longer, and `FUZZ_SEED` to repeat a run.

use std::panic::catch_unwind;
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};

use serde_json::{Map, Value, json};

use crate::layout::{to_native, to_shared};

/// SplitMix64: enough to pick inputs, and the same seed always gives the same run.
struct Random(u64);

impl Random {
    fn below(&mut self, end: usize) -> usize {
        self.0 = self.0.wrapping_add(0x9E37_79B9_7F4A_7C15);
        let mut mixed = self.0;
        mixed = (mixed ^ (mixed >> 30)).wrapping_mul(0xBF58_476D_1CE4_E5B9);
        mixed = (mixed ^ (mixed >> 27)).wrapping_mul(0x94D0_49BB_1331_11EB);
        usize::try_from((mixed ^ (mixed >> 31)) % end as u64).unwrap()
    }

    fn pick<'a, T: ?Sized>(&mut self, choices: &[&'a T]) -> &'a T {
        choices[self.below(choices.len())]
    }
}

fn damage_value(value: &mut Value, random: &mut Random) {
    if random.below(5) > 0 {
        match value {
            Value::Object(map) if !map.is_empty() => {
                let key = map.keys().nth(random.below(map.len())).unwrap().clone();
                match random.below(10) {
                    0 => drop(map.remove(&key)),
                    1 => {
                        let copy = map[&key].clone();
                        map.insert(
                            random.pick(&["", "0", "web", "errors", "default", "_auth", "a.b"]).to_owned(),
                            copy,
                        );
                    }
                    _ => damage_value(&mut map[&key], random),
                }
                return;
            }
            Value::Array(list) if !list.is_empty() => {
                let index = random.below(list.len());
                return damage_value(&mut list[index], random);
            }
            _ => {}
        }
    }
    let texts = [
        "",
        "0",
        "1",
        "2",
        "01",
        " 1",
        "1\n",
        "1abc",
        "1e0",
        "+1",
        "-1",
        "9223372036854775807",
        "9223372036854775808",
        "errors",
        "١",
    ];
    *value = match random.below(10) {
        0 => Value::Null,
        1 => json!(random.below(2) == 0),
        2 => json!(random.below(3)),
        3 => json!(1.0),
        4 => json!([]),
        5 => json!({}),
        6 => json!([value.clone()]),
        7 => json!({"web": value.clone(), "messages": value.clone()}),
        _ => json!(random.pick(&texts)),
    };
}

fn damage(good: &Value, random: &mut Random) -> String {
    let mut data = good.clone();
    for _ in 0..random.below(5) {
        damage_value(&mut data, random);
    }
    let mut bytes = data.to_string().into_bytes();
    if random.below(4) == 0 {
        for _ in 0..=random.below(4) {
            let at = random.below(bytes.len() + 1);
            let extra = random.pick(&["\"", "{", "}", "[", "]", ",", ":", "\\", "0", "null", "1e999", "\0", "\\ud800"]);
            match random.below(4) {
                0 => bytes.truncate(at),
                1 => drop(bytes.splice(at..at, extra.bytes())),
                2 => drop(bytes.drain(at..(at + random.below(9)).min(bytes.len()))),
                _ => bytes.insert(at, u8::try_from(random.below(256)).unwrap()),
            }
        }
    }
    // The store hands over text, so bytes that aren't text never reach the converter.
    String::from_utf8_lossy(&bytes).into_owned()
}

/// Returns whether the converter kept a login.
fn check(shared: &str) -> bool {
    let Some(native) = to_native(shared) else { return false };
    let before: Map<String, Value> = serde_json::from_str(shared).expect("only an object can be converted");
    let after: Map<String, Value> = serde_json::from_str(&native).expect("the converted session is an object");

    for (key, value) in &before {
        assert!(key == "errors" || after.get(key) == Some(value), "{key:?} changed");
    }
    assert_eq!(before.len(), after.len(), "keys were added or lost");
    if let Some(errors) = after.get("errors") {
        assert!(errors.is_object(), "errors must be an object");
    }
    let stored = to_shared(&native).expect("a converted session can be saved");
    assert_eq!(to_native(&stored).as_deref(), Some(&*native), "saving changed the session");

    let Some(login) = after.get("_auth").and_then(|auth| auth.get("web")) else { return false };
    let id = login["id"].as_str().expect("the ID is text");
    assert!(id.bytes().all(|digit| digit.is_ascii_digit()) && !id.starts_with('0'), "kept the ID {id:?}");
    assert!(id.parse::<i64>().is_ok(), "kept the ID {id:?}");
    true
}

#[test]
fn a_damaged_session_never_panics_or_keeps_an_invalid_login() {
    let good = json!({
        "_token": "t",
        "_previous": {"url": "http://a.test"},
        "_flash": {"old": ["errors"], "new": []},
        "_auth": {"web": {"id": "42", "fingerprint": "f"}},
        "errors": {"default": {"format": ":message", "messages": {"email": ["Bad."]}}},
        "note": "hi",
    });
    assert!(check(&good.to_string()), "the undamaged session must keep its login");

    let setting = |name| std::env::var(name).ok().map(|value| value.parse::<u64>().expect("a whole number"));
    let clock = || u64::try_from(SystemTime::now().duration_since(UNIX_EPOCH).unwrap().as_micros()).unwrap();
    let seed = setting("FUZZ_SEED").unwrap_or_else(clock);
    let seconds = setting("FUZZ_SECONDS");
    let end = Instant::now() + Duration::from_secs(seconds.unwrap_or(1));
    let mut random = Random(seed);
    let (mut runs, mut logins) = (0_u64, 0_u64);
    while Instant::now() < end {
        let input = damage(&good, &mut random);
        match catch_unwind(|| check(&input)) {
            Ok(login) => logins += u64::from(login),
            Err(_) => panic!("FUZZ_SEED={seed}, input {runs}: {input:?}"),
        }
        runs += 1;
    }
    assert!(0 < logins && logins < runs, "{logins} of {runs} inputs kept a login, so the checks proved little");
    if seconds.is_some() {
        eprintln!("{runs} inputs, {logins} kept a login, FUZZ_SEED={seed}");
    }
}
