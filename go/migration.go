package harmony

import (
	"context"

	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/schema"
)

// createTable creates the table that the "harmony" driver uses. The PHP and
// Rust packages have a migration with the same name. It is recorded in the
// shared migrations table, so whichever app runs first creates the table and
// the others skip it.
func createTable(ctx context.Context) error {
	if session := config.From(ctx).Session; session.Driver == "harmony" && session.Connection != "" {
		ctx = db.Connection(ctx, session.Connection)
	}

	return schema.Create(ctx, table, func(table *schema.Blueprint) {
		table.String("id").Primary()
		table.String("user_id").Nullable().Index()
		table.String("ip_address").Length(45).Nullable()
		table.Text("user_agent").Nullable()
		table.LongText("payload")
		table.BigInteger("last_activity").Index()
	})
}
