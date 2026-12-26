<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Services\Onboarding;
use App\Services\Pay;
use App\Services\ClientCare;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FinanceController extends Controller
{
    private const PAID = '(select coalesce(sum(amount), 0) from payments where payments.invoice_id = invoices.id)';

    public function index(Request $request)
    {
        $q = Invoice::with('client:id,code,name', 'project:id,code,name')->withSum('payments as paid', 'amount')
            ->when($request->client_id, fn ($q, $v) => $q->where('client_id', $v))
            ->when($request->status === 'open', fn ($q) => $q->whereNull('voided_at')->whereRaw('total > '.self::PAID))
            ->when($request->status === 'overdue', fn ($q) => $q->whereNull('voided_at')->whereDate('due_date', '<', today())->whereRaw('total > '.self::PAID))
            ->when($request->status === 'paid', fn ($q) => $q->whereNull('voided_at')->whereRaw('total <= '.self::PAID))
            ->when($request->search, fn ($q, $v) => $q->where(fn ($w) => $w->where('code', 'ilike', "%$v%")
                ->orWhereHas('client', fn ($c) => $c->where('name', 'ilike', "%$v%"))));

        return $this->page($request, $q->latest('invoice_date')->latest('id'));
    }

    public function show(Invoice $invoice)
    {
        return $invoice->load('client:id,code,name', 'project:id,code,name', 'quotation:id,code', 'items', 'payments')->loadSum('payments as paid', 'amount');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'client_id' => 'required|exists:clients,id',
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('client_id', $request->input('client_id'))],
            'invoice_date' => 'required|date', 'due_date' => 'required|date|after_or_equal:invoice_date',
            'description' => 'nullable|string|max:500', 'tax_rate' => 'required|numeric|between:0,100',
            'items' => 'required|array|min:1|max:100', 'items.*.description' => 'required|string|max:255',
            'items.*.quantity' => 'required|numeric|min:0.01|max:99999', 'items.*.unit_price' => 'required|numeric|min:0|max:999999999',
        ]);

        $invoice = DB::transaction(function () use ($request, $data) {
            $items = collect($data['items'])->map(fn ($i) => $i + ['amount' => round($i['quantity'] * $i['unit_price'], 2)]);
            $subtotal = round($items->sum('amount'), 2);
            $tax = round($subtotal * $data['tax_rate'] / 100, 2);
            $invoice = Invoice::create(collect($data)->except('items', 'tax_rate')->all()
                + ['subtotal' => $subtotal, 'tax' => $tax, 'total' => $subtotal + $tax, 'created_by' => $request->user()->id]);
            $invoice->items()->createMany($items->all());

            return $invoice;
        });

        return response()->json($this->show($invoice->fresh()), 201);
    }

    public function payment(Request $request, Invoice $invoice, Onboarding $onboarding, Pay $pay, ClientCare $care)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01', 'method' => 'required|in:mpesa,bank_transfer,cash,card,other',
            'reference' => ['nullable', 'required_unless:method,cash', 'string', 'max:100', 'unique:payments,reference'],
            'paid_on' => 'required|date|before_or_equal:today',
        ]);
        DB::transaction(function () use ($request, $invoice, $data, $onboarding, $pay, $care) {
            $locked = Invoice::lockForUpdate()->findOrFail($invoice->id);
            if ($locked->voided_at) {
                $this->refuse('This invoice has been voided.');
            }
            $balance = round($locked->total - (float) $locked->payments()->sum('amount'), 2);
            if ($data['amount'] > $balance) {
                $this->refuse('The payment is more than the outstanding balance of KES '.number_format($balance, 2).'.', 'amount');
            }
            $payment = $locked->payments()->create($data + ['recorded_by' => $request->user()->id]);
            $pay->fromPayment($payment);
            $care->fromPayment($payment);
            $onboarding->complete($locked->client, 'deposit');
        });

        return $this->show($invoice->fresh());
    }

    public function void(Invoice $invoice)
    {
        if ($invoice->voided_at || $invoice->payments()->exists()) {
            $this->refuse('Only an unpaid invoice can be voided.');
        }
        $invoice->update(['voided_at' => now()]);

        return $this->show($invoice);
    }
}
