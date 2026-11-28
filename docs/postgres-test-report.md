# PostgreSQL verification — 28 November 2026

## Result

The complete application suite passed on **PostgreSQL 16.16: 247 tests, 2,940 assertions**, including all 11 two-process posting races. No production database was used, and the workstation `.env` and shop data were not changed. No application-code change was required by this run.

The environment was Windows with PHP 8.4.27, PHPUnit 12.5.45 and `pdo_pgsql`. A temporary PostgreSQL cluster listened only on `127.0.0.1:55432`. Tests used the non-superuser `kaura_test` role; `CREATEDB` was granted only to create disposable race databases. The production application role does not need that privilege.

## Checks performed

| Check | Observed result |
| --- | --- |
| Full PostgreSQL application suite | 247 tests / 2,940 assertions passed; final run approximately 286 seconds. |
| Final SQLite regression suite | 247 tests / 2,940 assertions passed after the PostgreSQL test adaptations. |
| PostgreSQL concurrent posting | All 11 scenarios passed: last-unit cash checkout, duplicate incoming M-Pesa code, duplicate verification, final-balance collection, count approval, expense, void, restock, refund, retained credit and credit payout. |
| Migration lifecycle | All 18 migrations applied, reset and reapplied successfully in an additional empty test database. |
| Populated backup/restore | Custom-format `pg_dump` restored with `pg_restore --exit-on-error --single-transaction`; all 39 public tables matched by sorted row-data SHA-256 hashes and row counts. All restored constraints were validated. Fixtures included 24 products, 15 sales, 18 payments, 45 stock movements and 94 audit events. |
| Database-backed runtime storage | Cache write/read, exclusive cache lock, session write/read/delete, queue insert/reserve/delete passed against an isolated restored database. This checks queue storage, not external job delivery. |
| Test isolation guard | An ordinary database name (`kaura`) was rejected by the PostgreSQL PHPUnit bootstrap before application tests ran. |
| Static analysis and formatting | PHPStan passed; Pint passed for changed PHP files. |

## Test changes

- Added `phpunit.pgsql.xml` and a bootstrap that permits only local `kaura_test` database names and refuses cached application configuration.
- Extended the existing race harness to create a separate PostgreSQL database per scenario. Both workers rendezvous before requesting the shared shop-settings lock. SQLite retains its after-read/WAL synchronization.
- Removed receipt/export assumptions that generated IDs begin at 1. PostgreSQL sequences retain gaps after transaction rollback.
- Made migration roundtrip tests unwind newer PostgreSQL foreign-key dependencies before older tables. SQLite keeps its existing strategy because its populated-table rebuilds cannot run inside the `RefreshDatabase` transaction.
- Used a PostgreSQL trigger for the intentional audit-write failure test, preserving database-level rollback verification. Replaced the SQLite-only integrity query in the demo fixture test with a PostgreSQL constraint-validation check when appropriate.
- Added a PostgreSQL 16 GitHub Actions job. The job is configured; a remote CI execution was not performed in this session.

Run instructions are in [PostgreSQL testing](postgres-testing.md). Local raw PHPUnit outputs/JUnit files, backup dumps and smoke scripts are under the ignored `.codex/pg-testing` directory; generated test credentials are not committed. The temporary PostgreSQL server was stopped after testing; no Windows service was installed.

## Remaining deployment acceptance

Repeat the PostgreSQL profile on the Ubuntu/Contabo target or equivalent staging environment, using its PHP and PostgreSQL versions. Verify actual SMTP delivery, HTTPS, service restarts, off-server backup retrieval, recovery time, shop opening reconciliation and printer/device behavior there. These local results do not claim target-server deployment acceptance or migrate any existing SQLite data.
