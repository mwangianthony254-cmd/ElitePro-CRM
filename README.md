# Salons Assured Operations

The internal CRM and consulting operations platform for Salons Assured Kenya Limited.

- `backend/`: Laravel 13 REST API (PHP 8.3 or later), Sanctum sessions, PostgreSQL
- `frontend/`: React, TypeScript and Tailwind, built into `backend/public/app`
- `docs/`: [deployment, backup and recovery](docs/DEPLOYMENT.md), [API overview](docs/API.md), [user and administrator guide](docs/USER-GUIDE.md), [requirements from management](docs/REQUIREMENTS.md), [roadmap](docs/ROADMAP.md)

## What is built

[docs/ROADMAP.md](docs/ROADMAP.md) compares this with every section of the management requirements. Its phases replace the earlier ones.

| Area | State |
|---|---|
| Sign-in, two-factor authentication, roles and permissions, audit log | Built |
| Dashboard | Built, calculated from saved records |
| Leads with a pipeline overview, consultations, clients, client onboarding | Built |
| National business mapping: locations, tiers, training needs and coverage of all 47 counties | Built |
| Public business registration and consultant application forms | Built. They stay closed in production until the privacy notices are published |
| Assessments with scoring, action plans and PDF reports | Built |
| Engagements, projects, tasks, stages, deliverables | Built |
| New business setup: ready-made plan, stages that wait for each other, the owner's budget, decisions, payments by stage, private owner page | Built. Emails need an SMTP account |
| Consultant registration, onboarding, assignment and own workspace | Built |
| Documents with versions, expiry dates and restricted access | Built |
| Quotations: approval, private client link, PDF, new versions, engagement and part invoices from an accepted one | Built. Emails need an SMTP account. Have a lawyer check that a typed name is enough for you to rely on |
| Invoices and manually recorded payments | Basic version built, because the dashboard needs real revenue |
| Yearly sales targets for the company and account managers | Built |
| Project notifications for the reporting line, and progress emails to a client contact | Built. Client emails need an SMTP account |
| Weekly plan, client confirmation, location check-in, visit reports and the approval chain | Built. Emails need an SMTP account and warnings need the scheduler |
| Support packages, complaints, client ratings and monthly consultant figures | Built |
| Pay agreements, consultant earnings, approved payments, statements, withholding tax, expenses and profitability | Built. An accountant must confirm the tax rates first. The system never sends money |
| Staff payroll: salaries, PAYE, NSSF, SHIF, Housing Levy, approval, payslips, amounts owed to each authority, yearly tax summary | Built. An accountant must confirm the rates first. The system never sends money or files returns |
| Training: courses with topics, exams and assignments, classes, registers, skill marks before and after, certificates, private pages for learners and owners, required courses for consultants | Built. Have the company's trainers write and approve the course content. Emails need an SMTP account |
| Client retention: clients who need attention, follow-ups, renewals, referral links and rewards, points and benefits | Built. Points are off until management turns them on. The system does not work out withholding tax on rewards to people outside the company |
| Client portal, training, bulk messaging, M-Pesa, most report exports | Not built. See the roadmap |
| Management reports: 16 reports with filters, PDF and Excel, plus placements | Built. Figures are worked out when a report is opened. A report names what a filter cannot split |
| Digital marketing: strategy, content plans, approval, proof of publishing, campaigns, results and a private client page | Built. Nothing is posted automatically and results are typed in |
| Data protection: consent register, privacy notices, data requests and retention schedule | Built. The company must still approve the notices and periods (see below) |

### Before real personal data goes in

These need a decision or action by the company; the software cannot do them.

- Have a lawyer review the draft privacy notices, fill in the gaps, and publish them.
- Approve or change each retention period.
- Check whether the company must register with the Office of the Data Protection Commissioner.
- Have an accountant check the withholding tax rates, then confirm them under *Withholding tax*. Nobody can be paid until then.
- Have them check the payroll figures too, then confirm them under *Payroll*, *Rates*. The NSSF limits from February 2027 were not known when this was built.
- Agree what to do in a data breach. The system has no breach register.

## Run it on a new computer

You need PHP 8.3 or later (with `pdo_pgsql`, `gd`, `intl`, `mbstring`, `zip`, `fileinfo`), Composer, Node.js and PostgreSQL.

1. Create an empty PostgreSQL database and user.
2. In `backend/`, copy `.env.example` to `.env`, fill in the database settings, then run:
   ```
   composer install
   php artisan key:generate
   php artisan migrate
   php artisan db:seed --class=ReferenceSeeder
   ```
3. For fictional sample data, set `SAK_DEMO_PASSWORD` in `.env` and run `php artisan db:seed --class=DemoSeeder`. It needs an empty system and refuses to run in production. Sign in as `admin@example.com`, or as `director@`, `crm@`, `operations@`, `finance@` or `grace@example.com` to see the other roles.
4. Without sample data, create the first administrator with `php artisan sak:admin you@company.com "Your Name"`. While `MAIL_MAILER=log`, the password link is written to `backend/storage/logs/mail.log`.
5. For late, missed and overdue warnings, keep `php artisan schedule:work` running in `backend/`, or run `php artisan sak:watch` by hand. The scheduler also adds monthly retainers and allowances on the 1st; `php artisan sak:monthly-pay 2026-12` does it for one month. On the 5th it reminds finance of payroll deductions that are due (`php artisan sak:payroll-due`). Each morning it reminds staff of quotations that run out within three days (`php artisan sak:quotations-due`) and tells managers about late project stages and overdue answers from owners (`php artisan sak:stages-due`).
6. Start `php artisan serve` in `backend/`. In `frontend/`, run `npm install` and then `npm run dev`. Open http://127.0.0.1:5173.

## Settings

Every setting is listed with a comment in `backend/.env.example`. These matter most:

| Setting | Purpose |
|---|---|
| `APP_KEY` | Encrypts national IDs, KRA PINs, payment accounts and two-factor secrets. Losing it makes them unreadable, so back it up. |
| `FRONTEND_URL` | The address used in emailed links |
| `SANCTUM_STATEFUL_DOMAINS` | The hosts allowed to sign in with cookies |
| `SESSION_SECURE_COOKIE` | `true` wherever the site runs on HTTPS |
| `SAK_CHECK_IN_RADIUS` | Metres from a business within which a consultant can check in without giving a reason. Starts at 150. |
| `SAK_ENFORCE_TWO_FACTOR` | Privileged roles must set up an authenticator app. Keep it `true` in production. |

## Look and feel

Colours are set once, at the top of `frontend/src/styles.css`, from the company logo: navy `#0f2041` and rose `#c6818e`. Buttons and links use a deeper rose, `#9c465b`, so that text on them is easy to read. The pipeline stage colours are in `frontend/src/lib/pipeline.tsx`, and the PDF colours are in `backend/resources/views/pdf`.

## Tests

The tests use a separate PostgreSQL database called `sak_test` and wipe it on each run. Check the connection settings in `backend/phpunit.xml`, then run `php artisan test` in `backend/`. In `frontend/`, `npm run build` checks types and builds.

The 128 backend tests cover management reports, content plans and approval,  courses, exams, certificates and private training pages, referrals, rewards, points and follow-ups, setup plans, stages that wait for each other, the owner's private page and decisions, payments by stage, quotation prices, approval, client answers and part invoices, payroll figures worked out by hand, payslip privacy, commissions, withholding tax, payments, expenses and profit, the visit chain, private client links, check-in rules, packages, complaints and warnings, the public forms, business tiers and county coverage, the role matrix, consultant isolation, two-factor sign-in, encryption, upload checks, the path from lead to project, assessments, consultant onboarding, deliverable review, invoice totals, sales targets, the audit log, consent, data requests, erasure and retention. There are no automated browser tests, and the system has not been load tested. It has only been run on PostgreSQL, not MySQL.
