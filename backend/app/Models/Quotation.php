<?php

namespace App\Models;

/** A priced offer to an enquiry or a client. Once sent it never changes; a change makes a new version. */
class Quotation extends BaseModel
{
    /** Not answered for good yet. */
    public const OPEN = ['draft', 'pending_approval', 'approved', 'sent', 'changes_requested'];

    /** What the client can still answer. */
    public const WAITING = ['sent', 'changes_requested'];

    protected static ?string $codePrefix = 'QT';

    protected $attributes = ['status' => 'draft', 'version' => 1, 'discount' => 0];

    protected $hidden = ['token', 'token_hash'];

    protected $appends = ['state'];

    // The link must never reach the audit log, and neither should what a client wrote.
    protected array $auditHidden = ['token', 'token_hash', 'answered_by', 'answer_note'];

    protected $casts = ['subtotal' => 'float', 'discount' => 'float', 'tax_rate' => 'float', 'tax' => 'float', 'total' => 'float', 'deposit_percent' => 'float', 'valid_until' => 'date:Y-m-d',
        'token' => 'encrypted', 'decided_at' => 'datetime', 'sent_at' => 'datetime', 'opened_at' => 'datetime', 'answered_at' => 'datetime'];

    /** The status, with "expired" once the client has run out of time. */
    public function getStateAttribute(): string
    {
        return $this->expired() ? 'expired' : (string) $this->status;
    }

    public function expired(): bool
    {
        return in_array($this->status, self::WAITING, true) && (bool) $this->valid_until?->lt(today());
    }

    /** The price before VAT. */
    public function net(): float
    {
        return round($this->subtotal - $this->discount, 2);
    }

    public function items()
    {
        return $this->hasMany(QuotationItem::class)->orderBy('id');
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class)->withTrashed();
    }

    public function client()
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function contact()
    {
        return $this->belongsTo(ClientContact::class, 'client_contact_id');
    }

    public function serviceCategory()
    {
        return $this->belongsTo(ServiceCategory::class);
    }

    public function engagement()
    {
        return $this->belongsTo(Engagement::class);
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class)->orderBy('id');
    }

    public function replaces()
    {
        return $this->belongsTo(self::class, 'replaces_id');
    }

    public function replacement()
    {
        return $this->hasOne(self::class, 'replaces_id')->latestOfMany();
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed()->select('id', 'name');
    }

    public function preparer()
    {
        return $this->belongsTo(User::class, 'prepared_by')->withTrashed()->select('id', 'name');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed()->select('id', 'name');
    }

    public function recorder()
    {
        return $this->belongsTo(User::class, 'answer_recorded_by')->withTrashed()->select('id', 'name');
    }

    public function business(): string
    {
        return $this->client?->name ?? $this->lead?->business_name ?? 'the client';
    }

    /** @return array{name: ?string, email: ?string} the person it is addressed to */
    public function recipient(): array
    {
        $contact = $this->client_id ? $this->contact : null;

        return $contact ? ['name' => $contact->name, 'email' => $contact->email]
            : ($this->client_id ? ['name' => null, 'email' => null] : ['name' => $this->lead?->contact_name, 'email' => $this->lead?->email]);
    }

    public function url(): ?string
    {
        return $this->token ? rtrim(config('app.frontend_url'), '/').'/q/'.$this->token : null;
    }
}
