# PostgreSQL testing

Use `phpunit.pgsql.xml` for PostgreSQL integration and concurrency tests. This suite destroys and recreates tables. Run it against a dedicated local test server, never against the shop database. It does not change the workstation `.env` or transfer SQLite data.

See the [28 November verification report](postgres-test-report.md) for observed results and deployment limits.

## Setup

Install PostgreSQL 16 and enable PHP's `pdo_pgsql` extension. Create a test login and an empty test database using a PostgreSQL administrator:

```sql
CREATE ROLE kaura_test LOGIN CREATEDB;
```

Set its password interactively in `psql` with `\password kaura_test`, then create the database:

```sql
CREATE DATABASE kaura_test OWNER kaura_test;
```

The test role needs `CREATEDB` solely to create isolated concurrency databases, which are removed afterward. It does not need superuser privileges. Do not grant this privilege to the production application role.

The profile defaults to `127.0.0.1:55432`, database/user `kaura_test`. Override `DB_PORT` for a local server using a different port. Export `DB_PASSWORD` privately in the test shell; avoid literal passwords in command history. `DB_HOST`, `DB_PORT`, `DB_DATABASE` and `DB_USERNAME` can be overridden through process environment variables. Database names must be `kaura_test` or start with `kaura_test_`, and the host must be loopback. The bootstrap refuses a cached application configuration, so use a clean checkout with no `bootstrap/cache/config.php`.

In a fresh isolated checkout, copy `.env.example` to `.env` and generate an application key after installing Composer dependencies. Preserve any existing workstation `.env`. Install dependencies and build frontend assets before running:

```bash
composer install --prefer-dist --no-interaction
npm ci
npm run build
php vendor/bin/phpunit --configuration phpunit.pgsql.xml
```

Use `--filter CheckoutConcurrencyTest` for the 11 two-process posting scenarios alone. Each scenario creates a unique `kaura_test_race_*` database, synchronizes both workers before they request the shared settings row lock, and checks persisted financial/stock results. The temporary `.sqlite` file in this mode is only a rendezvous-file prefix; application data is stored in PostgreSQL. SQLite retains its existing after-read/WAL race strategy.

The full suite covers account access, catalogue, stock, checkout, manual M-Pesa, approvals, collections, reports, returns, payouts and rollback guards. PostgreSQL sequence values can have gaps after rollbacks; receipt assertions check the reference against the actual sale ID. Migration roundtrip tests remove newer dependent migrations before older tables so foreign keys remain enforced.

The `postgres` job in `.github/workflows/tests.yml` runs the profile against a disposable PostgreSQL 16 service on Linux. The existing SQLite job remains a separate regression check. CI credentials are disposable test credentials.

For migration and recovery acceptance, use additional disposable databases to apply/reset/reapply the schema and restore a custom-format `pg_dump` using `pg_restore --exit-on-error --single-transaction`. Validate the restored data and constraints, following the [Contabo guide](contabo-deployment-guide.md). Automated application tests do not replace a recovery rehearsal or device/printer/mail acceptance on the target server.
