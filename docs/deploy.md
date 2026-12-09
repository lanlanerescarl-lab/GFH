# Deploying GFH to Fly.io and Supabase

This guide puts GFH on a live web address. It is written for Windows PowerShell. Fly builds the container on its own servers (`fly deploy --remote-only`), so Docker is not needed on your computer.

**Status: written, not run.** Nobody has run this guide yet. Each step names where it runs. The last section lists what is still unverified, and the first real deployment is where surprises will show up. When a step fails, copy the error text (never a password) and ask for help.

## Where each step runs

- **PowerShell** — your own computer, in the project folder.
- **Fly CLI** — `fly ...` commands typed in PowerShell.
- **Fly container** — a shell inside the running app, opened with `fly ssh console`.
- **Supabase SQL Editor** — in the browser, inside one Supabase project.

## 0. Decide the names and the region

1. **App name.** Pick a name nobody else on Fly has, for example `gfh-yourname`. Below, replace `NAME` with it. The address will be `https://NAME.fly.dev`.
2. **Region.** The app and every Supabase project must be in the same region. Singapore is `sin` on Fly and `ap-southeast-1` on Supabase. Tokyo is `nrt` on Fly and `ap-northeast-1` on Supabase. A database in another region makes every page slow, because each page makes several queries. A Supabase project cannot be moved later. Create a new one instead.
3. Open `fly.toml` and set `app = 'NAME'` and `primary_region` to your region.

## 1. Install the Fly tool and sign in

**PowerShell:**

```
iwr https://fly.io/install.ps1 -useb | iex
```

Close PowerShell and open it again, then:

```
fly version
fly auth login
```

Fly asks for a payment card when you sign up. See the cost note at the end.

## 2. Create the app and its storage

Session files and uploaded product photos live on a volume that survives restarts and deployments.

**Fly CLI:**

```
fly apps create NAME
fly volumes create gfh_storage --region sin --size 2 --app NAME --yes
```

Use your own region instead of `sin` if you chose Tokyo.

## 3. Prepare the core database in Supabase

1. In Supabase, create a project for the core database in your region. Save its database password in a password manager.
2. Open **Connect** and choose **Session pooler** (port 5432). Copy the **host** and the **project reference** (the short id that follows a dot in the user name, as in `postgres.PROJECTREF`). Copy the host exactly as shown. It differs between projects and regions.
3. GFH uses four database logins. Make a long random password for each in your password manager. The file `database/roles/01_create_roles.sql` uses `psql` commands that the Supabase SQL Editor does not accept, so run this block instead, after replacing the four `REPLACE_...` words.

**Supabase SQL Editor (core project):**

```sql
DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gfh_migrator') THEN
    CREATE ROLE gfh_migrator LOGIN PASSWORD 'REPLACE_MIGRATOR_PASSWORD';
  ELSE
    ALTER ROLE gfh_migrator PASSWORD 'REPLACE_MIGRATOR_PASSWORD';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gfh_app') THEN
    CREATE ROLE gfh_app LOGIN PASSWORD 'REPLACE_APP_PASSWORD';
  ELSE
    ALTER ROLE gfh_app PASSWORD 'REPLACE_APP_PASSWORD';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gfh_reader') THEN
    CREATE ROLE gfh_reader LOGIN PASSWORD 'REPLACE_READER_PASSWORD';
  ELSE
    ALTER ROLE gfh_reader PASSWORD 'REPLACE_READER_PASSWORD';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gfh_core_app') THEN
    CREATE ROLE gfh_core_app LOGIN PASSWORD 'REPLACE_CORE_APP_PASSWORD';
  ELSE
    ALTER ROLE gfh_core_app PASSWORD 'REPLACE_CORE_APP_PASSWORD';
  END IF;
END
$$;
```

4. Open `database/roles/02_prepare_database.sql`, copy everything except the line that starts with `\set`, and run it in the same SQL Editor.

Only `gfh_migrator` and `gfh_core_app` are used on the core project. The other two exist so the same block works everywhere.

## 4. Make the encryption key and back it up

**PowerShell:**

```
php -r "echo 'base64:' . base64_encode(random_bytes(32)), PHP_EOL;"
```

Save the result in a password manager right now. GFH encrypts every organization's database address with this key (`APP_KEY`). If you lose it or change it, every stored connection becomes unreadable.

## 5. Give the app its settings

Every setting from `.env.example` is set as a Fly secret. Replace the words that start with `REPLACE_`, and keep each `NAME=value` pair inside single quotes, so PowerShell does not change special characters. `--stage` stores the secrets now and applies them at the first deploy.

The user names have the form `role.PROJECTREF`. If a password contains special characters, it is safest to choose a password with only letters and digits, because a database address needs `@`, `:`, `/`, `#` and `?` written as `%40`, `%3A`, `%2F`, `%23` and `%3F`.

**Fly CLI:**

```
fly secrets set --stage --app NAME 'APP_ENV=production' 'APP_DEBUG=false' 'APP_URL=https://NAME.fly.dev' 'LOG_LEVEL=warning' 'APP_KEY=REPLACE_APP_KEY'
fly secrets set --stage --app NAME 'CORE_DB_HOST=REPLACE_POOLER_HOST' 'CORE_DB_PORT=5432' 'CORE_DB_NAME=postgres' 'CORE_DB_SSLMODE=require'
fly secrets set --stage --app NAME 'CORE_DB_USER=gfh_core_app.REPLACE_PROJECTREF' 'CORE_DB_PASSWORD=REPLACE_CORE_APP_PASSWORD'
fly secrets set --stage --app NAME 'CORE_DB_MIGRATOR_USER=gfh_migrator.REPLACE_PROJECTREF' 'CORE_DB_MIGRATOR_PASSWORD=REPLACE_MIGRATOR_PASSWORD'
fly secrets set --stage --app NAME 'SESSION_IDLE_MINUTES=30' 'SESSION_ABSOLUTE_HOURS=12' 'LOGIN_MAX_ATTEMPTS=5' 'LOGIN_LOCKOUT_MINUTES=15' 'RESET_TOKEN_HOURS=24'
```

That covers `APP_ENV`, `APP_DEBUG`, `APP_URL`, `LOG_LEVEL`, `APP_KEY`, `CORE_DB_HOST`, `CORE_DB_PORT`, `CORE_DB_NAME`, `CORE_DB_USER`, `CORE_DB_PASSWORD`, `CORE_DB_MIGRATOR_USER`, `CORE_DB_MIGRATOR_PASSWORD`, `CORE_DB_SSLMODE`, `SESSION_IDLE_MINUTES`, `SESSION_ABSOLUTE_HOURS`, `LOGIN_MAX_ATTEMPTS`, `LOGIN_LOCKOUT_MINUTES` and `RESET_TOKEN_HOURS`. The per-organization `MIGRATOR_URL_<SLUG>` setting is used only for a moment during step 9 and is not stored.

## 6. Deploy

**Fly CLI**, from the project folder (where `fly.toml` is):

```
fly deploy --remote-only --ha=false --app NAME
```

The first build takes a few minutes. If it fails, the last lines of the output usually say why, for example a missing PHP extension or a wrong path. Copy those lines.

## 7. Create the core tables

**Fly CLI:**

```
fly ssh console --app NAME -C "sh -c 'cd /var/www/html && php bin/migrate.php --core'"
```

Then apply the permissions. Open `database/roles/03_grant_core.sql`, copy everything except the line that starts with `\set`, and run it.

**Supabase SQL Editor (core project):** paste and run it.

## 8. Create the first Super Admin

**Fly CLI:**

```
fly ssh console --app NAME
```

**Fly container:**

```
cd /var/www/html
php bin/create-user.php --email=you@example.com --name=Owner --group-role=super_admin --generate-password
exit
```

The command prints a password once. Save it. Then sign in at `https://NAME.fly.dev/superadmin/sign-in`.

## 9. Add an organization

Each organization has its own Supabase project, in the same region, and its own set of four logins.

1. **Supabase SQL Editor (the organization's project):** run the role block from step 3 with new random passwords, then the body of `database/roles/02_prepare_database.sql` (without the `\set` line).
2. **Browser:** open `https://NAME.fly.dev/superadmin/organizations/new` and fill in the name, short name and slug. Paste the two session-pooler addresses, which look like this (the words in capitals are yours):

```
postgresql://gfh_app.REPLACE_PROJECTREF:REPLACE_APP_PASSWORD@REPLACE_POOLER_HOST:5432/postgres?sslmode=require
postgresql://gfh_reader.REPLACE_PROJECTREF:REPLACE_READER_PASSWORD@REPLACE_POOLER_HOST:5432/postgres?sslmode=require
```

   The page puts you on the setup page with status Suspended and "Migrations pending".
3. **Fly container** (this keeps the migrator login out of the stored settings, because the variable disappears when you leave the shell). The variable name is `MIGRATOR_URL_` plus the slug in capitals, with hyphens written as underscores:

```
fly ssh console --app NAME
```

```
export MIGRATOR_URL_SLUG='postgresql://gfh_migrator.REPLACE_PROJECTREF:REPLACE_MIGRATOR_PASSWORD@REPLACE_POOLER_HOST:5432/postgres?sslmode=require'
cd /var/www/html
php bin/migrate.php --org=slug
exit
```

4. **Supabase SQL Editor (the organization's project):** open `database/roles/04_grant_org.sql`, copy everything except the `\set` line, and run it.
5. **Browser:** on the setup page click **Check again**. When it says the reader is ready, click **Activate organization**.

## 10. Check that it works

**PowerShell:**

```
Invoke-RestMethod -Uri "https://NAME.fly.dev/health"
```

It should answer with `ok` and show no PHP version. Then check that private things are hidden:

```
try { Invoke-WebRequest -Uri "https://NAME.fly.dev/.env" -UseBasicParsing } catch { $_.Exception.Response.StatusCode.value__ }
```

It should print `403` or `404`.

**Survives a restart.** Sign in, then restart the machine and reload the page. You should still be signed in, and uploaded photos should still load:

```
fly machine list --app NAME
fly machine restart MACHINEID --app NAME
```

**Before a demo.** Free Supabase projects pause after about a week without use. Open each project's dashboard the day before, and use **Check again** on the Super Admin organization pages.

## Cost

Fly asks for a card even for small apps. One small always-on machine with a 2 GB volume costs a few dollars a month. Fly's free credit may cover part of it. Check Fly's current pricing page for your account. Supabase's free plan allows two active projects per account and pauses unused ones.

## When something goes wrong

- **See the logs:** `fly logs --app NAME`. The application's own log is `/var/www/html/storage/logs/app.log` inside the container.
- **The app cannot reach a database:** check the pooler host, port 5432, `sslmode=require`, the `role.PROJECTREF` user name and the password.
- **A Supabase project is paused:** open its dashboard, restore it, wait a minute or two and try again.
- **Wrong or changed `APP_KEY`:** organization pages fail with a decryption error. Restore the saved key with `fly secrets set`, or register each organization's connection again.
- **The machine runs out of memory:** give it 1 GB, either in `fly.toml` (`memory = '1gb'`) or with `fly scale memory 1024 --app NAME`.

## Not yet verified

These could not be tested where this guide was written. Check them on the first deployment:

- The Docker image builds on Fly, including `php bin/publish-assets.php` during the build.
- The trusted proxy ranges in `docker/apache-gfh.conf` (marked UNVERIFIED) against Fly's current documentation, and that login lockouts count per visitor.
- That `fly ssh console` sessions see the secrets as environment variables. If a command says a setting is missing, run `printenv` inside the container to check.
- The `fly.toml` settings, including the `/health` check.
- The SQL blocks in the Supabase SQL Editor.
- That sessions and uploaded photos survive `fly machine restart`.
