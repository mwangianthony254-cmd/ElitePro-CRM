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

## Everything on Vercel

Vercel builds one image from `Dockerfile.vercel`. It holds the screens and the backend. Vercel's container feature was in beta when this was written (December 2026). Vercel keeps nothing on its own disks, so two things live elsewhere:

- **Database:** PostgreSQL
- **Documents and photos:** a private bucket that understands the S3 protocol

Supabase offers both in one account, and the steps below use it. Any PostgreSQL and any S3 bucket work. Client data will then be stored outside Kenya, so mention that in the privacy notices and check the transfer rules of the Data Protection Act.

You need Vercel's Pro plan. Its terms allow the free plan for personal, non-commercial use only, and the free plan refuses a timer that runs every five minutes.

**1. Supabase**

1. Create a project in Frankfurt (`eu-central-1`), next to the Vercel region `fra1` in `vercel.json`. If you choose another place, change both.
2. Under *Connect*, copy the **Session pooler** address (port 5432). The *Transaction pooler* does not work with this system.
3. Under *Storage*, create a bucket named `sak-files`. Leave **Public** off and set the file size limit to 20 MB.
4. In the storage settings, turn on the **S3 connection** and create an access key.
5. Under *API* settings, turn off the **Data API**. This system does not use it, and it could otherwise expose tables.

**2. Settings**

Make a file `backend/.env.vercel` on your own computer. Git ignores it. Never put it in the repository or in a message.

```
APP_NAME="Salons Assured"
APP_ENV=production
APP_DEBUG=false
APP_KEY=
APP_TIMEZONE=Africa/Nairobi
APP_URL=https://your-address
FRONTEND_URL=https://your-address
SANCTUM_STATEFUL_DOMAINS=your-address
DB_CONNECTION=pgsql
DB_URL=the session pooler address
DB_SSLMODE=require
SESSION_DRIVER=database
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
SAK_FILES_DISK=s3
AWS_ACCESS_KEY_ID=
AWS_SECRET_ACCESS_KEY=
AWS_DEFAULT_REGION=eu-central-1
AWS_BUCKET=sak-files
AWS_ENDPOINT=https://your-project.storage.supabase.co/storage/v1/s3
AWS_USE_PATH_STYLE_ENDPOINT=true
SAK_ENFORCE_TWO_FACTOR=true
CRON_SECRET=at least 32 random letters and digits
MAIL_MAILER=smtp
MAIL_HOST=
MAIL_PORT=587
MAIL_USERNAME=
MAIL_PASSWORD=
MAIL_FROM_ADDRESS=
MAIL_FROM_NAME="Salons Assured"
```

`php artisan key:generate --show` prints a value for `APP_KEY`. Keep a copy in a password manager: without it, saved national IDs and KRA PINs cannot be read. Special characters in the database password must be percent-encoded inside `DB_URL`.

**3. Prepare the database** from your own computer, in `backend/`:

```
php artisan migrate --force --env=vercel
php artisan db:seed --class=ReferenceSeeder --force --env=vercel
php artisan sak:check --env=vercel
php artisan sak:admin you@company.com "Your Name" --env=vercel
```

`sak:check` tests the database, the bucket, a large upload from the browser and the address settings. Fix every PROBLEM before going on.

**4. Vercel**

1. Import the GitHub repository. Leave *Root Directory* empty and choose the **Container** framework preset.
2. Add every line of `.env.vercel` as an environment variable, for **Production only**. Otherwise preview copies of the site would use the live data.
3. Deploy.

**5. Check it:** sign in, upload and download a file of about 15 MB, print a report, open a private link in a private window, look under *Audit* for your own internet address, and look at the *Cron Jobs* page in Vercel after ten minutes. Each of these depends on something Vercel's documentation does not fully describe for containers.

For later releases, run the `migrate` command first, then push to GitHub. Vercel deploys by itself. Back up the database and the bucket on a schedule of your own; Vercel does neither.

GitHub checks each push by starting the image with a test database and bucket (`docker/smoke.sh`). The same image also runs on any other host that takes containers.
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
