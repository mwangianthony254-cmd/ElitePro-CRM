# API overview

All addresses start with `/api` and return JSON, apart from file downloads. The complete list, with the permission each address needs, is in `backend/routes/api.php`; `php artisan route:list --path=api` prints it. Validation rules are in the controller for each area.

## Signing in

The API uses Sanctum cookie sessions.

1. `GET /sanctum/csrf-cookie` (no `/api` prefix)
2. `POST /api/login` with `email` and `password`, sending the `X-XSRF-TOKEN` header
3. If the account uses two-factor authentication, `POST /api/login/challenge` with the code
4. `GET /api/me` returns the user and their permissions

`frontend/src/lib/api.ts` shows a working client.

## Responses

| Status | Meaning |
|---|---|
| 401 | Not signed in |
| 403 | The role lacks the permission, or the account must finish set-up first |
| 404 | The record does not exist, or the user may not see it |
| 419 | The CSRF token is missing or old |
| 422 | Validation failed; `errors` lists the messages by field |
| 429 | Too many requests |

## Areas

| Path | Purpose |
|---|---|
| `dashboard`, `my-work`, `lookups` | Company figures, own work, and choices for forms |
| `leads`, `consultations` | Leads, stages, interactions, consultations, conversion to a client. `leads/overview` gives the pipeline page its figures |
| `clients` | Clients, contacts, interactions, onboarding steps |
| `businesses/coverage` | Businesses, clients and consultants by county, and businesses by tier |
| `public` | Form choices, business registration and consultant applications. No sign-in; 5 submissions a minute and 30 an hour from one address |
| `visits` | Weekly plan, publishing, check-in and check-out, reports and each approval step. `visits/performance` gives one consultant's month |
| `public/visits/{token}` | What a client contact sees and answers through a private link. No sign-in; one visit only; stops 60 days after the visit |
| `packages` | Support packages and progress against them |
| `complaints`, `quality/consultants` | Complaints, and 90-day figures for each consultant |
| `assessments` | Answers, completion, PDF report |
| `engagements` | Drafts, submission, decision, conversion to a project |
| `quotations` | Drafts, approval, sending, client answers, new versions, PDF, and creating the engagement and invoices |
| `public/quotations/{token}` | What a client sees and answers from their private link. No sign-in |
| `projects` | Team, tasks, milestones (called stages on screen), deliverables, comments, status |
| `projects/{id}/setup` | Stages with what they wait for, the ready-made plan, the owner's budget and costs, decisions, private links, planned payments and their invoices |
| `public/projects/{token}` | What an owner sees and decides from their private link. No sign-in |
| `alerts`, `alerts/read` | The signed-in person's own notifications |
| `projects/{id}/notifications`, `projects/{id}/updates` | Who is notified about a project, and updates emailed to the client |
| `consultants` | Registration, interviews, onboarding steps, decision, activation, availability |
| `documents` | Upload, versions, download |
| `invoices` | Invoices, payments, voiding |
| `my-pay`, `pay/statement` | The signed-in person's own earnings and payments, and a yearly statement as a PDF |
| `pay` | Pay agreements, earnings, tax and payment details |
| `payouts` | Payments to consultants: tax preview, preparing, approving, recording and cancelling. `payouts/quote` saves nothing |
| `tax` | Withholding tax owed, rates, payments to KRA, certificates and a spreadsheet |
| `courses`, `trainings`, `certificates` | Courses, classes, registers, skill marks, reports, certificates and owners' links |
| `training-consultants`, `self-study`, `my-learning` | Required courses, consultants' own study and their answers |
| `public/training/{token}` | A learner's or owner's private page. No sign-in |
| `referrals`, `referrers`, `loyalty` | Who sent a new client, rewards, points, benefits and rules |
| `retention`, `clients/{id}/retention` | Clients who need attention, follow-ups, and one client's history |
| `payroll` | Employees, additions and deductions, rates, monthly payroll, approval, payments to each authority, and a spreadsheet |
| `my-payslips`, `payslips` | A person's own payslips; payroll staff can open anyone's |
| `expenses`, `profit` | Company expenses, and income, costs and profit for any dates |
| `targets` | Yearly sales targets and progress against payments received |
| `consents/{type}/{id}` | What one lead, client contact or consultant has agreed to |
| `reports` | Report list, figures, PDF and Excel |
| `placements` | People hired by clients through the company |
| `marketing`, `public/marketing/{token}` | Marketing accounts, content, campaigns and results, and the client's private page |
| `privacy` | Data requests, exports, erasure, consent register, notices, retention |
| `admin` | Users, roles, lists, business tiers, assessment questions, audit log |

## Access rules

Permissions look like `projects.manage` and are defined in `backend/app/Support/Access.php`. Route middleware checks the permission. The `visibleTo` scopes on the models then limit which records a user can reach. Consultants reach only their assigned projects and those projects' clients and files, and their own published visits. `Visits::actions()` in `backend/app/Services/Visits.php` decides who may do what at each stage of a visit; both the buttons and the server use it. All pay and tax rules are in `backend/app/Services/Pay.php`, payroll rules in `Payroll.php`, and profit in `Profit.php`; screens only show what these return. Nobody can approve something they prepared themselves. Any new table or column that holds personal details must be added to `export()` and `erase()` in `backend/app/Services/PersonalData.php`. Any new endpoint that returns client, project or document data must use both checks.
