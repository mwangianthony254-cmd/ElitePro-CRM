<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Consultant;
use App\Models\OnboardingStep;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/** Creates and advances the client and consultant onboarding checklists. */
class Onboarding
{
    public const CLIENT = [
        'registration' => 'Client registration',
        'profile' => 'Client profile completion',
        'services' => 'Service selection',
        'consultation' => 'Initial consultation',
        'assessment' => 'Business assessment',
        'agreement' => 'Engagement agreement',
        'proposal' => 'Proposal approval',
        'contract' => 'Contract signing',
        'deposit' => 'Deposit or payment confirmation',
        'project' => 'Project creation',
        'consultant' => 'Consultant assignment',
    ];

    public const CONSULTANT = [
        'registration' => 'Consultant registration',
        'application' => 'Application submission',
        'documents' => 'Document verification',
        'qualifications' => 'Qualifications assessment',
        'interview' => 'Interview scheduling',
        'evaluation' => 'Interview evaluation',
        'decision' => 'Approval or rejection',
        'contract' => 'Contract issuance',
        'agreement' => 'Agreement signing',
        'orientation' => 'Salons Assured standards training',
        'activation' => 'System account activation',
        'available' => 'Available for assignments',
    ];

    /** Steps only the matching action in the system can complete. */
    public const AUTOMATIC = [
        Client::class => ['registration', 'assessment', 'proposal', 'project', 'consultant'],
        Consultant::class => ['registration', 'application', 'interview', 'evaluation', 'decision', 'activation', 'available'],
    ];

    public function start(Client|Consultant $subject): void
    {
        $steps = $subject instanceof Client ? self::CLIENT : self::CONSULTANT;
        foreach (array_keys($steps) as $i => $key) {
            OnboardingStep::withoutEvents(fn () => $subject->onboardingSteps()
                ->firstOrCreate(['key' => $key], ['label' => $steps[$key], 'position' => $i + 1]));
        }
        $this->complete($subject, 'registration');
    }

    /** Safe to call repeatedly; a step that is already done stays as it was. */
    public function complete(Model $subject, string $key, ?string $note = null): void
    {
        $step = $subject->onboardingSteps()->where('key', $key)->whereNull('completed_at')->first();
        if (! $step) {
            return;
        }
        $step->update(['completed_at' => now(), 'completed_by' => auth()->id(), 'note' => $note]);

        if ($subject instanceof Client && $subject->status === 'onboarding'
            && ! $subject->onboardingSteps()->whereNull('completed_at')->exists()) {
            $subject->update(['status' => 'active']);
        }
    }

    public function completeManually(Client|Consultant $subject, string $key, ?string $note): void
    {
        $step = $subject->onboardingSteps()->where('key', $key)->firstOrFail();

        if (in_array($key, self::AUTOMATIC[$subject::class], true)) {
            $this->fail('This step completes by itself when the related work is done in the system.');
        }

        if ($subject instanceof Consultant) {
            $this->requireReached($subject, $key);
            if ($key === 'orientation' && ($missing = app(Learning::class)->missing($subject))->isNotEmpty()) {
                $this->fail('Required courses still to pass: '.$missing->pluck('title')->join(', ').'. This step completes by itself when they are.');
            }
            if ($key === 'documents' && ! $subject->documents()->exists()) {
                $this->fail('Upload at least one document before verifying documents.');
            }
            if ($key === 'contract' && ! $subject->documents()->where('category', 'consultant_agreement')->exists()) {
                $this->fail('Upload the consultant agreement before marking the contract as issued.');
            }
        }

        $this->complete($subject, $step->key, $note);
    }

    /** Consultant onboarding runs strictly in order. */
    public function requireReached(Consultant $consultant, string $key): void
    {
        if ($consultant->status === 'rejected') {
            $this->fail('This application was rejected.');
        }
        $position = $consultant->onboardingSteps()->where('key', $key)->value('position');
        $blocking = $consultant->onboardingSteps()->where('position', '<', $position)->whereNull('completed_at')->first();
        if ($blocking) {
            $this->fail("Complete \"{$blocking->label}\" first.");
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['step' => $message]);
    }
}
