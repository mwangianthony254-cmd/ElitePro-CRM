<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

/** One planned piece of work with a client, from the weekly plan to finance reconciliation. */
class Visit extends BaseModel
{
    /** Published, but the work has not started. */
    public const BOOKED = ['awaiting_client', 'confirmed', 'reschedule_requested', 'declined'];

    /** The consultant attended and left, whatever has happened to the paperwork since. */
    public const DONE = ['report_due', 'submitted', 'returned', 'verified', 'approved', 'disputed', 'validated', 'reconciled'];

    public const CLIENT_APPROVED = ['approved', 'validated', 'reconciled'];

    public const LATE_AFTER = 15; // minutes

    protected static ?string $codePrefix = 'VS';

    protected $attributes = ['status' => 'draft', 'outside_site' => false];

    protected $appends = ['flags', 'minutes'];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'report_due_at' => 'datetime', 'published_at' => 'datetime', 'confirmed_at' => 'datetime',
        'answered_at' => 'datetime', 'checked_in_at' => 'datetime', 'checked_out_at' => 'datetime', 'reported_at' => 'datetime', 'verified_at' => 'datetime',
        'decided_at' => 'datetime', 'validated_at' => 'datetime', 'reconciled_at' => 'datetime', 'outside_site' => 'boolean', 'consultant_fee' => 'float', 'approved_fee' => 'float', 'work_value' => 'float'];

    protected $hidden = ['check_in_latitude', 'check_in_longitude', 'check_out_latitude', 'check_out_longitude', 'unconfirmed_alerted_at', 'late_alerted_at', 'report_alerted_at'];

    protected array $auditHidden = ['check_in_latitude', 'check_in_longitude', 'check_out_latitude', 'check_out_longitude'];

    public function client()
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function project()
    {
        return $this->belongsTo(Project::class)->withTrashed()->select('id', 'name', 'code');
    }

    public function consultant()
    {
        return $this->belongsTo(Consultant::class)->withTrashed()->select('id', 'user_id', 'name', 'title', 'phone', 'email');
    }

    public function serviceCategory()
    {
        return $this->belongsTo(ServiceCategory::class)->select('id', 'name');
    }

    public function agreement()
    {
        return $this->belongsTo(PayAgreement::class, 'pay_agreement_id');
    }

    public function earning()
    {
        return $this->hasOne(Earning::class);
    }

    public function packageItem()
    {
        return $this->belongsTo(PackageItem::class);
    }

    public function invites()
    {
        return $this->hasMany(VisitInvite::class)->orderBy('id');
    }

    public function complaints()
    {
        return $this->hasMany(Complaint::class)->latest('id');
    }

    public function documents()
    {
        return $this->morphMany(Document::class, 'owner')->orderBy('id');
    }

    public function answerContact()
    {
        return $this->belongsTo(ClientContact::class, 'answer_contact_id')->select('id', 'name');
    }

    public function decisionContact()
    {
        return $this->belongsTo(ClientContact::class, 'decision_contact_id')->select('id', 'name');
    }

    public function staff(string $column)
    {
        return $this->belongsTo(User::class, $column)->withTrashed()->select('id', 'name');
    }

    public function planner()
    {
        return $this->staff('created_by');
    }

    public function answerRecorder()
    {
        return $this->staff('answer_recorded_by');
    }

    public function attendanceRecorder()
    {
        return $this->staff('attendance_recorded_by');
    }

    public function verifier()
    {
        return $this->staff('verified_by');
    }

    public function decisionRecorder()
    {
        return $this->staff('decision_recorded_by');
    }

    public function validator()
    {
        return $this->staff('validated_by');
    }

    public function reconciler()
    {
        return $this->staff('reconciled_by');
    }

    /** Consultants see their own visits once the plan is published. */
    public function scopeVisibleTo(Builder $q, User $user): void
    {
        if (! $user->hasPermission('projects.view_all')) {
            $q->where('status', '!=', 'draft')->whereHas('consultant', fn ($c) => $c->where('user_id', $user->id));
        }
    }

    public function getMinutesAttribute(): ?int
    {
        return $this->checked_in_at && $this->checked_out_at ? (int) $this->checked_in_at->diffInMinutes($this->checked_out_at) : null;
    }

    /** Differences from the plan that a manager should look at. */
    public function getFlagsAttribute(): array
    {
        if (! $this->checked_in_at) {
            return [];
        }
        $planned = $this->starts_at->diffInMinutes($this->ends_at);

        return array_keys(array_filter([
            'late' => $this->checked_in_at->gt($this->starts_at->copy()->addMinutes(self::LATE_AFTER)),
            'short' => $this->minutes !== null && $this->minutes < 0.75 * $planned,
            'outside' => $this->outside_site,
            'no_location' => $this->mode === 'on_site' && ! $this->attendance_recorded_by && ! $this->outside_site && $this->check_in_distance === null,
            'unconfirmed' => ! $this->confirmed_at || $this->confirmed_at->gt($this->checked_in_at),
            'manual' => (bool) $this->attendance_recorded_by,
        ]));
    }
}
