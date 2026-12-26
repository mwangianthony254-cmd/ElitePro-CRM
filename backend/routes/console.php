<?php

use App\Models\Role;
use App\Models\User;
use App\Services\ClientCare;
use App\Services\DirectUploads;
use App\Services\Learning;
use App\Services\Marketing;
use App\Services\Pay;
use App\Services\Payroll;
use App\Services\Quotations;
use App\Services\Reports;
use App\Services\Setup;
use App\Services\VisitWatch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('sak:admin {email} {name}', function (string $email, string $name) {
    if (User::withTrashed()->where('email', $email)->exists()) {
        return $this->error('That email address already has an account.');
    }
    User::create(['email' => $email, 'name' => $name, 'password' => Str::random(40),
        'role_id' => Role::where('key', 'super_admin')->firstOrFail()->id]);
    Password::sendResetLink(['email' => $email]);
    $this->info("Super administrator created. A link to set a password was sent to $email.");
})->purpose('Create a super administrator and email them a link to set a password');

Artisan::command('sak:watch', function (VisitWatch $watch) {
    $this->info(collect($watch->run())->map(fn ($n, $what) => "$what: $n")->join(', '));
})->purpose('Warn about unconfirmed, late and missed visits, overdue reports, packages behind and old complaints');

// Retainers and allowances of the month that has just ended. Safe to run again.
Artisan::command('sak:monthly-pay {month?}', function (Pay $pay, ?string $month = null) {
    $this->info($pay->monthly($month ? Carbon::parse($month.'-01') : now()->subMonthNoOverflow()).' added');
})->purpose('Add monthly retainers and allowances to earnings');
Schedule::command('sak:monthly-pay')->monthlyOn(1, '06:00');

Artisan::command('sak:payroll-due', fn (Payroll $payroll) => $this->info($payroll->remind().' reminders'))->purpose('Remind finance of payroll deductions that are due');
Schedule::command('sak:payroll-due')->monthlyOn(5, '08:00');

Artisan::command('sak:quotations-due', fn (Quotations $quotations) => $this->info($quotations->remind().' reminders'))->purpose('Remind staff of quotations that run out with no answer');
Schedule::command('sak:quotations-due')->dailyAt('08:00');

Artisan::command('sak:stages-due', fn (Setup $setup) => $this->info($setup->remind().' reminders'))->purpose('Tell managers about late project stages and overdue answers from owners');
Schedule::command('sak:stages-due')->dailyAt('07:30');

Artisan::command('sak:training-due', fn (Learning $learning) => $this->info($learning->remind().' reminders'))->purpose('Remind staff of missing registers, follow-ups and certificates that run out');
Schedule::command('sak:training-due')->dailyAt('07:45');
Artisan::command('sak:retention-due', fn (ClientCare $care) => $this->info($care->remind().' reminders'))->purpose('Plan renewals of packages that end and remind staff of follow-ups');
Schedule::command('sak:retention-due')->dailyAt('08:00');

Artisan::command('sak:content-due', fn (Marketing $marketing) => $this->info($marketing->remind().' reminders'))->purpose('Tell marketing staff what was promised yesterday and not published');
Schedule::command('sak:content-due')->dailyAt('08:15');

// Runs every day, so a report is still announced if the server was off on Monday or on the first of the month.
Artisan::command('sak:reports', fn (Reports $reports) => $this->info($reports->announce().' reports'))->purpose('Announce the reports on last week and last month to management');
Schedule::command('sak:reports')->dailyAt('06:30');

Artisan::command('sak:uploads-clean', fn (DirectUploads $uploads) => $this->info($uploads->clean().' removed'))->purpose('Remove files that were sent to storage and never used');
Schedule::command('sak:uploads-clean')->dailyAt('03:00');

// The server must run "php artisan schedule:run" every minute. See docs/DEPLOYMENT.md.
Schedule::command('sak:watch')->everyFiveMinutes()->withoutOverlapping();
