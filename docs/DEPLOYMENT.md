# Deployment, backup and recovery

The system has not been deployed to a server yet. Set up staging first, with its own database, `APP_KEY` and storage, and follow the same steps there before production.

## Server

- Linux with PHP 8.3 or later (PHP-FPM) and the extensions listed in the README
- PostgreSQL, reachable only from the application server
- Nginx or Apache with HTTPS, with the web root set to `backend/public` and nothing above it
- An SMTP account for password links, visit messages and client updates
- One cron entry, described below

Add this cron entry for the web server user. Without it, nobody is warned about late or missed visits, overdue reports, packages falling behind or unresolved complaints, missed visits are not marked, and monthly retainers and allowances are not added:

```
* * * * * cd /path/to/backend && php artisan schedule:run >> /dev/null 2>&1
```

Phones share their location only with a site that uses HTTPS, so check-in needs it too.

There are no queued jobs, so no queue worker is needed. Emails are sent straight after the page responds. A client update that fails can be sent again from the project's *Updates* tab. If a visit, quotation or project owner email fails, its page says so and staff can copy the link instead.

Set the PHP and web server upload limits to at least 25 MB. The application accepts files up to 20 MB.

## Production settings

```
APP_ENV=production
APP_DEBUG=false
APP_URL=https://your-address
FRONTEND_URL=https://your-address
SANCTUM_STATEFUL_DOMAINS=your-address
SESSION_SECURE_COOKIE=true
SAK_ENFORCE_TWO_FACTOR=true
MAIL_MAILER=smtp
```

Also fill in the database and mail settings. Leave `SAK_DEMO_PASSWORD` empty. `SAK_COMPANY_ADDRESS`, `SAK_COMPANY_PHONE`, `SAK_COMPANY_EMAIL` and `SAK_COMPANY_PIN` are printed at the top of quotations; leave any of them empty to leave it out.

## First release

```
cd frontend && npm ci && npm run build
cd ../backend && composer install --no-dev --optimize-autoloader
php artisan key:generate
php artisan migrate --force
php artisan db:seed --class=ReferenceSeeder --force
php artisan optimize
php artisan sak:admin you@company.com "Your Name"
```

The web server user must be able to write to `backend/storage` and `backend/bootstrap/cache`.

To put the forms on the company website, link to `https://your-address/join?from=website`. They limit submissions by visitor address, so if the site is behind a proxy or load balancer, configure Laravel's trusted proxies or all visitors will share one limit.

Run `key:generate` only once. A new key makes existing national IDs, KRA PINs and two-factor secrets unreadable.

## Later releases

Take a backup first. Then run `php artisan down`, update the code, and repeat the build, `composer install`, `migrate --force` and `optimize` steps. Finish with `php artisan up`. The address `/up` reports whether the application starts.

When upgrading from a version without data protection tools, business tiers, visits, payroll or training, also run `php artisan db:seed --class=ReferenceSeeder --force` once. It adds the draft notices, suggested retention periods, business tiers, training specialisations and unconfirmed payroll rates, and changes nothing you have edited. Privacy notices already in the system are not changed either: add the paragraphs about visits, check-in location and ratings from `backend/database/seeders/notices` before you use visits with real people.

The scheduler also runs `sak:reports` every day at 06:30 (announces last week's and last month's report once) and `sak:content-due` at 08:15 (reminds people about content that is due).

## Backup

Backups are not automated yet. Three things must be kept, and the key must be stored apart from the other two:

1. The database: `pg_dump -Fc -d sak -f sak.dump`
2. Uploaded files: the folder `backend/storage/app/private`
3. `APP_KEY` from `backend/.env`, in a password manager

Schedule the first two every day and keep encrypted copies away from the server. How long to keep them is a decision for the company's data-retention policy.

**Backups and erased data.** Backups made before an erasure still hold the erased details. Let old backups expire on a fixed schedule. After restoring one, look up the requests completed since it was made, then erase those records again. Keep a list of completed deletion requests outside the system so this is possible.

## Recovery

1. Install the same version of the code and restore `.env` with the original `APP_KEY`.
2. Create an empty database, then run `pg_restore --no-owner --exit-on-error -d sak sak.dump`.
3. Copy the uploaded files back to `backend/storage/app/private`.
4. Run `php artisan migrate --force` and `php artisan optimize`.
5. Sign in, open a consultant with a national ID, and download a document. This confirms that the key, database and files match.

Practise this on staging every few months. The database commands were tested on the development data; a full recovery on a server was not.
