# Kaura deployment guide: Contabo VPS

Prepared 28 November 2026. These instructions target an **existing Contabo Ubuntu/Debian server accessed as root**, alongside other hosted projects, using Nginx, PHP-FPM and PostgreSQL. Ubuntu 24.04/PHP 8.3 paths are examples; use compatible installed versions after the checks below. Commands run in **Bash on the server**, unless labelled otherwise. This is a runbook, not evidence of a completed server deployment.

## 1. Deployment choices and prerequisites

This repository uses Laravel 13, PHP `^8.3`, React 19, Inertia 3 and Vite+. CI uses Node 22; use at least **22.18.0** on that line to satisfy locked frontend dependencies, or a compatible newer runtime. Use Composer 2 and both committed lockfiles. Check spare CPU, RAM and disk alongside the existing projects; measure asset-build memory and allow space for database backups.

The deployment database is **PostgreSQL**, including database-backed sessions, cache and queues. The [local PostgreSQL verification](postgres-test-report.md) passed the application suite, 11 concurrency scenarios and a populated restore check; repeat acceptance on staging before launch. The existing `kaura:backup-check` command supports SQLite only and must not be used for this deployment.

Prepare:

- A Contabo VPS, its public IP and console/recovery access.
- A domain or subdomain, for example `shop.example.com`, with an A record pointing at the VPS. Add an AAAA record only if IPv6 routing and firewall rules work.
- The real repository clone URL and a reviewed commit SHA/tag. Give the server a read-only deploy key for a private repository; do not embed access tokens in clone URLs.
- A working transactional SMTP account and verified sender domain, including the provider's SPF/DKIM requirements.
- Protected off-server backup storage and a person responsible for checking backup failures.

Replace every example domain, IP, repository URL, commit and mail credential. Never upload the workstation `.env`, demo SQLite database or `storage/app/qa` to production. For an existing real shop, plan a consistent data transfer and reconciliation separately; the initial setup below creates an empty shop.

## 2. Check the existing server as root

From local PowerShell:

```powershell
ssh root@SERVER_IP
```

Run these read-only checks in the root shell. Missing commands identify components to install; they do not require reinstalling the server:

```bash
cat /etc/os-release
whoami
php -v
php -m
composer --version
node --version
npm --version
psql --version
nginx -v
command -v php composer node npm psql certbot runuser setfacl
systemctl list-units --type=service --all 'php*-fpm.service' 'postgresql*' 'nginx*' 'apache2*' 'cron*'
ls -l /run/php/
nginx -T
ss -ltnp
free -h
df -h
```

Inspect `nginx -T` locally; existing virtual hosts may contain private details. Identify the active web server, installed PHP-FPM versions/sockets, PostgreSQL cluster/port and certificate manager. If Apache, a hosting panel or a container proxy owns ports 80/443, add Kaura through that existing arrangement. The Nginx configuration below assumes Nginx serves the sites directly.

Keep the current root SSH access and existing firewall rules. This deployment requires no new SSH user, global firewall reset, OS upgrade or removal of other sites. Add only missing HTTP/HTTPS access through the existing firewall arrangement, preserving ports used by the other projects. See [Contabo firewall documentation](https://docs.contabo.com/docs/network-services/firewall/).

Use a separate `/var/www/kaura` directory, hostname, PostgreSQL role/database, PHP-FPM pool/socket and `kaura-queue` service. Root administers deployment; PHP-FPM and the queue run as the existing web-service account, illustrated here as `www-data`.

## 3. Reuse installed runtimes

Reuse compatible installations. PHP must satisfy `^8.3` and include `pdo_pgsql` and the locked dependencies' extensions; use Composer 2 and a Node version satisfying `package-lock.json`. Select Kaura's runtime in this shell without changing the default PHP/Node versions used by other projects.

On Ubuntu 24.04, these are examples of **individual missing-package installs**. Run only the lines for components confirmed missing:

```bash
apt update
apt install -y php8.3-pgsql
apt install -y acl
apt install -y postgresql postgresql-contrib
apt install -y certbot python3-certbot-nginx
```

Match PHP extension packages to the selected CLI/FPM version. Install Nginx/PHP-FPM/cron only if missing and appropriate to the current hosting arrangement. Preserve the installed PostgreSQL cluster/version. Package installation can start or reload shared services, so plan missing-package work around existing traffic.

If missing, install Composer 2 using the checksum-verified [Composer instructions](https://getcomposer.org/download/) and Node using [Node.js downloads](https://nodejs.org/en/download) or a version manager. A per-shell runtime selection avoids replacing another site's runtime.

```bash
php -v
composer --version
node --version
npm --version
php -m
```

The remaining examples use `php` for CLI commands, `/usr/bin/php` in systemd and PHP 8.3-FPM paths. If selecting an existing PHP 8.4 runtime, substitute its CLI executable, pool directory and service name throughout. Do not change system-wide PHP alternatives to fit the examples. Composer's platform check is authoritative. Configure Kaura-specific PHP settings in its pool below rather than editing the shared `php.ini`.

Root runs Composer's project scripts with explicit opt-in below; deploy trusted source. Keep the web/queue processes under the web account.

## 4. Fetch a reviewed application version

First confirm `/var/www/kaura` does not already contain another project. The clone below is for a new path; if it already exists, inspect it and use the update procedure or another directory. Stop on a failed command.

```bash
install -d -o root -g www-data -m 2750 /var/www/kaura
git clone REPOSITORY_URL /var/www/kaura
cd /var/www/kaura
git checkout --detach REVIEWED_COMMIT_SHA
git rev-parse HEAD
cp .env.example .env
chmod 640 .env
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
composer check-platform-reqs --no-dev
```

Record the SHA in your deployment log. Do not run `composer update`, `composer setup`, `composer run dev` or any development/demo seeder on production. `composer setup` includes key generation and migrations; production steps must be controlled separately.

## 5. Configure the production environment

Check that the proposed role/database names are unused:

```bash
runuser -u postgres -- psql -c "SELECT rolname FROM pg_roles WHERE rolname = 'kaura';"
runuser -u postgres -- psql -c "SELECT datname FROM pg_database WHERE datname = 'kaura';"
```

If either already belongs to another project, choose distinct names and update the environment and backup commands. Create only Kaura's new database and login before migrations:

```bash
runuser -u postgres -- createuser --pwprompt kaura
runuser -u postgres -- createdb --owner=kaura kaura
```

Enter a strong database password interactively. The application role must have no superuser, role-creation or database-creation privileges. Use the installed PostgreSQL cluster's local host/port; the examples use 5432. Preserve networking/authentication rules needed by other projects. Add a database/user-specific local password authentication rule only if needed; do not expose PostgreSQL externally for Kaura or use `trust`. Confirm the login without putting the password on the command line:

```bash
psql -h 127.0.0.1 -U kaura -d kaura -W -c 'SELECT current_database(), current_user;'
```

Edit `/var/www/kaura/.env` with `nano .env`. Preserve other required defaults and set:

```dotenv
APP_NAME="Kaura Hardware"
APP_ENV=production
APP_KEY=
APP_DEBUG=false
APP_URL=https://shop.example.com
APP_MAINTENANCE_DRIVER=file

LOG_CHANNEL=stack
LOG_STACK=daily
LOG_LEVEL=warning
LOG_DAILY_DAYS=14

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=kaura
DB_USERNAME=kaura
DB_PASSWORD="YOUR_DATABASE_PASSWORD"

SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
SESSION_DOMAIN=null
CACHE_STORE=database
QUEUE_CONNECTION=database
FILESYSTEM_DISK=local

MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_HOST=smtp.PROVIDER.example
MAIL_PORT=587
MAIL_USERNAME="YOUR_SMTP_USERNAME"
MAIL_PASSWORD="YOUR_SMTP_PASSWORD"
MAIL_FROM_ADDRESS="accounts@example.com"
MAIL_FROM_NAME="${APP_NAME}"

VITE_APP_NAME="${APP_NAME}"
```

Port 587 with `smtp` uses STARTTLS when offered; use the provider's required settings, for example `smtps` on 465. Quote secrets correctly for dotenv and never paste them into tickets or shell arguments. Employee verification and password resets need real delivery; `MAIL_MAILER=log` is unsuitable here.

The application timezone in `config/app.php` is UTC; shop workflows explicitly use Africa/Nairobi. Keep this behavior. Adding an unsupported `APP_TIMEZONE` variable does not change it.

For this guide's browser-rendered setup, change `'enabled' => true` to `'enabled' => false` under `ssr` in `config/inertia.php`. Track this as a deployment configuration change and reapply it during updates. This setting currently has no environment override. No SSR process is needed with it disabled. If you retain SSR instead, build with `npm run build:ssr` and supervise `php artisan inertia:start-ssr` separately; test that configuration before launch.

Only for a **new empty installation**:

```bash
php artisan key:generate --force
```

Keep the generated `APP_KEY` in protected backups. Never regenerate it during updates or recovery: encrypted sessions and stored authentication secrets depend on it.

## 6. Build, migrate and set permissions

```bash
npm ci
npm run build
test -f public/build/manifest.json
test ! -f public/hot
php artisan migrate --force
php artisan migrate:status
```

Install frontend dev dependencies for the build; build tools are declared there. Do not copy Windows `node_modules` onto Linux. The build invokes PHP through Wayfinder and downloads configured fonts, so PHP/vendor and outbound network access must be available. If `public/hot` exists, remove that stale development marker before serving traffic.

Keep code owned by root and grant the web account writes only where needed. Apply these permissions only to Kaura:

```bash
chown -R root:www-data /var/www/kaura
chmod -R o-rwx /var/www/kaura
chmod 640 .env
setfacl -R -m u:www-data:rX /var/www/kaura
setfacl -R -m u:www-data:rwX storage bootstrap/cache
setfacl -R -d -m u:www-data:rwX storage bootstrap/cache
php artisan optimize
```

PostgreSQL manages its own data directory; the web user does not need write access to the repository's `database` directory. Do not use `chmod 777`. The public storage symlink is unnecessary for the current guide; create one only for deliberately public assets, never for backups/private files.

## 7. Configure Nginx and HTTPS

Check that the pool filename and socket below are unused, then create `/etc/php/8.3/fpm/pool.d/kaura.conf`. Substitute the selected PHP-FPM version and existing web account if different:

```ini
[kaura]
user = www-data
group = www-data
listen = /run/php/kaura.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 4
pm.process_idle_timeout = 10s
pm.max_requests = 500
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
php_admin_value[upload_max_filesize] = 10M
php_admin_value[post_max_size] = 10M
```

Four workers are an initial limit; size it for spare memory alongside the other pools. Validate and gracefully reload the selected FPM service:

```bash
php-fpm8.3 -t
systemctl reload php8.3-fpm
```

Inspect `nginx -T` for hostname conflicts. Create a new `/etc/nginx/sites-available/kaura` for an unused hostname, preserving other virtual hosts:

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name shop.example.com;
    root /var/www/kaura/public;
    index index.php;
    access_log /var/log/nginx/kaura-access.log;
    error_log /var/log/nginx/kaura-error.log;
    charset utf-8;
    client_max_body_size 10m;

    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt { access_log off; log_not_found off; }

    location ~ ^/index\.php(/|$) {
        fastcgi_pass unix:/run/php/kaura.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }

    location ~ \.php$ { return 404; }
    location ~ /\.(?!well-known).* { deny all; }
}
```

Check that `/etc/nginx/sites-enabled/kaura` is unused, then enable the new site and obtain its certificate. If the host already uses a panel or another certificate manager, use that manager for Kaura instead of adding Certbot alongside it:

```bash
ln -s /etc/nginx/sites-available/kaura /etc/nginx/sites-enabled/kaura
nginx -t
systemctl reload nginx
certbot --nginx -d shop.example.com --redirect
nginx -t
certbot renew --cert-name shop.example.com --dry-run
systemctl status certbot.timer
```

Keep the existing default and other enabled sites. Resolve a hostname conflict specifically rather than removing their configurations. The document root must be `public`, never the repository root. Verify Kaura's HTTPS/redirection and check that existing sites still respond after the validated reload. For a CDN/reverse proxy, separately configure trusted proxies and HTTPS forwarding; this runbook assumes direct Nginx TLS termination.

## 8. Supervise the queue and schedule backups

Check that the service name is unused, then create `/etc/systemd/system/kaura-queue.service`. Match `ExecStart` to the PHP binary selected for Kaura and `User`/`Group` to its web account:

```ini
[Unit]
Description=Kaura database queue worker
After=network.target php8.3-fpm.service postgresql.service

[Service]
User=www-data
Group=www-data
WorkingDirectory=/var/www/kaura
ExecStart=/usr/bin/php /var/www/kaura/artisan queue:work database --sleep=3 --tries=3 --timeout=60 --max-time=3600
Restart=always
RestartSec=5
KillSignal=SIGTERM
TimeoutStopSec=90
UMask=0007

[Install]
WantedBy=multi-user.target
```

```bash
systemctl daemon-reload
systemctl enable --now kaura-queue
systemctl status kaura-queue --no-pager
```

The 60-second job timeout stays below the database queue's default 90-second retry interval. Notifications may currently run synchronously; the worker supports queued work and must still be checked after updates.

`routes/console.php` currently defines no scheduled business tasks. Backups will not happen merely by running Laravel's scheduler. Create the PostgreSQL backup script in section 9, then create `/etc/cron.d/kaura-backup`:

```cron
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
15 0 * * * postgres /usr/bin/flock -n /var/backups/kaura/backup.lock /usr/local/sbin/kaura-pg-backup >> /var/backups/kaura/backup.log 2>&1
```

This runs at **00:15 in the server's timezone**, or 03:15 Nairobi if the server uses UTC. Confirm using `timedatectl`. Give cron files root ownership and mode 0644. If future application schedules are added, add a separate every-minute `php artisan schedule:run` entry; it does not replace the backup entry above.

## 9. PostgreSQL backups and recovery rehearsal

Prepare a private backup directory:

```bash
install -d -o postgres -g postgres -m 700 /var/backups/kaura
```

Create `/usr/local/sbin/kaura-pg-backup`, owned by root with mode 0755:

```bash
#!/bin/bash
set -euo pipefail
umask 077
backup_file="/var/backups/kaura/kaura-$(date -u +%Y%m%dT%H%M%SZ)-$$.dump"
/usr/bin/pg_dump --format=custom --file="$backup_file" kaura
/usr/bin/sha256sum "$backup_file" > "$backup_file.sha256"
printf 'Backup completed: %s\n' "$backup_file"
```

Run it as the local PostgreSQL administrator using peer authentication:

```bash
runuser -u postgres -- /usr/local/sbin/kaura-pg-backup
```

A successful dump and checksum do not establish recoverability. Restore a selected dump into a fresh, isolated database, substituting its actual filename:

```bash
runuser -u postgres -- createdb --owner=kaura kaura_restore_check
runuser -u postgres -- pg_restore --exit-on-error --single-transaction --no-owner --role=kaura \
    --dbname=kaura_restore_check /var/backups/kaura/SELECTED_BACKUP.dump
```

Use a fresh restore database name for each rehearsal. Verify constraints and table counts against the backup-time baseline, then connect an isolated application instance to that restored database and verify business workflows. Disable outbound mail and restrict access there. Do not point production at the rehearsal database. Remove the disposable database only after verifying its name and completing the checks. `kaura:backup-check` deliberately refuses PostgreSQL and is not part of this procedure.

Back up the dump and checksum, `.env`/`APP_KEY`, private application files, exact commit SHA, built assets and Nginx/systemd/cron configurations. Preserve PostgreSQL role definitions securely with `pg_dumpall --globals-only` as well; this output contains sensitive role information. Send encrypted copies to a separate machine/account using your backup provider, with credentials restricted to the required scope. Confirm off-server retrieval before launch. A backup on the same VPS or a VPS snapshot alone does not complete this procedure.

Suggested initial retention: 14 daily, 8 weekly and 6 monthly copies; adjust to the shop's recovery obligations and capacity. The script above **does not upload, restore-test or prune backups**. Configure the external backup tool's upload, retention and failure alerts explicitly. Monitor disk space and rotate `/var/backups/kaura/backup.log`; backups include sensitive customer and financial records.

Rehearse full recovery on an isolated host:

1. Restore the matching application commit and dependencies, private files, `.env` and key.
2. Provision the PostgreSQL role and a fresh database, verify the dump checksum, and restore with `pg_restore --exit-on-error --single-transaction --no-owner --role=kaura` as above. For a real recovery, stop application writes and workers first; preserve the failed database before selecting a fresh restore target.
3. Set the restored instance's connection settings, restore file permissions, clear/rebuild config caches and verify `migrate:status`. Do not automatically migrate a restored database until the matching version is running.
4. Verify logins, account roles, stock movements, outstanding debts, payments, audit history and printed totals against known records. Record elapsed recovery time and the recovered data timestamp.

## 10. Create the owner and accept the deployment

```bash
cd /var/www/kaura
php artisan kaura:create-owner
curl --fail --silent --show-error https://shop.example.com/up
php artisan queue:failed
```

The owner command prompts privately for the temporary password, refuses an existing owner and requires a password change on first login. Never pass passwords as arguments. Do not run `DevelopmentUserSeeder`, `DevelopmentDemoSeeder`, or copy their known logins into production.

Before recording real shop activity:

- Sign in over HTTPS, change the owner's password and create a real employee. Check verification mail and password reset delivery end to end.
- Confirm employee restrictions, forced password change, logout and inactive-account rejection. Check browser console/network requests for missing assets or mixed content.
- Enter the actual shop identity, manual M-Pesa receiving number, catalogue, counted opening stock and debts. Independently reconcile and sign off opening at `/owner/inventory`.
- In a separate staging database, pilot cash and manual M-Pesa checkout/verification, approved credit, instalments, stock counts, partial returns/refunds, retained credit and daily handover. Test two checkouts competing for the last unit and inspect stock/payment/audit results.
- Check actual phones, receipt printer, reports and CSV exports. Manual M-Pesa records do not initiate live STK Push.
- Confirm backup retrieval and recovery rehearsal, queue restart after reboot, certificate renewal and disk/error monitoring.

`/up` is a framework liveness endpoint; it does not prove database access, mail, reconciliation or backup health. Keep acceptance results with the deployment SHA. See [operator guide](operator-guide.md) and [implementation status](implementation-status.md).

## 11. Subsequent deployments and rollback

Run CI on the exact new commit in an isolated checkout (`composer ci:check` and `npm run build`), never against the production database. Schedule a maintenance window. This guide uses an in-place deployment with downtime, rather than an atomic release switch.

From `/var/www/kaura`, first record the old SHA and preserve its local SSR configuration change. Then:

```bash
php artisan down
systemctl stop kaura-queue
runuser -u postgres -- /usr/local/sbin/kaura-pg-backup
git rev-parse HEAD
```

Wait for in-flight web requests and worker jobs to finish before the backup; maintenance mode does not cancel requests already executing. Restore-check the dump as described in section 9. Securely copy the dump and checksum, `.env`, private files and matching old source/build off-server. **Do not continue unless backup verification succeeds.**

Fetch and check out the reviewed new SHA. Resolve the deliberate `config/inertia.php` change explicitly; do not blindly discard working-tree changes or run `git clean`. Then run each step, stopping on failure:

```bash
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
composer check-platform-reqs --no-dev
npm ci
npm run build
php artisan migrate --force
php artisan optimize
php-fpm8.3 -t
systemctl reload php8.3-fpm
systemctl start kaura-queue
php artisan up
curl --fail --silent --show-error https://shop.example.com/up
```

Recheck permissions for newly created files, SSR disabled state, mail and authenticated workflows. Never generate a new key or seed demo data during an update. On any failure, keep maintenance mode active, inspect logs and recover before reopening.

For rollback, stop writes/workers, preserve the failed database plus logs/audit evidence, and restore the **matching previous code, assets, private files, environment/key and database backup** using the rehearsed procedure. Rebuild caches, reload FPM and start the worker before reopening. A restore discards transactions after the snapshot: reconcile that interval with the owner before resuming. Many migrations intentionally refuse rollback after financial/stock history exists. Do not use `migrate:fresh`, `db:wipe` or schema rollback to correct business transactions.

## 12. PostgreSQL acceptance and existing SQLite data

PostgreSQL is required for this deployment. Follow the [PostgreSQL testing guide](postgres-testing.md) to run migrations and the application suite against a dedicated, disposable PostgreSQL test database on staging. Keep test credentials separate from production: tests can destroy their configured database. The concurrency harness supports PostgreSQL and SQLite using separate synchronization strategies. Exercise simultaneous last-unit checkouts, duplicate payment codes, concurrent instalments, approvals and refunds, and verify constraints, totals and audit records.

Switching `DB_CONNECTION` does not transfer an existing SQLite shop. If real shop data already exists in SQLite, stop writes, take a verified source backup and use a separately reviewed data conversion. Preserve IDs, relationships, money/quantity precision, authentication secrets and audit history; reset PostgreSQL sequences after importing explicit IDs. Reconcile stock, debts, payments and reports before opening the converted shop. Do not import demo data or treat Laravel migrations as a data-transfer tool.

## 13. Troubleshooting and routine operations

| Symptom | Checks |
| --- | --- |
| 502 Bad Gateway | `systemctl status php8.3-fpm`; match Nginx's socket to `/run/php/kaura.sock`; inspect `/var/log/nginx/kaura-error.log`. |
| 500 response | Inspect `storage/logs/laravel-*.log`, permissions, PostgreSQL connection, key and migration status. Keep debug disabled. |
| Login loop / 419 | Verify HTTPS, `APP_URL`, secure cookie/domain settings and writable database sessions; rebuild config cache after edits. |
| Missing assets / dev-server requests | Check `public/build/manifest.json`, remove stale `public/hot`, rebuild on Linux and inspect browser requests. |
| Mail not arriving | Verify SMTP scheme/port, sender authorization, provider logs, outbound access and spam folder; inspect queue failures if queued. |
| PostgreSQL connection / permission errors | Check `systemctl status postgresql`, `pdo_pgsql`, host/port, role password, `pg_hba.conf` and schema ownership; rebuild config cache after edits. |
| Worker stopped / stale behavior | `journalctl -u kaura-queue -n 100`; restart the service after deployment/config changes. |
| TLS issuance fails | Check DNS A/AAAA and both firewalls on port 80; run `nginx -t`. |
| Backup failures / disk growth | Inspect `/var/backups/kaura/backup.log`, cron execution, off-server upload alerts and `df -h`; check backup retention. |

Monitor HTTPS availability and expiry, disk/inodes, RAM, queue failures, application errors and the age of the latest verified off-server backup. Review logs without publishing secrets. Plan shared OS/PHP/PostgreSQL updates separately, accounting for all hosted projects. Use validated graceful reloads during deployment and verify the existing sites as well as Kaura afterward.

## References

- [Laravel deployment](https://laravel.com/docs/13.x/deployment): public document root, permissions, production caching and health endpoint.
- [Contabo firewall](https://docs.contabo.com/docs/network-services/firewall/): provider-level network filtering.
- [Composer installation](https://getcomposer.org/download/): current installer verification instructions.
- [Node.js downloads](https://nodejs.org/en/download): supported runtime distributions.
- Repository-specific behavior: `composer.json`, `package-lock.json`, `config/inertia.php`, `config/database.php`, `routes/console.php`, `app/Console/Commands/CreateOwnerCommand.php` and `app/Console/Commands/BackupCheckCommand.php`.
