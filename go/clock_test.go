package harmony

import (
	"testing"
	"time"
)

func TestDatesMeanWhatTheyMeanInPHP(t *testing.T) {
	for _, try := range []struct{ zone, shows, want string }{
		{"UTC", "2026-12-13 12:00:00", "2026-12-13T12:00:00Z"},
		{"Africa/Nairobi", "2026-12-13 12:00:00", "2026-12-13T09:00:00Z"},
		{"America/New_York", "2026-12-13 12:00:00", "2026-12-13T17:00:00Z"},
		{"America/New_York", "2026-07-13 12:00:00", "2026-07-13T16:00:00Z"},
		// Clocks go back from 2:00 to 1:00, so 1:30 comes twice.
		{"America/New_York", "2026-11-01 01:30:00", "2026-11-01T05:30:00Z"},
		// They go forward from 2:00 to 3:00, so 2:30 never comes.
		{"America/New_York", "2026-03-08 02:30:00", "2026-03-08T07:30:00Z"},
	} {
		zone, err := time.LoadLocation(try.zone)
		if err != nil {
			t.Fatal(err)
		}
		date, _ := time.Parse(dateFormat, try.shows)
		if got := inZone(date, zone).UTC().Format(time.RFC3339); got != try.want {
			t.Errorf("%s %s: got %s, want %s", try.zone, try.shows, got, try.want)
		}
	}
}
