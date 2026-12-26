<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\HostController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\AssessmentController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BusinessController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ComplaintController;
use App\Http\Controllers\ConsultantController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\EngagementController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\PackageController;
use App\Http\Controllers\PayController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\LearnerController;
use App\Http\Controllers\PrivacyController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectLinkController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\QuotationController;
use App\Http\Controllers\QuotationLinkController;
use App\Http\Controllers\MarketingController;
use App\Http\Controllers\MarketingLinkController;
use App\Http\Controllers\PlacementController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SalesTargetController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\CourseController;
use App\Http\Controllers\ReferralController;
use App\Http\Controllers\ClientCareController;
use App\Http\Controllers\TaxController;
use App\Http\Controllers\TrainingController;
use App\Http\Controllers\VisitController;
use App\Http\Controllers\VisitLinkController;
use Illuminate\Support\Facades\Route;

Route::get('cron', [HostController::class, 'cron']);
Route::post('uploads', [HostController::class, 'upload'])->middleware('throttle:uploads');
Route::middleware('throttle:login')->group(function () {
    Route::post('login', [AuthController::class, 'login']);
    Route::post('forgot-password', [AuthController::class, 'forgot']);
    Route::post('reset-password', [AuthController::class, 'reset']);
});
Route::controller(PublicController::class)->prefix('public')->group(function () {
    Route::get('options', 'options')->middleware('throttle:api');
    Route::post('business', 'business')->middleware('throttle:public');
    Route::post('consultant', 'consultant')->middleware('throttle:public');
});
Route::controller(VisitLinkController::class)->prefix('public/visits/{token}')->where(['token' => '[A-Za-z0-9]{43}'])->middleware('throttle:visit-link')->group(function () {
    Route::get('', 'show');
    Route::post('answer', 'answer');
    Route::post('decide', 'decide');
    Route::post('concern', 'concern');
});
Route::controller(ProjectLinkController::class)->prefix('public/projects/{token}')->where(['token' => '[A-Za-z0-9]{43}'])->whereNumber('id')->middleware('throttle:visit-link')->group(function () {
    Route::get('', 'show');
    Route::post('decisions/{id}', 'answer');
    Route::get('decisions/{id}/file', 'file');
});
Route::controller(LearnerController::class)->prefix('public/training/{token}')->where(['token' => '[A-Za-z0-9]{43}'])->whereNumber('id')->middleware('throttle:visit-link')->group(function () {
    Route::get('', 'show');
    Route::post('exam', 'answerExam');
    Route::post('assignment', 'sendAssignment');
    Route::get('files/{id}', 'file');
    Route::get('certificate', 'certificate');
    Route::post('people/{id}/check', 'check');
});
Route::controller(MarketingLinkController::class)->prefix('public/marketing/{token}')->where(['token' => '[A-Za-z0-9]{43}'])->whereNumber(['id', 'file'])->middleware('throttle:visit-link')->group(function () {
    Route::get('', 'show');
    Route::post('content/{id}/decide', 'decide');
    Route::get('content/{id}/files/{file}', 'file');
});
Route::controller(QuotationLinkController::class)->prefix('public/quotations/{token}')->where(['token' => '[A-Za-z0-9]{43}'])->middleware('throttle:visit-link')->group(function () {
    Route::get('', 'show');
    Route::get('pdf', 'pdf');
    Route::post('answer', 'answer');
});
Route::post('login/challenge', [AuthController::class, 'challenge'])->middleware('throttle:two-factor');

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::get('me', [AuthController::class, 'me']);
    Route::post('logout', [AuthController::class, 'logout']);
    Route::post('two-factor/setup', [AuthController::class, 'twoFactorSetup']);
    Route::post('two-factor/confirm', [AuthController::class, 'twoFactorConfirm'])->middleware('throttle:two-factor');
});

Route::middleware(['auth:sanctum', 'ready', 'throttle:api'])->whereNumber(['id', 'version', 'task', 'milestone', 'deliverable', 'assignment', 'contact', 'interview', 'rule', 'link', 'update'])->group(function () {
    Route::get('lookups', [AdminController::class, 'lookups']);
    Route::get('dashboard', DashboardController::class)->middleware('can:dashboard.view');
    Route::get('my-work', [ProjectController::class, 'myWork'])->middleware('can:projects.view');

    Route::controller(LeadController::class)->group(function () {
        Route::middleware('can:leads.view')->group(function () {
            Route::get('leads', 'index');
            Route::get('leads/overview', 'overview');
            Route::get('leads/{lead}', 'show');
            Route::get('consultations', 'calendar');
        });
        Route::middleware('can:leads.manage')->group(function () {
            Route::post('leads', 'store');
            Route::put('leads/{lead}', 'update');
            Route::delete('leads/{lead}', 'destroy');
            Route::patch('leads/{lead}/stage', 'stage');
            Route::post('leads/{lead}/interactions', 'interaction');
            Route::post('leads/{lead}/consultations', 'consultation');
            Route::patch('consultations/{consultation}', 'finishConsultation');
            Route::post('leads/{lead}/convert', 'convert')->middleware('can:clients.manage');
        });
    });

    Route::get('businesses/coverage', [BusinessController::class, 'coverage'])->middleware(['can:clients.view', 'can:projects.view_all']);
    Route::controller(BusinessController::class)->prefix('admin/tiers')->middleware('can:settings.manage')->group(function () {
        Route::get('', 'tiers');
        Route::post('', 'saveTier');
        Route::put('{id}', 'saveTier');
    });

    Route::controller(ClientController::class)->group(function () {
        Route::get('clients', 'index')->middleware('can:clients.view');
        Route::get('clients/{id}', 'show')->middleware('can:clients.view');
        Route::middleware('can:clients.manage')->group(function () {
            Route::post('clients', 'store');
            Route::put('clients/{client}', 'update');
            Route::delete('clients/{client}', 'destroy');
            Route::post('clients/{client}/interactions', 'interaction');
            Route::post('clients/{client}/steps/{key}', 'step');
            Route::post('clients/{client}/contacts', 'addContact');
            Route::delete('clients/{client}/contacts/{contact}', 'removeContact');
        });
    });

    Route::controller(AssessmentController::class)->group(function () {
        Route::middleware('can:assessments.view')->group(function () {
            Route::get('assessments', 'index');
            Route::get('assessments/{assessment}', 'show');
            Route::get('assessments/{assessment}/pdf', 'pdf');
        });
        Route::middleware('can:assessments.manage')->group(function () {
            Route::post('assessments', 'store');
            Route::put('assessments/{assessment}', 'update');
            Route::post('assessments/{assessment}/complete', 'complete');
        });
    });

    Route::controller(EngagementController::class)->group(function () {
        Route::get('engagements', 'index')->middleware('can:engagements.view');
        Route::middleware('can:engagements.manage')->group(function () {
            Route::post('engagements', 'store');
            Route::put('engagements/{engagement}', 'update');
            Route::post('engagements/{engagement}/submit', 'submit');
        });
        Route::post('engagements/{engagement}/decide', 'decide')->middleware('can:engagements.approve');
        Route::post('engagements/{engagement}/convert', 'convert')->middleware('can:projects.manage');
    });

    // The controller asks Quotations::actions() before every step.
    Route::controller(QuotationController::class)->prefix('quotations')->middleware('can:quotations.view')->group(function () {
        Route::get('', 'index');
        Route::get('summary', 'summary');
        Route::get('options', 'options')->middleware('can:quotations.manage');
        Route::get('{id}', 'show');
        Route::get('{id}/pdf', 'pdf');
        Route::middleware('can:quotations.manage')->group(function () {
            Route::post('', 'store');
            Route::put('{id}', 'update');
            Route::post('{id}/submit', 'submit');
            Route::post('{id}/send', 'send');
            Route::post('{id}/answer', 'answer');
            Route::post('{id}/revise', 'revise');
            Route::post('{id}/withdraw', 'withdraw');
        });
        Route::post('{id}/decide', 'decide')->middleware('can:quotations.approve');
        Route::post('{id}/engagement', 'engagement')->middleware('can:engagements.manage');
        Route::post('{id}/invoice', 'invoice')->middleware('can:finance.manage');
    });

    Route::controller(ProjectController::class)->prefix('projects')->group(function () {
        Route::middleware('can:projects.view')->group(function () {
            Route::get('', 'index');
            Route::get('{id}', 'show');
        });
        Route::middleware('can:projects.contribute')->group(function () {
            Route::patch('{id}/tasks/{task}', 'taskProgress');
            Route::post('{id}/deliverables/{deliverable}/submit', 'submitDeliverable');
            Route::post('{id}/comments', 'comment');
        });
        Route::middleware('can:deliverables.approve')->group(function () {
            Route::post('{id}/deliverables/{deliverable}/decide', 'decideDeliverable');
            Route::post('{id}/milestones/{milestone}/toggle', 'completeMilestone');
        });
        Route::middleware('can:projects.manage')->group(function () {
            Route::put('{id}', 'update');
            Route::patch('{id}/status', 'status');
            Route::post('{id}/team', 'assign');
            Route::delete('{id}/team/{assignment}', 'unassign');
            Route::post('{id}/tasks', 'storeTask');
            Route::put('{id}/tasks/{task}', 'updateTask');
            Route::delete('{id}/tasks/{task}', 'destroyTask');
            Route::post('{id}/milestones', 'storeMilestone');
            Route::put('{id}/milestones/{milestone}', 'updateMilestone');
            Route::delete('{id}/milestones/{milestone}', 'destroyMilestone');
            Route::post('{id}/deliverables', 'storeDeliverable');
            Route::delete('{id}/deliverables/{deliverable}', 'destroyDeliverable');
        });
    });

    Route::controller(LearnerController::class)->prefix('my-learning')->middleware('can:training.deliver')->group(function () {
        Route::get('', 'mine');
        Route::get('{id}', 'showMine');
        Route::post('{id}/exam', 'examMine');
        Route::post('{id}/assignment', 'assignmentMine');
        Route::get('{id}/files/{link}', 'fileMine');
    });
    Route::controller(CourseController::class)->middleware('can:training.view')->group(function () {
        Route::get('courses', 'index');
        Route::get('courses/{id}', 'show');
        Route::get('courses/{id}/files/{link}', 'file');
        Route::middleware('can:training.manage')->group(function () {
            Route::post('courses', 'store');
            Route::put('courses/{id}', 'update');
            Route::post('courses/{id}/status', 'status');
            Route::post('courses/{id}/files', 'addFile');
            Route::delete('courses/{id}/files/{link}', 'removeFile');
            Route::get('training-consultants', 'consultants');
            Route::post('training-consultants', 'assign');
        });
    });
    Route::controller(TrainingController::class)->middleware('can:training.view')->group(function () {
        Route::get('certificates/{link}', 'certificate');
        Route::middleware('can:training.manage')->group(function () {
            Route::get('self-study', 'assignments');
            Route::post('self-study/{link}/review', 'reviewAlone');
            Route::post('self-study/{link}/retry', 'retryAlone');
            Route::post('trainings', 'store');
        });
        Route::get('trainings', 'index');
        Route::prefix('trainings/{id}')->group(function () {
            Route::get('', 'show');
            // The controller allows these for the trainer of the class and for training managers.
            Route::post('sessions/{link}/register', 'register');
            Route::post('marks', 'mark');
            Route::post('complete', 'complete');
            Route::put('people/{link}', 'updatePerson');
            Route::post('people/{link}/check', 'check');
            Route::post('people/{link}/review', 'review');
            Route::post('people/{link}/retry', 'retry');
            Route::middleware('can:training.manage')->group(function () {
                Route::put('', 'update');
                Route::post('cancel', 'cancel');
                Route::get('visits', 'visits');
                Route::post('sessions', 'saveSession');
                Route::put('sessions/{link}', 'saveSession');
                Route::delete('sessions/{link}', 'removeSession');
                Route::post('people', 'enrol');
                Route::delete('people/{link}', 'removePerson');
                Route::post('people/{link}/mail', 'mailPerson');
                Route::post('certificates', 'certify');
                Route::post('links', 'invite');
                Route::delete('links/{link}', 'closeLink');
            });
        });
    });
    Route::controller(ReferralController::class)->middleware('can:loyalty.view')->group(function () {
        Route::get('referrals', 'index');
        Route::get('referrals/summary', 'summary');
        Route::post('referrals/{id}/decide', 'decide')->middleware('can:loyalty.approve');
        Route::post('referrals/{id}/pay', 'pay')->middleware('can:finance.manage');
        Route::get('referrers', 'referrers');
        Route::get('referrers/options', 'options');
        Route::middleware('can:loyalty.manage')->group(function () {
            Route::post('referrers', 'store');
            Route::put('referrers/{id}', 'update');
            Route::post('leads/{id}/referrer', 'link');
        });
    });
    Route::controller(ClientCareController::class)->middleware('can:loyalty.view')->group(function () {
        Route::get('retention/attention', 'attention');
        Route::get('retention/followups', 'followups');
        Route::get('loyalty', 'loyalty');
        Route::get('clients/{id}/retention', 'client');
        Route::middleware('can:loyalty.manage')->group(function () {
            Route::post('retention/followups', 'plan');
            Route::post('retention/followups/{id}/finish', 'finish');
            Route::post('clients/{id}/redeem', 'redeem');
        });
        Route::middleware('can:loyalty.approve')->group(function () {
            Route::put('loyalty/settings', 'settings');
            Route::post('loyalty/benefits', 'benefit');
            Route::put('loyalty/benefits/{id}', 'benefit');
            Route::post('clients/{id}/points', 'adjust');
        });
    });
    Route::controller(SetupController::class)->prefix('projects/{id}/setup')->group(function () {
        Route::get('', 'show')->middleware('can:projects.view');
        Route::middleware('can:projects.contribute')->group(function () {
            Route::post('costs', 'addCost');
            Route::delete('costs/{link}', 'removeCost');
        });
        Route::middleware('can:projects.manage')->group(function () {
            Route::post('plan', 'plan');
            Route::put('budget', 'budget');
            Route::post('decisions', 'ask');
            Route::post('decisions/{link}/answer', 'answer');
            Route::post('decisions/{link}/withdraw', 'withdraw');
            Route::post('links', 'invite');
            Route::delete('links/{link}', 'closeLink');
            Route::post('payments', 'savePayment');
            Route::put('payments/{link}', 'savePayment');
            Route::delete('payments/{link}', 'removePayment');
        });
        Route::post('payments/{link}/invoice', 'invoice')->middleware(['can:finance.manage', 'can:projects.view_all']);
    });

    Route::controller(AlertController::class)->group(function () {
        Route::get('alerts', 'index');
        Route::post('alerts/read', 'read');
        Route::get('projects/{id}/notifications', 'settings')->middleware('can:projects.view_all');
        Route::middleware('can:projects.manage')->group(function () {
            Route::put('projects/{id}/notifications', 'save');
            Route::post('projects/{id}/updates', 'write');
            Route::post('projects/{id}/updates/{update}/resend', 'resend');
        });
    });

    Route::controller(VisitController::class)->prefix('visits')->group(function () {
        Route::middleware('can:visits.view')->group(function () {
            Route::get('', 'index');
            Route::get('week', 'week');
            Route::get('performance', 'performance');
            Route::get('{id}', 'show');
        });
        Route::middleware('can:visits.plan')->group(function () {
            Route::get('options', 'options');
            Route::post('', 'store');
            Route::post('publish', 'publish');
            Route::post('copy-week', 'copyWeek');
            Route::put('{id}', 'update');
            Route::delete('{id}', 'destroy');
            Route::post('{id}/cancel', 'cancel');
            Route::post('{id}/answer', 'answer');
            Route::post('{id}/decide', 'decide');
        });
        Route::middleware('can:visits.deliver')->group(function () {
            Route::post('{id}/check-in', 'checkIn');
            Route::post('{id}/check-out', 'checkOut');
            Route::post('{id}/report', 'report');
        });
        Route::middleware('can:visits.verify')->group(function () {
            Route::post('{id}/attendance', 'attendance');
            Route::post('{id}/verify', 'verify');
        });
        Route::post('{id}/validate', 'validateFee')->middleware('can:visits.validate');
        Route::post('{id}/reconcile', 'reconcile')->middleware('can:finance.manage');
    });

    Route::controller(PackageController::class)->prefix('packages')->group(function () {
        Route::get('', 'index')->middleware(['can:visits.view', 'can:projects.view_all']);
        Route::middleware('can:visits.plan')->group(function () {
            Route::post('', 'store');
            Route::put('{id}', 'update');
            Route::post('{id}/renew', 'renew');
        });
    });

    Route::controller(ComplaintController::class)->middleware('can:complaints.manage')->group(function () {
        Route::get('complaints', 'index');
        Route::get('complaints/{id}', 'show');
        Route::post('complaints', 'store');
        Route::put('complaints/{id}', 'update');
        Route::get('quality/consultants', 'consultants');
    });

    Route::controller(ConsultantController::class)->prefix('consultants')->group(function () {
        Route::middleware('can:consultants.view')->group(function () {
            Route::get('', 'index');
            Route::get('{consultant}', 'show');
        });
        Route::middleware('can:consultants.manage')->group(function () {
            Route::post('', 'store');
            Route::put('{consultant}', 'update');
            Route::post('{consultant}/steps/{key}', 'step');
            Route::post('{consultant}/interviews', 'interview');
            Route::put('{consultant}/interviews/{interview}', 'evaluate');
            Route::post('{consultant}/activate', 'activate');
            Route::patch('{consultant}/availability', 'availability');
        });
        Route::post('{consultant}/decide', 'decide')->middleware('can:consultants.approve');
    });

    Route::controller(DocumentController::class)->prefix('documents')->group(function () {
        Route::middleware('can:documents.view')->group(function () {
            Route::get('', 'index');
            Route::get('{id}', 'show');
            Route::get('{id}/download/{version?}', 'download');
        });
        Route::middleware('can:documents.manage')->group(function () {
            Route::post('', 'store');
            Route::put('{id}', 'update');
            Route::post('{id}/versions', 'version');
            Route::delete('{id}', 'destroy');
        });
    });

    Route::controller(FinanceController::class)->prefix('invoices')->group(function () {
        Route::middleware('can:finance.view')->group(function () {
            Route::get('', 'index');
            Route::get('{invoice}', 'show');
        });
        Route::middleware('can:finance.manage')->group(function () {
            Route::post('', 'store');
            Route::post('{invoice}/payments', 'payment');
            Route::post('{invoice}/void', 'void');
        });
    });

    // A person's own pay. The controller only ever looks up the signed-in person.
    Route::controller(PayController::class)->group(function () {
        Route::get('my-pay', 'own')->middleware('can:pay.own');
        Route::get('pay/statement', 'statement')->middleware('can_any:pay.own,finance.view');
        Route::get('payouts/{id}', 'payout')->middleware('can_any:pay.own,finance.view');
        Route::get('payouts/{id}/pdf', 'payoutPdf')->middleware('can_any:pay.own,finance.view');
    });
    Route::controller(PayController::class)->middleware('can:finance.view')->group(function () {
        Route::get('pay/consultants', 'consultants');
        Route::get('pay/options', 'options');
        Route::get('pay/agreements', 'agreements');
        Route::get('pay/earnings', 'earnings');
        Route::get('payouts', 'payouts');
        Route::middleware('can:finance.manage')->group(function () {
            Route::get('pay/consultants/{consultant}', 'profile');
            Route::put('pay/consultants/{consultant}', 'saveProfile');
            Route::post('pay/agreements', 'storeAgreement');
            Route::post('pay/agreements/{agreement}/end', 'endAgreement');
            Route::post('pay/earnings', 'storeEarning');
            Route::post('pay/earnings/monthly', 'monthly');
            Route::post('pay/earnings/payroll', 'payroll');
            Route::put('pay/earnings/{earning}/invoice', 'linkInvoice');
            Route::post('payouts/quote', 'quote');
            Route::post('payouts', 'storePayout');
            Route::post('payouts/{id}/cancel', 'cancelPayout');
            Route::post('payouts/{id}/record', 'recordPayout');
        });
        Route::post('pay/earnings/decide', 'decideEarnings')->middleware('can_any:finance.manage,pay.approve');
        Route::post('pay/agreements/{agreement}/decide', 'decideAgreement')->middleware('can:pay.approve');
        Route::post('payouts/{id}/approve', 'approvePayout')->middleware('can:pay.approve');
    });
    Route::controller(PayrollController::class)->group(function () {
        // Only payroll staff get anyone's payslip but their own.
        Route::get('my-payslips', 'own')->middleware('can:pay.own');
        Route::middleware('can_any:pay.own,payroll.view')->group(function () {
            Route::get('payslips/{id}', 'payslip');
            Route::get('payslips/{id}/pdf', 'payslipPdf');
            Route::get('payroll/year', 'year');
        });
        Route::prefix('payroll')->middleware('can:payroll.view')->group(function () {
            Route::get('runs', 'runs');
            Route::get('runs/{id}', 'run');
            Route::get('employees', 'employees');
            Route::get('rates', 'rates');
            Route::post('runs/{id}/approve', 'approve')->middleware('can:pay.approve');
            Route::middleware('can:payroll.manage')->group(function () {
                Route::get('accounts', 'accounts');
                Route::get('employees/{id}', 'employee');
                Route::post('employees', 'saveEmployee');
                Route::put('employees/{id}', 'saveEmployee');
                Route::post('employees/{id}/items', 'saveItem');
                Route::post('items/{item}/end', 'endItem')->whereNumber('item');
                Route::post('rates', 'saveRate');
                Route::put('rates/{id}', 'saveRate');
                Route::post('rates/{id}/confirm', 'confirmRate');
                Route::post('runs', 'prepare');
                Route::get('runs/{id}/export', 'export');
                Route::post('runs/{id}/cancel', 'cancel');
                Route::post('runs/{id}/record', 'record');
                Route::post('runs/{id}/remit', 'remit');
            });
        });
    });
    Route::controller(TaxController::class)->prefix('tax')->middleware('can:finance.view')->group(function () {
        Route::get('', 'index');
        Route::get('export', 'export');
        Route::middleware('can:finance.manage')->group(function () {
            Route::post('categories', 'saveCategory');
            Route::put('categories/{id}', 'saveCategory');
            Route::post('categories/{id}/confirm', 'confirm');
            Route::post('remittances', 'remit');
            Route::post('certificates/{id}', 'certificate');
        });
    });
    Route::controller(ExpenseController::class)->middleware('can:finance.view')->group(function () {
        Route::get('expenses', 'index');
        Route::get('profit', 'profit');
        Route::post('expenses', 'store')->middleware('can:finance.manage');
        Route::post('expenses/{id}/decide', 'decide')->middleware('can:pay.approve');
    });

    // The controller also asks for the right to each report's own records.
    Route::controller(ReportController::class)->prefix('reports')->middleware('can:reports.view')->group(function () {
        Route::get('', 'index');
        Route::get('runs/{id}', 'run');
        Route::get('{key}', 'show')->whereAlpha('key');
        Route::get('{key}/pdf', 'pdf')->whereAlpha('key');
        Route::get('{key}/excel', 'excel')->whereAlpha('key');
    });
    Route::controller(PlacementController::class)->prefix('placements')->middleware(['can:projects.manage', 'can:projects.view_all'])->group(function () {
        Route::get('', 'index');
        Route::post('', 'store');
        Route::put('{id}', 'update');
    });
    Route::controller(MarketingController::class)->prefix('marketing')->middleware('can:marketing.view')->whereNumber('file')->group(function () {
        Route::get('', 'index');
        Route::middleware('can:marketing.manage')->group(function () {
            Route::get('options', 'options');
            Route::post('', 'store');
            Route::put('{id}', 'update');
            Route::post('{id}/status', 'status');
            Route::post('{id}/content/{link}/decide', 'decide');
            Route::post('{id}/links', 'invite');
            Route::delete('{id}/links/{link}', 'closeLink');
        });
        Route::get('{id}', 'show');
        Route::get('{id}/content', 'content');
        Route::get('{id}/waiting', 'waiting');
        Route::get('{id}/content/{link}/files/{file}', 'file');
        Route::middleware('can:marketing.deliver')->group(function () {
            Route::post('{id}/content', 'saveItem');
            Route::post('{id}/content/submit', 'submit');
            Route::put('{id}/content/{link}', 'saveItem');
            Route::delete('{id}/content/{link}', 'removeItem');
            Route::post('{id}/content/{link}/publish', 'publish');
            Route::post('{id}/content/{link}/skip', 'skip');
            Route::post('{id}/content/{link}/files', 'addFile');
            Route::delete('{id}/content/{link}/files/{file}', 'removeFile');
            Route::post('{id}/fill', 'fill');
            Route::post('{id}/campaigns', 'saveCampaign');
            Route::put('{id}/campaigns/{link}', 'saveCampaign');
            Route::post('{id}/results', 'saveResult');
            Route::put('{id}/results/{link}', 'saveResult');
            Route::delete('{id}/results/{link}', 'removeResult');
        });
    });

    Route::controller(SalesTargetController::class)->prefix('targets')->middleware('can:finance.view')->group(function () {
        Route::get('', 'index');
        Route::middleware('can:targets.manage')->group(function () {
            Route::put('', 'save');
            Route::delete('{target}', 'destroy');
        });
    });

    Route::controller(PrivacyController::class)->group(function () {
        Route::get('consents/{type}/{id}', 'consents');
        Route::middleware('can:consents.manage')->group(function () {
            Route::post('consents/{type}/{id}', 'giveConsent');
            Route::post('consents/{consent}/withdraw', 'withdrawConsent')->whereNumber('consent');
        });
        Route::prefix('privacy')->group(function () {
            Route::middleware('can:privacy.view')->group(function () {
                Route::get('overview', 'overview');
                Route::get('consents', 'register');
                Route::get('missing-notice', 'missingNotice');
                Route::get('notices', 'notices');
                Route::get('requests', 'requests');
                Route::get('requests/{id}', 'request');
                Route::get('retention', 'rules');
                Route::get('retention/{rule}/due', 'dueRecords');
            });
            Route::middleware('can:privacy.manage')->group(function () {
                Route::post('notices', 'saveNotice');
                Route::put('notices/{id}', 'saveNotice');
                Route::post('notices/{id}/publish', 'publishNotice');
                Route::get('people', 'findPeople');
                Route::post('requests', 'storeRequest');
                Route::put('requests/{id}', 'updateRequest');
                Route::post('requests/{id}/people', 'linkPerson');
                Route::delete('requests/{id}/people/{link}', 'unlinkPerson');
                Route::post('requests/{id}/verify', 'verify');
                Route::get('requests/{id}/export', 'export');
                Route::post('requests/{id}/close', 'close');
                Route::put('retention/{rule}', 'saveRule');
            });
            Route::middleware('can:privacy.erase')->group(function () {
                Route::post('requests/{id}/erase', 'erase');
                Route::post('retention/{rule}/erase', 'eraseDue');
            });
        });
    });

    Route::controller(AdminController::class)->prefix('admin')->group(function () {
        Route::middleware('can:users.manage')->group(function () {
            Route::get('users', 'users');
            Route::post('users', 'storeUser');
            Route::put('users/{user}', 'updateUser');
            Route::post('users/{user}/password-link', 'sendPasswordLink');
            Route::delete('users/{user}/two-factor', 'resetTwoFactor');
            Route::get('roles', 'roles');
            Route::put('roles/{role}', 'updateRole');
        });
        Route::middleware('can:settings.manage')->group(function () {
            Route::get('lists/{list}', 'list');
            Route::post('lists/{list}', 'saveListItem');
            Route::put('lists/{list}/{id}', 'saveListItem');
            Route::get('questions', 'questions');
            Route::post('questions', 'saveQuestion');
            Route::put('questions/{id}', 'saveQuestion');
        });
        Route::get('audit', 'audit')->middleware('can:audit.view');
    });
});
