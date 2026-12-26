<?php

namespace App\Http\Controllers;

use App\Models\Quotation;
use App\Services\Quotations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** What a client can see and do with the private link to their quotation. No sign-in, and one quotation only. */
class QuotationLinkController extends Controller
{
    /** Links stop working this many days after the offer ends or is answered. */
    private const DAYS = 90;

    public function show(string $token)
    {
        $q = $this->find($token);
        if (! $q->opened_at && ! $this->isStaff()) {
            Quotation::whereKey($q->id)->toBase()->update(['opened_at' => now()]);
        }

        return $this->view($q);
    }

    public function answer(Request $request, string $token, Quotations $quotations)
    {
        $d = $request->validate(['answer' => 'required|in:accepted,changes_requested,declined', 'name' => 'required_if:answer,accepted|nullable|string|min:3|max:255', 'agree' => 'accepted_if:answer,accepted', 'note' => 'required_unless:answer,accepted|nullable|string|max:1000'],
            ['name.required_if' => 'Please type your full name.', 'agree.accepted_if' => 'Please tick the box to accept.']);
        $id = $this->find($token)->id;
        $this->clientOnly('Use Record answer on the quotation.');
        DB::transaction(function () use ($id, $d, $quotations) {
            $q = Quotation::lockForUpdate()->findOrFail($id);
            if (! $this->can($q)) {
                $this->refuse('This quotation has changed since you opened the page. Refresh to see where it stands.');
            }
            $quotations->answer($q, $d['answer'], $d['name'] ?? $q->recipient()['name'], $d['note'] ?? null, 'link');
        });

        return $this->view($this->find($token));
    }

    public function pdf(string $token)
    {
        $q = $this->find($token);
        abort_unless($this->readable($q), 404);

        return QuotationController::document($q);
    }

    private function find(string $token): Quotation
    {
        $q = Quotation::where('token_hash', hash('sha256', $token))->with('items', 'client', 'lead', 'contact', 'serviceCategory', 'creator')->first();
        $end = $q?->valid_until->copy()->max($q->answered_at ?? $q->valid_until);
        abort_if(! $q || $end->lt(now()->subDays(self::DAYS)), 404, 'This link is not valid any more. Please contact Salons Assured.');

        return $q;
    }

    private function can(Quotation $q): bool
    {
        return in_array($q->status, Quotation::WAITING, true) && ! $q->expired();
    }

    /** An offer that was taken back or replaced must not be read as if it still stood. */
    private function readable(Quotation $q): bool
    {
        return in_array($q->status, [...Quotation::WAITING, 'accepted', 'declined'], true);
    }

    private function view(Quotation $q): array
    {
        $base = ['stage' => $q->state, 'code' => $q->code, 'title' => $q->title, 'name' => $q->recipient()['name'], 'business' => $q->business()];

        return $this->readable($q) ? $base + ['can_answer' => $this->can($q), 'service' => $q->serviceCategory->name, 'net' => $q->net(), 'items' => $q->items->map->only('id', 'description', 'quantity', 'unit_price', 'amount'),
            'deposit' => $q->deposit_percent ? round($q->total * $q->deposit_percent / 100, 2) : null, 'answered_at' => $q->answered_at, 'answered_by' => $q->answered_by, 'answer_note' => $q->answer_note, 'from' => $q->creator?->name]
            + $q->only('scope', 'terms', 'subtotal', 'discount', 'tax_rate', 'tax', 'total', 'deposit_percent') + ['valid_until' => $q->valid_until->toDateString()] : $base;
    }
}
