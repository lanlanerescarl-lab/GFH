# Database roles

GFH uses four PostgreSQL roles so that a bug or a stolen web credential cannot change the schema or rewrite history.

| Role | Used by | Rights |
| --- | --- | --- |
| `gfh_migrator` | `bin/` scripts only | Creates and alters tables, owns them |
| `gfh_app` | Web requests to an organization database | SELECT, INSERT, UPDATE on tables. Only SELECT and INSERT on `stock_movements` and `audit_log`. DELETE only on `product_images` and `price_tiers`. Cannot change `schema_migrations` |
| `gfh_reader` | Super Admin app | SELECT on the `org_contract` views only |
| `gfh_core_app` | Web requests to the core database | SELECT on everything; INSERT and UPDATE on accounts, memberships, customers, addresses and reset tokens; DELETE on `customer_addresses`; INSERT, UPDATE and DELETE on `organization_role_permissions`; INSERT on `organizations` and `organization_features`; column-level UPDATE on `organizations (status, reader_connection_encrypted)` only; INSERT only on `audit_log` and `login_attempts` |

The append-only tables (`audit_log` in both kinds of database, and `stock_movements`) are also protected by triggers,
so even a role that was granted UPDATE or DELETE by mistake cannot change them.

## Scripts and when to run them

| Script | Run | Where |
| --- | --- | --- |
| `01_create_roles.sql` | once per server, before anything else | any database, as superuser |
| `02_prepare_database.sql` | once per database, before its first migration | each database, as superuser |
| `03_grant_core.sql` | after migrating the core database, and after any migration that adds a table | core database, as superuser |
| `04_grant_org.sql` | after migrating an organization database, and after any migration that adds a table | each organization database, as superuser |

Every script is safe to run again. After pulling a new stage, run the migrations and then `03_grant_core.sql` / `04_grant_org.sql` again, so new tables and views get their grants (Stage 3 needs `04_grant_org.sql` to let the web role read the `org_contract` views). The scripts assume the default schema `public`.

## Order of steps on an empty server

1. Create the empty databases: `createdb -h localhost -U postgres gfh_core` and `createdb -h localhost -U postgres gfh_org_demo`
2. `01_create_roles.sql`, then `02_prepare_database.sql` in both databases.
3. Put the migrator credentials in `.env` (`CORE_DB_MIGRATOR_USER`, `CORE_DB_MIGRATOR_PASSWORD`, and `MIGRATOR_URL_DEMO` for the organization).
4. `php bin/migrate.php --core`, register the organization with `php bin/make-org.php`, then `php bin/migrate.php --org=demo`.
5. `03_grant_core.sql` in the core database and `04_grant_org.sql` in the organization database.

The full commands, with example values, are repeated in `docs/setup.md` in Stage 9.

## Super Admin reader connection (each teammate and the owner)

The Super Admin console reads each organization's `org_contract` views using `gfh_reader` (never `gfh_app`). Each organization database has its own `gfh_reader` password, and the owner stores each organization's reader URL encrypted in the core registry (`organizations.reader_connection_encrypted`).

### What each teammate must do in their own organization database

1. Run `database/roles/01_create_roles.sql` once as a superuser (with a long random `reader_password` for `gfh_reader`).
2. Run the organization migrations (including `0005_contract_views.sql` so the `org_contract` schema and views exist).
3. Run `database/roles/04_grant_org.sql` as a superuser on that organization database so `gfh_reader` has `CONNECT`, `USAGE` on `org_contract`, and `SELECT` on the `org_contract` views only (and no access to `public`).
4. Share the `gfh_reader` connection URL with the owner through a private channel (never commit it to the repository). On Supabase through the pooler, the username looks like `gfh_reader.<project-ref>`:
   `postgresql://gfh_reader.<project-ref>:YOUR_READER_PASSWORD@host::5432/postgres?sslmode=require`

### How the owner stores or clears it

Set `GFH_READER_URL` in the shell (or omit it to type the URL at the hidden prompt; never pass it as a command-line argument) and run the interim CLI:

```powershell
$env:GFH_READER_URL = "postgresql://gfh_reader:YOUR_READER_PASSWORD@127.0.0.1:5432/gfh_org_demo?sslmode=prefer"
php bin/set-org-reader.php --org=demo
Remove-Item Env:GFH_READER_URL
```

- By default, the CLI connects with a 2-second connect timeout, 5-second statement timeout, and `default_transaction_read_only = on`, checks `SELECT contract_version FROM org_contract.contract_info` (expecting version `1`), encrypts the URL with `APP_KEY`, stores it in `organizations.reader_connection_encrypted`, and writes a core `audit_log` entry (`organization.reader_set`) with no password.
- Pass `--no-test` to store a URL without connecting first (for example while a remote database is paused).
- Pass `--clear` (`php bin/set-org-reader.php --org=demo --clear`) to remove the stored reader URL and record `organization.reader_cleared`.

## Registering an organization from the Super Admin

The Super Admin registration form (`/superadmin/organizations/new`, Batch PM.1) writes only to the core registry (`organizations`, `organization_features`, and `audit_log`) with initial status `suspended`. It never creates a database, never runs migrations, and never writes to an organization database.

Before opening the form, someone with database administrator rights must prepare the organization's PostgreSQL database:

1. Create the empty organization database.
2. Run `database/roles/01_create_roles.sql` once per database server (with unique, long random passwords for `gfh_migrator`, `gfh_app`, and `gfh_reader`).
3. Run `database/roles/02_prepare_database.sql` on the new organization database.

The form requires two PostgreSQL connection URLs on port `5432` (in production, hosts must resolve only to public IP addresses):

- **Application database URL (`gfh_app`):** username `gfh_app` or `gfh_app.<suffix>` (for example a Supabase pooler username). Tested read-only with `SELECT current_user` and stored encrypted in `organizations.connection_encrypted`.
- **Reader database URL (`gfh_reader`):** username `gfh_reader` or `gfh_reader.<suffix>`. Tested read-only with `to_regclass('org_contract.contract_info')` (and `SELECT contract_version` when present) and stored encrypted in `organizations.reader_connection_encrypted`.

After registration, the setup page (`/superadmin/organizations/{slug}/setup`) shows whether migrations are pending or ready and gives the exact `MIGRATOR_URL_<SLUG>`, `php bin/migrate.php --org=<slug>`, and `database/roles/04_grant_org.sql` commands to run before activating the organization (PM.2). Ensure `database/roles/03_grant_core.sql` has been rerun on the core database (local, test, and production) so `gfh_core_app` holds the PM.1 `INSERT` and column-level `UPDATE` grants.

Managed hosting: confirm in the host's current documentation how its own API roles (for example `anon` and `authenticated`
on Supabase) are restricted. The grant scripts revoke their table rights but do not replace that check.
