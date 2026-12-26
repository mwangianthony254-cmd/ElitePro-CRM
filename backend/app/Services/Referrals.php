<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Consultant;
use App\Models\Earning;
use App\Models\Expense;
use App\Models\Lead;
use App\Models\LoyaltySetting;
use App\Models\ReferralReward;
use App\Models\Referrer;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Who sent us a new client, and what they are owed. A reward is a percentage of the first agreement,
 * before VAT, and can only be approved once the client has paid that much.
 */
class Referrals
{
    public const VALUE = "(select e.contract_value from engagements e where e.lead_id = leads.id and e.deleted_at is null and e.status in ('approved', 'converted') order by e.id limit 1)";

    public const PAID = '(select coalesce(sum(p.amount * i.subtotal / nullif(i.total, 0)), 0) from payments p join invoices i on i.id = p.invoice_id where i.client_id = leads.client_id and i.voided_at is null)';

    public function __construct(private Inbox $inbox) {}

    public static function stage(): string
    {
        $value = self::VALUE;
        $paid = self::PAID;

        return "coalesce((select case when w.status = 'approved' and w.earning_id is not null then case (select x.status from earnings x where x.id = w.earning_id) when 'paid' then 'paid' when 'rejected' then 'refused' else 'approved' end else w.status end from referral_rewards w where w.lead_id = leads.id),
            case when leads.stage = 'lost' then 'lost' when leads.stage <> 'won' then 'open' when $value is null then 'won' when $value <= 0 then 'won' when round($paid, 2) + 0.01 >= $value then 'ready' else 'waiting' end)";
    }

    /** Every referral with its value, what the client has paid and where the reward stands. */
    public function query(): Builder
    {
        return Lead::whereNotNull('leads.referrer_id')->select('leads.id', 'leads.code', 'leads.business_name', 'leads.referrer_id', 'leads.referral_rate', 'leads.referred_at', 'leads.referral_recorded_by', 'leads.client_id', 'leads.service_category_id', 'leads.stage', 'leads.closed_at')
            ->selectRaw(self::VALUE.'::float as contract_value')->selectRaw('round('.self::PAID.', 2)::float as client_paid')->selectRaw(self::stage().' as reward_stage')
            ->with(['referrer' => fn ($q) => $q->with(Referrer::PERSON), 'serviceCategory:id,name', 'client:id,name', 'reward.earning:id,code,status']);
    }

    /** Null when the enquiry can count as this person's referral, otherwise the reason it cannot. */
    public function refusal(Lead $l, Referrer $r): ?string
    {
        if ($l->referrer_id) {
            return 'This enquiry already has a referrer.';
        }
        if (! $r->active || $r->erased_at) {
            return 'This referrer is not active.';
        }
        if (in_array($l->stage, ['won', 'lost'], true)) {
            return 'This enquiry is already closed. A referral must be recorded before that.';
        }
        $digits = substr(preg_replace('/\D/', '', (string) $l->phone), -9);
        $same = fn (Builder $q) => $q->where(function ($w) use ($digits, $l) {
            $w->whereRaw('false');
            if (strlen($digits) === 9) {
                $w->orWhereRaw("right(regexp_replace(phone, '\\D', '', 'g'), 9) = ?", [$digits]);
            }
            if ($l->email) {
                $w->orWhereRaw('lower(email) = ?', [mb_strtolower($l->email)]);
            }
        });
        $self = match (true) {
            (bool) $r->client_id => $l->business_id === $r->client_id || $same(ClientContact::where('client_id', $r->client_id))->exists(),
            (bool) $r->consultant_id => $same(Consultant::whereKey($r->consultant_id))->exists(),
            (bool) $r->user_id => $same(User::whereKey($r->user_id))->exists(),
            default => $same(Referrer::whereKey($r->id))->exists(),
        };
        if ($self) {
            return 'People cannot refer themselves.';
        }
        $real = Client::whereNotIn('status', Client::PROSPECT);
        if ($same(ClientContact::whereIn('client_id', (clone $real)->select('id')))->exists() || ($l->business_id && (clone $real)->whereKey($l->business_id)->exists())) {
            return 'This business is already a client.';
        }
        if ($same(Lead::where('id', '<', $l->id))->exists()) {
            return 'This business had already contacted us before.';
        }

        return null;
    }

    public function link(Lead $l, Referrer $r, ?User $by): void
    {
        if ($why = $this->refusal($l, $r)) {
            $this->stop($why, 'referrer_id');
        }
        $l->update(['referrer_id' => $r->id, 'referral_rate' => $r->rate ?? LoyaltySetting::current()->referral_rate, 'referred_at' => now(), 'referral_recorded_by' => $by?->id, 'source' => 'referral']);
    }

    /** From the website, with the code on the link. Returns a note for staff when it did not count. */
    public function fromCode(Lead $l, string $code): ?string
    {
        $r = Referrer::where('code', mb_strtoupper(trim($code)))->first();
        if (! $r) {
            return null;
        }
        if ($why = $this->refusal($l, $r)) {
            return "The referral by {$r->code} was not counted. $why";
        }
        $this->link($l, $r, null);

        return null;
    }

    public function decide(int $lead, string $decision, ?string $note, User $by): void
    {
        DB::transaction(function () use ($lead, $decision, $note, $by) {
            Lead::lockForUpdate()->findOrFail($lead);
            $l = $this->query()->findOrFail($lead);
            if ($l->reward) {
                $this->stop('This reward has already been decided.');
            }
            if ($decision === 'approved' && $l->reward_stage !== 'ready') {
                $this->stop('The reward can be approved once the client has paid the full value of the first agreement.');
            }
            $r = $l->referrer;
            if (in_array($by->id, [$l->referral_recorded_by, $r->created_by], true)) {
                $this->stop('Someone other than the person who recorded this referrer or referral must decide.');
            }
            if ($by->id === ($r->user_id ?? $r->consultant?->user_id)) {
                $this->stop('You cannot decide on your own reward.');
            }
            if ($decision === 'approved' && ($r->erased_at || $r->consultant?->erased_at)) {
                $this->stop('The details of this referrer were erased, so there is nobody to pay.');
            }
            $value = (float) $l->contract_value;
            $amount = round($value * $l->referral_rate / 100, 2);
            if ($decision === 'approved' && $amount <= 0) {
                $this->stop('This referral has no reward to pay.');
            }
            $earning = null;
            if ($decision === 'approved' && ($r->consultant_id || $r->user_id)) {
                // Paid with their other earnings, so tax is handled in one place.
                $earning = Earning::create(['consultant_id' => $r->consultant_id, 'user_id' => $r->user_id, 'kind' => 'referral', 'description' => "Referral of {$l->business_name}", 'amount' => $amount, 'base' => $value, 'rate' => $l->referral_rate, 'earned_on' => today(),
                    'client_id' => $l->client_id, 'status' => 'approved', 'created_by' => $by->id, 'decided_by' => $by->id, 'decided_at' => now()]);
            }
            $w = ReferralReward::create(['lead_id' => $l->id, 'referrer_id' => $r->id, 'value' => $value, 'rate' => $l->referral_rate, 'amount' => $decision === 'approved' ? $amount : 0, 'status' => $decision, 'note' => $note, 'decided_by' => $by->id, 'decided_at' => now(), 'earning_id' => $earning?->id]);
            if ($decision === 'approved') {
                $this->inbox->tell($this->inbox->holders('finance.manage'), ActivityLog::record('approved', $w, "Referral reward {$w->code} of KES ".number_format($amount, 2)." for {$r->who()} is approved and can be paid"));
            }
        });
    }

    /** Records money that finance has already sent. The system itself moves none. */
    public function pay(int $lead, array $d, User $by): void
    {
        DB::transaction(function () use ($lead, $d, $by) {
            $w = ReferralReward::lockForUpdate()->where('lead_id', $lead)->with(['referrer' => fn ($q) => $q->with(Referrer::PERSON), 'lead'])->firstOrFail();
            if ($w->status !== 'approved') {
                $this->stop('Only an approved reward can be paid.');
            }
            if ($w->earning_id) {
                $this->stop('This reward is paid with the person\'s other earnings, under Payments.');
            }
            if ($w->decided_by === $by->id) {
                $this->stop('Someone other than the person who approved the reward must record the payment.');
            }
            $x = Expense::create(['category' => 'referral', 'description' => "Referral reward {$w->code} for {$w->lead->business_name}", 'supplier' => $w->referrer->who(), 'amount' => $w->amount, 'spent_on' => $d['paid_on'], 'method' => $d['method'], 'reference' => $d['reference'] ?? null,
                'client_id' => $w->lead->client_id, 'status' => 'approved', 'created_by' => $by->id, 'decided_by' => $w->decided_by, 'decided_at' => $w->decided_at]);
            $w->update(['status' => 'paid', 'paid_on' => $d['paid_on'], 'paid_by' => $by->id, 'expense_id' => $x->id]);
        });
    }

    /** Tells the people who approve rewards, on the payment that makes one ready. */
    public function ready(int $client): void
    {
        foreach ($this->query()->where('leads.client_id', $client)->whereRaw(self::stage()." = 'ready'")->get() as $l) {
            if (! ActivityLog::where(['subject_type' => 'lead', 'subject_id' => $l->id, 'action' => 'reward_ready'])->exists()) {
                $log = ActivityLog::create(['user_id' => auth()->id(), 'action' => 'reward_ready', 'subject_type' => 'lead', 'subject_id' => $l->id, 'description' => mb_substr("{$l->business_name} has paid in full, so the reward for {$l->referrer->who()} can be approved", 0, 255)]);
                $this->inbox->tell($this->inbox->holders('loyalty.approve'), $log);
            }
        }
    }

    private function stop(string $message, string $field = 'form'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
