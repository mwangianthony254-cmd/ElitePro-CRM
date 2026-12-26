import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { api, type Row } from './api'
import { byId, date, kes, label, LISTS, today } from './format'
import { useSession } from './session'
import { Badge, Button, DataTable, Dialog, Facts, FormDialog, Loaded, useAct, useDialog, useToast } from './ui'

const STAGES: Record<string, [string, string]> = { earned: ['Waiting for finance', 'submitted'], waiting: ['Waiting for the client to pay', 'on_hold'], payable: ['Ready to pay', 'confirmed'], scheduled: ['In a payment', 'verified'], paid: ['Paid', 'paid'], rejected: ['Not approved', 'rejected'] }
export const StageBadge = ({ value }: { value: string }) => <Badge value={STAGES[value][1]} text={STAGES[value][0]} />
export const STAGE_OPTIONS = Object.entries(STAGES).map(([value, [label]]) => ({ value, label }))
const STATES: Record<string, [string, string]> = { prepared: ['Waiting for approval', 'submitted'], approved: ['Approved, not sent', 'verified'], paid: ['Paid', 'paid'], cancelled: ['Cancelled', 'cancelled'] }
export const PayoutBadge = ({ value }: { value: string }) => <Badge value={STATES[value][1]} text={STATES[value][0]} />
export const PAYOUT_OPTIONS = Object.entries(STATES).map(([value, [label]]) => ({ value, label }))

export const usePayOptions = (enabled = true) => useQuery({ queryKey: ['pay', 'options'], enabled, queryFn: () => api.get('pay/options') }).data as Row | undefined
export const terms = (a: Row) => a.rate != null ? `${a.rate}% of ${a.kind === 'delivery' ? 'the value of the work' : 'what clients pay, before VAT'}` : `${kes(a.amount)} a month`
/** What a percentage was taken of. */
export const Basis = ({ e }: { e: Row }) => e.rate != null ? <div className="text-[13px] text-soft">{e.rate}% of {kes(e.base)}</div> : null

/** One payment with its working. Finance also gets the steps that are open to them. */
export function PayoutDialog({ id, onClose }: { id: string | number; onClose: () => void }) {
  const { can, me } = useSession(), { open, dialog } = useDialog(), { act, busy } = useAct(), url = 'payouts/' + id, q = useQuery({ queryKey: ['payouts', 'one', String(id)], queryFn: () => api.get(url) }), manage = can('finance.manage')
  return <Dialog wide title={q.data?.code ?? 'Payment'} onClose={onClose}><Loaded q={q}>{(p: Row) => <div className="space-y-6">
    <div className="flex flex-wrap items-center justify-between gap-2"><PayoutBadge value={p.status} /><div className="flex flex-wrap gap-2">
      <a className="inline-flex min-h-8 items-center rounded-md border border-[#b8c3d0] px-2.5 text-[13px] font-semibold hover:bg-page" href={`/api/${url}/pdf`}>Download PDF</a>
      {manage && ['prepared', 'approved'].includes(p.status) && <Button small kind="danger" onClick={() => open(c => <FormDialog title={`Cancel ${p.code}`} action="Cancel the payment" done="Payment cancelled" onClose={c} intro="The earnings in it become ready to pay again." fields={[{ name: 'reason', label: 'Reason', required: true }]} submit={v => api.post(url + '/cancel', v)} />)}>Cancel</Button>}
      {can('pay.approve') && p.status === 'prepared' && p.prepared_by !== me!.id && <Button small kind="primary" disabled={busy} onClick={() => act(() => api.post(url + '/approve'), 'Payment approved')}>Approve</Button>}
      {manage && p.status === 'approved' && <Button small kind="primary" onClick={() => open(c => <FormDialog title="Record that this was paid" action="Mark as paid" done="Payment recorded" onClose={c} initial={{ paid_on: today(), method: p.send_to?.pay_method }} intro={<>Send {kes(p.net)} from your bank or M-Pesa first. This system only keeps the record.{p.send_to?.pay_account && <strong className="mt-2 block text-ink">{label(p.send_to.pay_method)}: {p.send_to.pay_account}</strong>}</>} fields={[{ name: 'paid_on', label: 'Date sent', type: 'date', required: true, half: true }, { name: 'method', label: 'Sent by', type: 'select', options: LISTS.method.filter(m => m.value !== 'card'), required: true, half: true }, { name: 'reference', label: 'Transaction reference', required: true }]} submit={v => api.post(url + '/record', v)} />)}>Record as paid</Button>}</div></div>
    {p.status === 'prepared' && p.prepared_by === me!.id && <p className="text-soft">Someone else must approve this, because you prepared it.</p>}
    {p.cancel_reason && <p>Cancelled: {p.cancel_reason}</p>}
    <Facts items={[['Consultant', p.payee_name], [p.paid_on ? 'Paid on' : 'Planned for', date(p.paid_on ?? p.pay_on)], ...(p.reference ? [['Reference', `${label(p.method)}, ${p.reference}`]] : []), ...(can('finance.view') ? [['Prepared by', p.preparer?.name], ['Approved by', p.approver?.name]] : [])] as [string, string][]} />
    <div className="overflow-hidden rounded-md border border-line"><DataTable rows={p.earnings} empty="The earnings were released when this was cancelled." cols={[{ head: 'For', cell: e => <>{e.description}<Basis e={e} />{!e.taxable && <div className="text-[13px] text-soft">No tax</div>}</> }, { head: 'Client', cell: e => e.client?.name ?? '' }, { head: 'Date', cell: e => date(e.earned_on) }, { head: 'Amount', right: true, cell: e => kes(e.amount) }]} /></div>
    <Sums p={p} />
    {p.tax > 0 && p.paid_on && <p className="text-soft">{p.remittance ? <>Tax paid to KRA on {date(p.remittance.paid_on)}.{p.certificate_no && ` Certificate ${p.certificate_no}.`}</> : `Tax to be paid to KRA by ${date(p.tax_due_on)}.`} {p.documents?.map((d: Row) => <a key={d.id} className="link" href={`/api/documents/${d.id}/download`}>Download the certificate</a>)}</p>}
  </div>}</Loaded>{dialog}</Dialog>
}
export function Sums({ p }: { p: Row }) {
  return <dl className="ml-auto grid max-w-sm grid-cols-[1fr_auto] gap-x-6 gap-y-1.5 tabular-nums"><dt>Total</dt><dd className="text-right">{kes(p.gross)}</dd>
    <dt>Withholding tax<div className="text-[13px] text-soft">{p.tax > 0 ? <>{p.tax_rate}% of {kes(p.tax_base)}{p.tax_base > p.taxable && ', including earlier payments this month that were not taxed'}</> : 'None. This month is under the exemption'}</div></dt><dd className="text-right">−{kes(p.tax)}</dd><dt className="font-bold">To the consultant</dt><dd className="text-right font-bold">{kes(p.net)}</dd></dl>
}

/** Choose what to pay and see the tax before saving. */
export function PrepareDialog({ consultant, onClose, onSaved }: { consultant?: string; onClose: () => void; onSaved: (p: Row) => void }) {
  const o = usePayOptions(), { act, busy } = useAct(), [who, setWho] = useState(consultant ?? ''), [on, setOn] = useState(today()), [left, setLeft] = useState<number[]>([])
  const all = useQuery({ queryKey: ['pay', 'quote', who, on, left], enabled: !!who && !!on, placeholderData: (p: any, prev: any) => (prev?.queryKey[2] === who ? p : undefined), queryFn: async () => {
    const first = await api.post('payouts/quote', { consultant_id: who, pay_on: on })
    const ids = first.earnings.map((e: Row) => e.id).filter((i: number) => !left.includes(i))
    return { ...(left.length && ids.length ? await api.post('payouts/quote', { consultant_id: who, pay_on: on, ids }) : first), ids }
  } }), d = all.data as Row | undefined
  const save = async () => { const p = await act(() => api.post('payouts', { consultant_id: who, pay_on: on, ids: d!.ids }), 'Payment prepared. It now needs approval.'); if (p) { onClose(); onSaved(p) } }
  return <Dialog wide title="Prepare a payment" onClose={onClose}><div className="grid gap-4 sm:grid-cols-2">
    <label className="font-semibold">Consultant<select className="input mt-1.5 font-normal" value={who} onChange={e => { setWho(e.target.value); setLeft([]) }}><option value="">Choose…</option>{byId(o?.consultants).map(c => <option key={c.value} value={c.value}>{c.label}</option>)}</select></label>
    <label className="font-semibold">Planned payment date<input type="date" className="input mt-1.5 font-normal" value={on} onChange={e => setOn(e.target.value)} /><span className="mt-1 block text-[13px] font-normal text-soft">Tax is worked out for this month.</span></label></div>
    {all.error && <p role="alert" className="mt-5 rounded-md bg-[#fbe6e6] px-3 py-2 font-medium text-[#8f2329]">{all.error.message}</p>}
    {d && <div className="mt-6 space-y-5">{d.problem && <p role="alert" className="rounded-md bg-[#fdf0d5] px-3 py-2 font-medium text-[#77500a]">{d.problem}</p>}{!d.problem && d.certificate_expired && <p className="rounded-md bg-[#fdf0d5] px-3 py-2 text-[#77500a]">Their tax compliance certificate has expired or was never recorded. You can still pay them.</p>}
      <div className="overflow-hidden rounded-md border border-line"><DataTable rows={d.earnings} empty="Nothing is ready to pay to this consultant." cols={[{ head: 'Pay', cell: e => <label className="flex items-start gap-2.5"><input type="checkbox" className="mt-1 size-4 accent-rose-deep" checked={!left.includes(e.id)} onChange={() => setLeft(left.includes(e.id) ? left.filter(i => i !== e.id) : [...left, e.id])} /><span>{e.description}<Basis e={e} /></span></label> }, { head: 'Client', cell: e => e.client?.name ?? '' }, { head: 'Date', cell: e => date(e.earned_on) }, { head: 'Amount', right: true, cell: e => kes(e.amount) }]} /></div>
      {!d.problem && d.ids.length > 0 && d.gross !== undefined && <Sums p={d} />}</div>}
    <div className="mt-6 flex justify-end gap-2"><Button onClick={onClose}>Cancel</Button><Button kind="primary" disabled={busy || all.isFetching || !d || !!d.problem || !d.ids.length} onClick={save}>Prepare payment</Button></div></Dialog>
}

/** Tax and payment details. Only finance can open this. */
export function ProfileDialog({ id, onClose }: { id: number; onClose: () => void }) {
  const q = useQuery({ queryKey: ['pay', 'profile', id], queryFn: () => api.get('pay/consultants/' + id), gcTime: 0 }), o = usePayOptions(), toast = useToast(), c = q.data as Row | undefined
  if (!c || !o) return <Dialog title="Tax and payment details" onClose={onClose}><Loaded q={q}>{() => null}</Loaded></Dialog>
  return <FormDialog title={`${c.name}: tax and payment details`} onClose={onClose} initial={c} submit={async v => { await api.put('pay/consultants/' + id, v); toast('Details saved') }} intro="When the payment account changes, the consultant and the approvers are told."
    fields={[{ name: 'kra_pin', label: 'KRA PIN', half: true, hint: 'Stored encrypted.' }, { name: 'tax_certificate_expires_on', label: 'Tax compliance certificate expires', type: 'date', half: true }, { name: 'tax_residency', label: 'Tax residency', type: 'select', half: true, options: LISTS.residency }, { name: 'engagement_type', label: 'Type of work', type: 'select', half: true, options: LISTS.engagementType }, { name: 'tax_category_id', label: 'Tax category', type: 'select', options: byId(o.tax_categories), hint: 'Decides how much tax is withheld. Ask your accountant if you are not sure.' },
      { name: 'pay_method', label: 'Paid by', type: 'select', half: true, options: LISTS.method.filter(m => ['mpesa', 'bank_transfer'].includes(m.value)) }, { name: 'pay_account', label: 'M-Pesa number, or bank and account', half: true, required: true, show: v => !!v.pay_method, hint: 'Stored encrypted.' }]} />
}
