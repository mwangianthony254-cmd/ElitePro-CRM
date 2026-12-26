<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;

class Consultant extends BaseModel
{
    use SoftDeletes;

    protected static ?string $codePrefix = 'CN';

    /** Only revealed to people holding consultants.view_sensitive. */
    protected $hidden = ['national_id', 'references', 'address', 'kra_pin', 'tax_certificate_expires_on', 'pay_method', 'pay_account'];

    protected $casts = ['national_id' => 'encrypted', 'pay_account' => 'encrypted', 'kra_pin' => 'encrypted', 'counties_served' => 'array', 'expected_fee' => 'float', 'tax_certificate_expires_on' => 'date:Y-m-d'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function taxCategory()
    {
        return $this->belongsTo(TaxCategory::class);
    }

    public function specialisations()
    {
        return $this->belongsToMany(Specialisation::class);
    }

    public function onboardingSteps()
    {
        return $this->morphMany(OnboardingStep::class, 'subject')->orderBy('position');
    }

    public function interviews()
    {
        return $this->hasMany(ConsultantInterview::class)->latest('scheduled_at');
    }

    public function assignments()
    {
        return $this->hasMany(ConsultantAssignment::class)->latest();
    }

    public function activeAssignments()
    {
        return $this->hasMany(ConsultantAssignment::class)->whereNull('ended_at')
            ->whereHas('project', fn ($p) => $p->whereIn('status', Project::OPEN));
    }

    public function documents()
    {
        return $this->hasMany(Document::class);
    }

    /** Keeps availability in step with workload unless it was set by hand. */
    public function refreshAvailability(): void
    {
        if ($this->status !== 'active' || in_array($this->availability, ['unavailable', 'suspended'], true)) {
            return;
        }
        $load = (int) $this->activeAssignments()->sum('allocation');
        $this->update(['availability' => $load >= 100 ? 'assigned' : ($load > 0 ? 'partially_available' : 'available')]);
    }
}
