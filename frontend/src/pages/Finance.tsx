import { useState, type FormEvent } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Plus } from 'lucide-react'
import { Link } from 'react-router-dom'
import { api, ApiError, type Row } from '../lib/api'
import { date, isPast, kes, label, LISTS, options, today } from '../lib/format'
import { useSession } from '../lib/session'
import { Badge, Button, Confirm, DataTable, Dialog, Facts, FilterBar, FormDialog, ListPanel, Loaded, NewButton, Page, useAct, useDialog, useFilters } from '../lib/ui'
import { blankItem, Items, itemTotal } from '../lib/items'
import { useClientOptions } from './Assessments'

const paid = (r: Row) => Number(r.paid ?? 0), balance = (r: Row) => Math.round((r.total - paid(r)) * 100) / 100
const state = (r: Row) => (r.voided_at ? 'cancelled' : balance(r) <= 0 ? 'paid' : isPast(r.due_date) ? 'overdue' : paid(r) ? 'part_paid' : 'open')
const State = ({ r }: { r: Row }) => <Badge value={state(r)} text={state(r) === 'cancelled' ? 'Voided' : undefined} />

export default function Finance() {
  const { can } = useSession(), { values, update } = useFilters(), { open, dialog } = useDialog(), manage = can('finance.manage')
  return <Page title="Invoices and payments" intro="Record invoices and the payments received against them." actions={manage && <NewButton onClick={() => open(c => <NewInvoice onClose={c} />)}><Plus size={16} />New invoice</NewButton>}>
    <FilterBar search="Search by number or client" filters={[{ name: 'status', label: 'Status', options: options(['open', 'overdue', 'paid']) }]} />
    <ListPanel path="invoices" extra={{ open: '' }} empty="No invoices yet." cols={[{ head: 'Invoice', cell: r => <><button className="link" onClick={() => update({ open: r.id })}>{r.code}</button><div className="text-[13px] text-soft">{r.description}</div></> }, { head: 'Client', cell: r => r.client?.name }, { head: 'Date', cell: r => date(r.invoice_date) }, { head: 'Due', cell: r => date(r.due_date) }, { head: 'Status', cell: r => <State r={r} /> }, { head: 'Total', right: true, cell: r => kes(r.total) }, { head: 'Paid', right: true, cell: r => kes(paid(r)) }, { head: 'Balance', right: true, cell: r => (r.voided_at ? '' : kes(balance(r))) }]} />
    {values.open && <InvoiceDialog id={values.open} manage={manage} onClose={() => update({ open: '' })} />}{dialog}</Page>
}
function InvoiceDialog({ id, onClose, manage }: { id: string; onClose: () => void; manage: boolean }) {
  const q = useQuery({ queryKey: ['invoice', id], queryFn: () => api.get('invoices/' + id) }), { open, dialog } = useDialog()
  return <Dialog wide title={q.data?.code ?? 'Invoice'} onClose={onClose}><Loaded q={q}>{r => <div className="space-y-6"><div className="flex flex-wrap items-center justify-between gap-2"><State r={r} />{manage && !r.voided_at && <div className="flex gap-2">{!r.payments.length && <Button small kind="danger" onClick={() => open(c => <Confirm title={`Void ${r.code}?`} action="Void invoice" onClose={c} run={() => api.post(`invoices/${id}/void`)}>A voided invoice stays on record but no longer counts as money owed. This cannot be undone.</Confirm>)}>Void</Button>}{balance(r) > 0 && <Button small kind="primary" onClick={() => open(c => <FormDialog title="Record a payment" action="Record payment" done="Payment recorded" onClose={c} initial={{ amount: balance(r), method: 'mpesa', paid_on: today() }} submit={v => api.post(`invoices/${id}/payments`, v)} fields={[{ name: 'amount', label: 'Amount (KES)', type: 'number', step: '0.01', required: true, half: true }, { name: 'paid_on', label: 'Date received', type: 'date', required: true, half: true }, { name: 'method', label: 'Method', type: 'select', options: LISTS.method, required: true, half: true }, { name: 'reference', label: 'Transaction reference', required: true, half: true, show: v => v.method !== 'cash' }]} />)}>Record payment</Button>}</div>}</div>
    <Facts items={[['Client', r.client?.name], ['Project', r.project?.name], ['Quotation', r.quotation && <Link className="link" to={'/quotations?open=' + r.quotation.id}>{r.quotation.code}</Link>], ['Invoice date', date(r.invoice_date)], ['Due date', date(r.due_date)]]} />
    <div className="overflow-hidden rounded-md border border-line"><DataTable rows={r.items} cols={[{ head: 'Description', cell: i => i.description }, { head: 'Quantity', right: true, cell: i => i.quantity }, { head: 'Unit price', right: true, cell: i => kes(i.unit_price) }, { head: 'Amount', right: true, cell: i => kes(i.amount) }]} /></div>
    <dl className="ml-auto grid max-w-xs grid-cols-2 gap-y-1.5 text-right tabular-nums"><dt>Subtotal</dt><dd>{kes(r.subtotal)}</dd><dt>Tax</dt><dd>{kes(r.tax)}</dd><dt className="font-bold">Total</dt><dd className="font-bold">{kes(r.total)}</dd><dt>Paid</dt><dd>{kes(paid(r))}</dd><dt className="font-bold">Balance</dt><dd className="font-bold">{kes(balance(r))}</dd></dl>
    <div><h3 className="mb-2 font-bold">Payments</h3><DataTable rows={r.payments} empty="No payments yet." cols={[{ head: 'Date', cell: p => date(p.paid_on) }, { head: 'Method', cell: p => label(p.method) }, { head: 'Reference', cell: p => p.reference }, { head: 'Amount', right: true, cell: p => kes(p.amount) }]} /></div></div>}</Loaded>{dialog}</Dialog>
}
function NewInvoice({ onClose }: { onClose: () => void }) {
  const clients = useClientOptions(), { act, busy } = useAct()
  const [v, setV] = useState<Row>({ client_id: '', project_id: '', invoice_date: today(), due_date: '', description: '', tax_rate: '16' }), [items, setItems] = useState<Row[]>([blankItem]), [error, setError] = useState('')
  const projects = useQuery({ queryKey: ['projects', 'client', v.client_id], enabled: !!v.client_id, queryFn: () => api.get(`projects?per_page=200&client_id=${v.client_id}`) }).data?.data ?? []
  const sub = itemTotal(items), tax = Math.round(sub * Number(v.tax_rate || 0)) / 100
  const set = (k: string) => (e: any) => setV({ ...v, [k]: e.target.value })
  const save = async (e: FormEvent) => { e.preventDefault(); setError(''); const ok = await act(async () => { try { return await api.post('invoices', { ...v, project_id: v.project_id || null, items }) } catch (x) { setError((x as ApiError).message); throw x } }, 'Invoice created'); if (ok) onClose() }
  const wrap = (text: string, el: React.ReactNode) => <label className="block font-semibold">{text}<div className="mt-1.5 font-normal">{el}</div></label>
  return <Dialog wide title="New invoice" onClose={onClose}><form onSubmit={save} className="space-y-5"><div className="grid gap-4 sm:grid-cols-2">
    {wrap('Client', <select required className="input" value={v.client_id} onChange={e => setV({ ...v, client_id: e.target.value, project_id: '' })}><option value="">Choose…</option>{clients.map(c => <option key={c.value} value={c.value}>{c.label}</option>)}</select>)}
    {wrap('Project (optional)', <select className="input" value={v.project_id} onChange={set('project_id')}><option value="">None</option>{projects.map((p: Row) => <option key={p.id} value={p.id}>{p.name}</option>)}</select>)}
    {wrap('Invoice date', <input required type="date" className="input" value={v.invoice_date} onChange={set('invoice_date')} />)}{wrap('Due date', <input required type="date" min={v.invoice_date} className="input" value={v.due_date} onChange={set('due_date')} />)}
    {wrap('Description (optional)', <input className="input" value={v.description} onChange={set('description')} />)}{wrap('Tax rate (%)', <input required type="number" min="0" max="100" step="0.01" className="input" value={v.tax_rate} onChange={set('tax_rate')} />)}</div>
    <Items items={items} onChange={setItems} />
    <p className="text-right tabular-nums">Subtotal {kes(sub)}, tax {kes(tax)}, <b>total {kes(sub + tax)}</b></p>{error && <p role="alert" className="rounded-md bg-[#fbe6e6] px-3 py-2 font-medium text-[#8f2329]">{error}</p>}
    <div className="flex justify-end gap-2"><Button onClick={onClose}>Cancel</Button><Button kind="primary" type="submit" disabled={busy}>Create invoice</Button></div></form></Dialog>
}
