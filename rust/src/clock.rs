use laravel::container;
use laravel::db::{DatabaseManager, Driver};
use laravel::time::Timestamp;
use laravel::time::civil::DateTime;
use laravel::time::tz::TimeZone;

/// Reads and writes Sanctum's dates, which only say what PHP's clock showed, not in which timezone.
#[derive(Clone, Debug)]
pub(crate) struct Clock {
    /// PHP's `app.timezone`.
    pub zone: TimeZone,
    /// The timezone of PHP's MySQL connection, or `None` if it has the server's. MySQL changes a
    /// timestamp from this timezone to the one of the connection that reads it, and Laravel Rust's
    /// connection uses UTC.
    pub database: Option<String>,
}

impl Clock {
    /// The moment that PHP means by a date that Rust read.
    pub async fn read(&self, date: DateTime) -> laravel::Result<Timestamp> {
        let date = self.convert(date, true).await?;
        // When clocks go back an hour, a time comes twice. This takes the first, as PHP does.
        Ok(date.to_zoned_datetime(self.zone.clone())?.timestamp())
    }

    /// The date to store for a moment, so that PHP reads it back.
    pub async fn write(&self, at: Timestamp) -> laravel::Result<DateTime> {
        let shows = at.to_zoned_datetime(self.zone.clone()).datetime();
        self.convert(shows.round(laravel::time::Unit::Second)?, false).await
    }

    /// Undoes what MySQL does to a timestamp on its way from PHP to Rust, or does it.
    async fn convert(&self, date: DateTime, undo: bool) -> laravel::Result<DateTime> {
        let connection = container::resolve::<DatabaseManager>().await?.default_connection()?;
        if !matches!(connection.driver(), Driver::MySql | Driver::MariaDb) {
            return Ok(date);
        }
        let sql = if undo {
            "select convert_tz(cast(? as datetime), '+00:00', coalesce(?, @@global.time_zone))"
        } else {
            "select convert_tz(cast(? as datetime), coalesce(?, @@global.time_zone), '+00:00')"
        };
        let converted: Option<Option<DateTime>> =
            connection.query(sql).bind(date).bind(self.database.clone()).scalar().await?;

        converted.flatten().ok_or_else(|| laravel::Error::new(500, UnknownTimezone))
    }
}

#[derive(Debug)]
struct UnknownTimezone;

impl std::fmt::Display for UnknownTimezone {
    fn fmt(&self, formatter: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        formatter.write_str("MySQL doesn't know the timezone of its server or in HARMONY_DATABASE_TIMEZONE")
    }
}

impl std::error::Error for UnknownTimezone {}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn dates_mean_what_they_mean_in_php() {
        for (zone, shows, wanted) in [
            ("UTC", "2026-12-13T12:00:00", "2026-12-13T12:00:00Z"),
            ("Africa/Nairobi", "2026-12-13T12:00:00", "2026-12-13T09:00:00Z"),
            ("America/New_York", "2026-12-13T12:00:00", "2026-12-13T17:00:00Z"),
            ("America/New_York", "2026-07-13T12:00:00", "2026-07-13T16:00:00Z"),
            // Clocks go back from 2:00 to 1:00, so 1:30 comes twice.
            ("America/New_York", "2026-11-01T01:30:00", "2026-11-01T05:30:00Z"),
            // They go forward from 2:00 to 3:00, so 2:30 never comes.
            ("America/New_York", "2026-03-08T02:30:00", "2026-03-08T07:30:00Z"),
        ] {
            let date: DateTime = shows.parse().unwrap();
            let at = date.to_zoned_datetime(TimeZone::get(zone).unwrap()).unwrap().timestamp();
            assert_eq!(at.to_string(), wanted, "{zone} {shows}");
        }
    }
}
