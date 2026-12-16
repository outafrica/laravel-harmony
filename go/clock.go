package harmony

import (
	"cmp"
	"context"
	"database/sql"
	"errors"
	"fmt"
	"time"
	_ "time/tzdata" // For servers without a list of timezones.

	"go.laravel.com/config"
	"go.laravel.com/db"
)

const dateFormat = "2006-01-02 15:04:05"

// clock reads and writes Sanctum's dates, which only say what PHP's clock
// showed, not in which timezone.
type clock struct {
	// zone is PHP's app.timezone.
	zone *time.Location
	// database is the timezone of PHP's MySQL connection, or "" if it has the
	// server's. MySQL changes a timestamp from this timezone to the one of the
	// connection that reads it, and Laravel Go's connection uses UTC.
	database string
}

func newClock(env *config.Env) (clock, error) {
	zone, err := time.LoadLocation(env.String("HARMONY_TIMEZONE", "UTC"))
	if err != nil {
		return clock{}, fmt.Errorf("harmony: HARMONY_TIMEZONE: %w", err)
	}

	return clock{zone, env.String("HARMONY_DATABASE_TIMEZONE", "")}, nil
}

func isMySQL(ctx context.Context) bool {
	dialect := db.From(ctx).Dialect()

	return dialect == db.MySQL || dialect == db.MariaDB
}

// read returns the moment that PHP means by a date that Go read.
func (c clock) read(ctx context.Context, date time.Time) (time.Time, error) {
	if isMySQL(ctx) {
		back, err := db.SelectOne[sql.NullTime](ctx,
			"select convert_tz(cast(? as datetime), '+00:00', coalesce(nullif(?, ''), @@global.time_zone))",
			date.UTC().Format(dateFormat), c.database)
		if err != nil {
			return time.Time{}, err
		}
		if !back.Valid {
			return time.Time{}, errors.New("harmony: MySQL doesn't know the timezone " + cmp.Or(c.database, "of its own server"))
		}
		date = back.Time
	}

	return inZone(date, c.zone), nil
}

// inZone returns the moment at which a clock in zone shows what date shows in
// UTC. When clocks change, some times come twice and some never. As PHP does,
// this then counts as if they had not changed yet.
func inZone(date time.Time, zone *time.Location) time.Time {
	at := func(day int) time.Time {
		_, offset := date.AddDate(0, 0, day).In(zone).Zone()

		return date.Add(-time.Duration(offset) * time.Second)
	}
	before, after := at(-1), at(1)
	shows := date.UTC().Format(dateFormat)
	if before.In(zone).Format(dateFormat) != shows && after.In(zone).Format(dateFormat) == shows {
		return after
	}

	return before
}

// write returns the value to store for a moment, so that PHP reads it back.
func (c clock) write(ctx context.Context, at time.Time) any {
	shows := at.In(c.zone).Format(dateFormat)
	if isMySQL(ctx) {
		return db.Raw("convert_tz(cast(? as datetime), coalesce(nullif(?, ''), @@global.time_zone), '+00:00')", shows, c.database)
	}

	return shows
}
