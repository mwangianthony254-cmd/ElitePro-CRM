<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Consultant;
use App\Models\Document;
use App\Models\Payout;
use App\Models\TaxCategory;
use App\Models\TaxRemittance;
use App\Services\DocumentStore;
use App\Services\Inbox;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Withholding tax: what was deducted, what KRA is still owed, and the papers that prove it. */
class TaxController extends Controller
{
    public function index(Request $request)
    {
        $year = $this->year($request);
        $paid = fn () => Payout::where('status', 'paid')->where('tax', '>', 0);
        $months = $paid()->whereYear('paid_on', $year)->selectRaw("to_char(paid_on, 'YYYY-MM') as month, count(*) as payments, sum(taxable) as fees, sum(tax) as withheld, coalesce(sum(tax) filter (where tax_remittance_id is not null), 0) as remitted")
            ->groupByRaw('1')->orderByRaw('1')->get()->map(fn ($m) => ['month' => $m->month, 'payments' => (int) $m->payments, 'fees' => (float) $m->fees, 'withheld' => (float) $m->withheld, 'remitted' => (float) $m->remitted, 'owed' => round($m->withheld - $m->remitted, 2)]);

        return [
            'year' => $year, 'months' => $months, 'withheld' => $months->sum('withheld'), 'remitted' => $months->sum('remitted'),
            // Everything KRA is owed today, whatever the year.
            'owed' => $paid()->whereNull('tax_remittance_id')->orderBy('tax_due_on')->orderBy('id')->get()->map(fn ($p) => $this->row($p)),
            'without_certificate' => $paid()->whereNotNull('tax_remittance_id')->whereNull('certificate_no')->orderBy('id')->get()->map(fn ($p) => $this->row($p)),
            'remittances' => TaxRemittance::whereYear('paid_on', $year)->with('recorder', 'payouts:id,code,tax_remittance_id', 'documents.latestVersion')->latest('paid_on')->latest('id')->get(),
            'categories' => TaxCategory::with('confirmer')->orderBy('id')->get(),
            'documents' => Consultant::where('status', 'active')->orderBy('name')->get()->filter(fn ($c) => ! $c->kra_pin || ! $c->tax_category_id || ! $c->tax_certificate_expires_on || $c->tax_certificate_expires_on->lte(today()->addDays(30)))
                ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'missing_pin' => ! $c->kra_pin, 'missing_category' => ! $c->tax_category_id, 'certificate_expires_on' => $c->tax_certificate_expires_on?->toDateString()])->values(),
        ];
    }

    /** One line for each payment, for the accountant and for filing in iTax. */
    public function export(Request $request)
    {
        $year = $this->year($request);
        $rows = Payout::where('status', 'paid')->whereYear('paid_on', $year)->with('taxCategory:id,name', 'remittance')->orderBy('paid_on')->orderBy('id')->get();
        ActivityLog::record('exported', null, "Withholding tax report for $year downloaded");
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['Payment', 'Paid on', 'Consultant', 'KRA PIN', 'Tax category', 'Fees subject to tax (KES)', 'Tax worked out on (KES)', 'Rate (%)', 'Tax withheld (KES)', 'Paid to consultant (KES)', 'Pay KRA by', 'Paid to KRA on', 'KRA reference', 'Certificate number'], escape: '');
        // A leading apostrophe stops a spreadsheet from running a name as a formula.
        $safe = fn ($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : $v;
        foreach ($rows as $p) {
            fputcsv($out, [$p->code, $p->paid_on->toDateString(), $safe($p->payee_name), $safe($p->payee_pin), $safe($p->taxCategory->name), $p->taxable, $p->tax_base, $p->tax_rate, $p->tax, $p->net, $p->tax_due_on?->toDateString(),
                $p->remittance?->paid_on->toDateString(), $safe($p->remittance?->reference), $safe($p->certificate_no)], escape: '');
        }
        rewind($out);

        return response("\u{FEFF}".stream_get_contents($out), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"withholding-tax-$year.csv\""]);
    }

    public function saveCategory(Request $request, ?int $id = null)
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:255', Rule::unique('tax_categories')->ignore($id)], 'rate' => 'required|numeric|between:0,100', 'monthly_exemption' => 'nullable|numeric|min:0|max:9999999', 'remit_days' => 'required|integer|between:1,60', 'active' => 'boolean']);
        $c = $id ? TaxCategory::findOrFail($id) : new TaxCategory;
        $c->fill($d);
        if ($c->isDirty(['rate', 'monthly_exemption', 'remit_days'])) {
            $c->fill(['confirmed_by' => null, 'confirmed_at' => null]);
        }
        $c->save();

        return $c->fresh();
    }

    public function confirm(Request $request, int $id)
    {
        $c = TaxCategory::findOrFail($id);
        $c->update(['confirmed_by' => $request->user()->id, 'confirmed_at' => now()]);

        return $c;
    }

    /** Records tax already paid to KRA. The payments chosen add up to the amount. */
    public function remit(Request $request, DocumentStore $store)
    {
        $d = $request->validate(['payout_ids' => 'required|array|min:1|max:500', 'payout_ids.*' => 'integer', 'paid_on' => 'required|date|before_or_equal:today', 'reference' => 'required|string|max:100|unique:tax_remittances,reference', 'file' => ['nullable', ...DocumentStore::fileRules()]]);

        return response()->json($store->transaction(function () use ($request, $d, $store) {
            $rows = Payout::whereKey($d['payout_ids'])->where('status', 'paid')->where('tax', '>', 0)->whereNull('tax_remittance_id')->lockForUpdate()->get();
            if ($rows->count() !== count(array_unique($d['payout_ids']))) {
                $this->refuse('Some of this tax has already been recorded. Refresh the page and choose again.');
            }
            if ($rows->max('paid_on')->gt($d['paid_on'])) {
                $this->refuse('Tax cannot be paid to KRA before it was deducted.', 'paid_on');
            }
            $t = TaxRemittance::create(['amount' => round($rows->sum('tax'), 2), 'paid_on' => $d['paid_on'], 'reference' => $d['reference'], 'recorded_by' => $request->user()->id]);
            $rows->each(fn ($p) => $p->update(['tax_remittance_id' => $t->id]));
            if ($request->file('file')) {
                $doc = Document::create(['title' => "KRA payment {$t->code}", 'category' => 'finance_record', 'owner_type' => 'tax_remittance', 'owner_id' => $t->id, 'created_by' => $request->user()->id]);
                $store->addVersion($doc, $request->file('file'));
            }

            return $t->fresh();
        }), 201);
    }

    /** The certificate that iTax issues once the tax is paid. The consultant can download it. */
    public function certificate(Request $request, int $id, DocumentStore $store, Inbox $inbox)
    {
        $d = $request->validate(['certificate_no' => ['required', 'string', 'max:100', Rule::unique('payouts')->ignore($id)], 'file' => ['nullable', ...DocumentStore::fileRules()]]);
        $store->transaction(function () use ($request, $id, $d, $store, $inbox) {
            $p = Payout::with('consultant')->lockForUpdate()->findOrFail($id);
            if (! $p->tax_remittance_id) {
                $this->refuse('Record the payment to KRA first.');
            }
            $p->update(['certificate_no' => $d['certificate_no']]);
            if ($request->file('file')) {
                $doc = Document::firstOrCreate(['owner_type' => 'payout', 'owner_id' => $p->id], ['title' => "Withholding tax certificate for {$p->code}", 'category' => 'tax_compliance', 'consultant_id' => $p->consultant_id, 'created_by' => $request->user()->id]);
                $store->addVersion($doc, $request->file('file'));
            }
            $inbox->tell([$p->consultant->user_id ? User::where('active', true)->find($p->consultant->user_id) : null], ActivityLog::record('certificate', $p, "Your withholding tax certificate for {$p->code} is ready"));
        });

        return response()->noContent();
    }

    private function row(Payout $p): array
    {
        return $p->only('id', 'code', 'payee_name', 'tax', 'taxable') + ['paid_on' => $p->paid_on->toDateString(), 'due_on' => $p->tax_due_on?->toDateString()];
    }

    private function year(Request $request): int
    {
        return (int) ($request->validate(['year' => 'nullable|integer|between:2020,2100'])['year'] ?? now()->year);
    }
}
