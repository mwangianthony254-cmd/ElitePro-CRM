<?php

namespace App\Http\Controllers;

use App\Models\Visit;
use App\Models\VisitInvite;
use App\Services\Visits;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** What a client can see and do with the private link in their message. No sign-in, and one visit only. */
class VisitLinkController extends Controller
{
    /** Links stop working this many days after the visit. */
    private const DAYS = 60;

    public function __construct(private Visits $visits) {}

    public function show(string $token)
    {
        $i = $this->find($token);
        if (! $i->opened_at && ! $this->isStaff()) {
            $i->update(['opened_at' => now()]);
        }

        return $this->view($i);
    }

    public function answer(Request $request, string $token)
    {
        $d = $request->validate(['answer' => 'required|in:confirmed,reschedule_requested,declined', 'note' => 'required_unless:answer,confirmed|nullable|string|max:1000']);

        return $this->act($token, 'answer', fn (Visit $v, $who) => $this->visits->answer($v, $d['answer'], $d['note'] ?? null, $who));
    }

    public function decide(Request $request, string $token)
    {
        $d = $request->validate(VisitController::decisionRules());

        return $this->act($token, 'decide', fn (Visit $v, $who) => $this->visits->decide($v, $d, $who));
    }

    public function concern(Request $request, string $token)
    {
        $d = $request->validate(['details' => 'required|string|max:3000']);

        return $this->act($token, null, fn (Visit $v, $who) => $this->visits->complain($v, ['kind' => 'other', 'details' => $d['details']], $who));
    }

    private function find(string $token): VisitInvite
    {
        $i = VisitInvite::where('token_hash', hash('sha256', $token))->with('contact:id,name', 'visit.client:id,name', 'visit.consultant')->first();
        abort_if(! $i || $i->visit->ends_at->lt(now()->subDays(self::DAYS)), 404, 'This link is not valid any more. Please contact Salons Assured.');

        return $i;
    }

    private function act(string $token, ?string $step, callable $work): array
    {
        $i = $this->find($token);
        $this->clientOnly($step ? 'Record what they told you on the visit.' : 'Record the complaint under Quality.');
        DB::transaction(function () use ($i, $step, $work) {
            $v = Visit::lockForUpdate()->findOrFail($i->visit_id);
            if ($step && ! $this->can($v)[$step]) {
                $this->refuse('This visit has moved on since you opened the page. Refresh to see where it stands.');
            }
            $work($v, $i->contact);
        });

        return $this->view($this->find($token));
    }

    private function can(Visit $v): array
    {
        return ['answer' => in_array($v->status, Visit::BOOKED, true) && $v->starts_at->isFuture(), 'decide' => $v->status === 'verified'];
    }

    /** Internal notes, fees, challenges and attendance warnings stay out of this. */
    private function view(VisitInvite $i): array
    {
        $v = $i->visit;
        $checked = in_array($v->status, ['verified', ...Visit::CLIENT_APPROVED, 'disputed'], true);

        return ['name' => $i->contact->name, 'business' => $v->client->name, 'title' => $v->title, 'details' => $v->details, 'expected' => $v->expected, 'resources' => $v->resources, 'mode' => $v->mode,
            'starts_at' => $v->starts_at, 'ends_at' => $v->ends_at, 'consultant' => $v->consultant->name, 'consultant_title' => $v->consultant->title,
            'stage' => match (true) {
                $v->status === 'verified' => 'approve',
                in_array($v->status, Visit::BOOKED, true) => $v->starts_at->isFuture() ? $v->status : 'past',
                in_array($v->status, ['cancelled', 'missed'], true) => $v->status,
                $v->client_decision !== null && $checked => 'decided',
                default => 'working',
            },
            'answer_note' => $v->answer_note, 'decision' => $checked ? $v->client_decision : null, 'can' => $this->can($v),
            'report' => $checked ? $v->only('activities', 'topics', 'attendees', 'recommendations', 'follow_up') + ['arrived' => $v->checked_in_at, 'left' => $v->checked_out_at] : null];
    }
}
