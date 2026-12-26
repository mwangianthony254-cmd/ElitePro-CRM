import { useState, type FormEvent, type ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { CircleCheck, Copy, FileSignature, Plus, Send, Target } from 'lucide-react'
import { api, ApiError, type Row } from '../lib/api'
import { addDays, byId, date, dateTime, kes, label, options, today } from '../lib/format'
import { blankItem, Items, itemTotal } from '../lib/items'
import { useLookups, useSession } from '../lib/session'
import { Badge, Button, DataTable, Dialog, Facts, FilterBar, FormDialog, ListPanel, Loaded, NewButton, Page, StatCard, useAct, useDialog, useFilters, useToast } from '../lib/ui'

const STATES = ['draft', 'pending_approval', 'approved', 'sent', 'changes_requested', 'accepted', 'declined', 'expired', 'withdrawn', 'replaced']
const NAMES: Record<string, string> = { sent: 'Waiting for answer', pending_approval: 'To approve' }
const State = ({ r }: { r: Row }) => <Badge value={r.state} text={NAMES[r.state]} />
const EMAIL: Record<string, string> = { pending: 'Email on its way', sent: 'Emailed', logged: 'Email is not set up yet, so it was only written to the log', failed: 'The email could not be sent', not_emailed: 'Not emailed' }
const who = (r: Row) => r.client?.name ?? r.lead?.business_name ?? 'Unknown'

export default function Quotations() {
  const { can } = useSession(), { values, update } = useFilters(), { open, dialog } = useDialog(), q = useQuery({ queryKey: ['quotations', 'summary'], queryFn: () => api.get('quotations/summary') })
  return <Page title="Quotations" intro="Price the work, have it approved, and send it for the client's answer." actions={can('quotations.manage') && <NewButton onClick={() => open(c => <QuotationForm onClose={c} onSaved={id => update({ open: id })} />)}><Plus size={16} />New quotation</NewButton>}>
    <Loaded q={q}>{d => <div className="mb-5 grid gap-4 sm:grid-cols-2 2xl:grid-cols-4">
      <StatCard icon={Send} tone="rose" name="Waiting for an answer" value={kes(d.waiting_value)} note={`${d.waiting} with clients, before VAT`} to="/quotations?status=sent" />
      <StatCard icon={FileSignature} tone="navy" name="To approve" value={d.to_approve} note="Prepared and not sent yet" to="/quotations?status=pending_approval" />
      <StatCard icon={CircleCheck} tone="blue" name="Accepted" value={kes(d.accepted_value)} note={`${d.accepted} in 12 months, before VAT`} to="/quotations?status=accepted" />
      <StatCard icon={Target} tone="pale" name="Acceptance rate" value={d.rate != null ? d.rate + '%' : 'No answers yet'} note="Accepted against declined" /></div>}</Loaded>
    <FilterBar search="Search by number, title or business" filters={[{ name: 'status', label: 'Status', options: STATES.map(s => ({ value: s, label: NAMES[s] ?? label(s) })) }]} />
    <ListPanel path="quotations" extra={{ open: '' }} empty="No quotations here." cols={[{ head: 'Quotation', cell: r => <><button className="link text-left" onClick={() => update({ open: r.id })}>{r.title}</button><div className="text-[13px] text-soft">{r.code}</div></> },
      { head: 'For', cell: r => <>{who(r)}<div className="text-[13px] text-soft">{r.client ? 'Client' : 'Enquiry'}</div></> }, { head: 'Status', cell: r => <State r={r} /> }, { head: 'Prepared by', cell: r => r.creator?.name }, { head: 'Valid until', cell: r => date(r.valid_until) }, { head: 'Total', right: true, cell: r => kes(r.total) }]} />
    {values.open && <Detail id={values.open} onClose={() => update({ open: '' })} onOpen={id => update({ open: id })} />}{dialog}</Page>
}

function Detail({ id, onClose, onOpen }: { id: string; onClose: () => void; onOpen: (id: number) => void }) {
  const q = useQuery({ queryKey: ['quotation', String(id)], queryFn: () => api.get('quotations/' + id) }), { open, dialog } = useDialog(), { act, busy } = useAct(), toast = useToast(), path = `quotations/${id}/`
  return <Dialog wide title={q.data ? `${q.data.code}: ${q.data.title}` : 'Quotation'} onClose={onClose}><Loaded q={q}>{r => {
    const may = (a: string) => r.actions.includes(a), left = Math.round((10000 * r.remaining) / r.net) / 100, started = r.invoices.some((i: Row) => !i.voided_at)
    const copy = () => navigator.clipboard.writeText(r.url).then(() => toast(`Link copied. Send it only to ${r.recipient.name ?? r.business}.`), () => toast('The link could not be copied.', true))
    const send = () => open(c => <FormDialog title={r.sent_at ? 'Send it again' : `Send to ${r.recipient.name ?? r.business}`} action="Send" done={r.sent_at ? 'Sent again' : 'Quotation sent'} onClose={c} initial={{ email: !!r.recipient.email }} submit={v => api.post(path + 'send', { email: !!v.email })}
      intro={r.recipient.email ? 'They get a private link where they can read, download and answer the quotation.' : `${r.recipient.name ?? 'This contact'} has no email address. This opens the private link so that you can copy it and send it by WhatsApp.`} fields={r.recipient.email ? [{ name: 'email', label: `Email the link to ${r.recipient.email}`, type: 'checkbox' }] : []} />)
    const answer = () => open(c => <FormDialog title="Record the client's answer" done="Answer recorded" onClose={c} initial={{ name: r.recipient.name }} submit={v => api.post(path + 'answer', v)} intro="Use this when they answered by phone, in person or on paper."
      fields={[{ name: 'answer', label: 'Answer', type: 'select', options: options(['accepted', 'changes_requested', 'declined']), required: true, half: true }, { name: 'channel', label: 'How they told you', type: 'select', options: options(['in_person', 'phone', 'email', 'whatsapp', 'signed_form']), required: true, half: true }, { name: 'name', label: 'Who answered', required: true }, { name: 'note', label: 'What they said', type: 'textarea', required: true, show: v => !!v.answer && v.answer !== 'accepted' }]} />)
    const invoice = () => open(c => <FormDialog title="Create an invoice" action="Create invoice" done="Invoice created" onClose={c} initial={{ percent: started ? left : r.deposit_percent ?? 100, invoice_date: today(), due_date: addDays(today(), 14) }} submit={v => api.post(path + 'invoice', v)} intro={`${kes(r.remaining)} before VAT is left to invoice, ${left}% of the quotation.`}
      fields={[{ name: 'percent', label: 'Percentage of the quotation', type: 'number', required: true, hint: 'For example 50 for a deposit.' }, { name: 'invoice_date', label: 'Invoice date', type: 'date', required: true, half: true }, { name: 'due_date', label: 'Due date', type: 'date', required: true, half: true }]} />)
    const buttons: [string, string, () => void, ('primary' | 'plain' | 'danger')?][] = [
      ['decide', 'Approve', () => act(() => api.post(path + 'decide', { decision: 'approved' }), 'Quotation approved'), 'primary'],
      ['decide', 'Send back', () => open(c => <FormDialog title="Send back for changes" action="Send back" done="Sent back" onClose={c} fields={[{ name: 'note', label: 'What to change', type: 'textarea', required: true }]} submit={v => api.post(path + 'decide', { decision: 'returned', ...v })} />)],
      ['submit', 'Submit for approval', () => act(() => api.post(path + 'submit'), 'Submitted for approval'), 'primary'],
      ['send', r.sent_at ? 'Send again' : 'Send to client', send, r.sent_at ? 'plain' : 'primary'], ['answer', 'Record answer', answer],
      ['engagement', 'Create engagement', () => act(() => api.post(path + 'engagement'), 'Engagement created'), 'primary'], ['invoice', 'Create invoice', invoice, 'primary'],
      ['edit', 'Edit', () => open(c => <QuotationForm row={r} onClose={c} onSaved={() => {}} />)],
      ['revise', 'Make a new version', () => open(c => <FormDialog title="Make a new version" action="Make new version" done="New version ready to edit" onClose={c} intro="This copies the quotation into a new draft. The version you have now closes at once, so the client can no longer accept it." fields={[]} submit={async () => onOpen((await api.post(path + 'revise')).id)} />)],
      ['withdraw', 'Withdraw', () => open(c => <FormDialog title={`Withdraw ${r.code}?`} action="Withdraw" done="Quotation withdrawn" onClose={c} intro="The client can no longer read or accept it. It stays on record." fields={[{ name: 'reason', label: 'Reason', required: true }]} submit={v => api.post(path + 'withdraw', v)} />), 'danger'],
    ]
    return <div className="space-y-6">
      <div className="flex flex-wrap items-center gap-2"><State r={r} />{r.version > 1 && <span className="text-soft">Version {r.version}</span>}<a className="link" href={`/api/quotations/${r.id}/pdf`}>Download PDF</a><div className="ml-auto flex flex-wrap justify-end gap-2">{buttons.filter(b => may(b[0])).map(([, name, run, kind]) => <Button key={name} small kind={kind} disabled={busy} onClick={run}>{name}</Button>)}</div></div>
      {r.replaced_by && <p className="rounded-md bg-page px-4 py-3">Replaced by <button className="link" onClick={() => onOpen(r.replaced_by.id)}>{r.replaced_by.code}</button>.</p>}
      {r.status === 'draft' && r.decision_note && <p className="rounded-md bg-[#fdf0d5] px-4 py-3 text-[#77500a]">Sent back by {r.decider?.name}: {r.decision_note}</p>}
      {r.status === 'pending_approval' && !may('decide') && <p className="rounded-md bg-page px-4 py-3 text-soft">Waiting for approval by someone who did not prepare it.</p>}
      {r.status === 'accepted' && !r.client_id && <p className="rounded-md bg-page px-4 py-3">Next, <Link className="link" to={'/leads?open=' + r.lead_id}>convert the lead to a client</Link>. Then you can create the engagement and invoice here.</p>}
      {r.answered_at && <div className="rounded-md bg-rose-pale px-4 py-3"><b>{label(r.status === 'replaced' || r.status === 'withdrawn' ? 'answered' : r.status)}</b> by {r.answered_by ?? 'the client'}, {dateTime(r.answered_at)}, {r.answer_channel === 'link' ? 'on the private link' : `${label(r.answer_channel).toLowerCase()}, recorded by ${r.recorder?.name ?? 'staff'}`}.{r.answer_note && <p className="mt-1 whitespace-pre-line">{r.answer_note}</p>}</div>}
      {r.url && <div className="flex flex-wrap items-center justify-between gap-3 rounded-md bg-page px-4 py-3"><span>{r.opened_at ? `Opened by the client ${dateTime(r.opened_at)}` : 'The client has not opened it yet'}<span className="block text-[13px] text-soft">{EMAIL[r.email_status]}</span></span><Button small onClick={copy}><Copy size={14} />Copy link</Button></div>}
      <Facts items={[['For', r.client ? <Link className="link" to={'/clients/' + r.client.id}>{r.client.name}</Link> : r.lead && <Link className="link" to={'/leads?open=' + r.lead.id}>{r.lead.business_name}</Link>], ['Contact', r.recipient.name], ['Service', r.service_category?.name], ['Valid until', date(r.valid_until)], ['Prepared by', r.preparer?.name], ['Approved by', r.decided_at && r.status !== 'draft' && r.decider ? `${r.decider.name}, ${date(r.decided_at)}` : null], ['Replaces', r.replaces && <button className="link" onClick={() => onOpen(r.replaces.id)}>{r.replaces.code}</button>],
        ['Engagement', r.engagement && <Link className="link" to={'/engagements?search=' + r.engagement.code}>{r.engagement.code}</Link>], ['Project', r.engagement?.project && <Link className="link" to={'/projects/' + r.engagement.project.id}>{r.engagement.project.name}</Link>], ['Withdrawn because', r.withdrawn_reason]].filter(x => x[1]) as [string, ReactNode][]} />
      {r.scope && <div><h3 className="mb-1 font-bold">What we will do</h3><p className="whitespace-pre-line">{r.scope}</p></div>}
      <Prices r={r} />
      {r.terms && <div><h3 className="mb-1 font-bold">Terms</h3><p className="whitespace-pre-line">{r.terms}</p></div>}
      {r.invoices.length > 0 && <div><h3 className="mb-2 font-bold">Invoices</h3><DataTable rows={r.invoices} cols={[{ head: 'Invoice', cell: i => <Link className="link" to={'/finance?open=' + i.id}>{i.code}</Link> }, { head: 'Date', cell: i => date(i.invoice_date) }, { head: 'Total', right: true, cell: i => kes(i.total) }, { head: 'Paid', right: true, hide: r.invoices[0].paid === undefined, cell: i => (i.voided_at ? 'Voided' : kes(i.paid)) }]} /></div>}
    </div> }}</Loaded>{dialog}</Dialog>
}

/** The price table, shared with the page the client sees. */
export function Prices({ r }: { r: Row }) {
  const line = (name: string, v: number, strong = false) => <><dt className={strong ? 'font-bold' : ''}>{name}</dt><dd className={strong ? 'font-bold' : ''}>{kes(v)}</dd></>
  return <div><div className="overflow-hidden rounded-md border border-line"><DataTable rows={r.items} cols={[{ head: 'Item', cell: i => i.description }, { head: 'Quantity', right: true, cell: i => i.quantity }, { head: 'Unit price', right: true, cell: i => kes(i.unit_price) }, { head: 'Amount', right: true, cell: i => kes(i.amount) }]} /></div>
    <dl className="mt-3 ml-auto grid max-w-xs grid-cols-2 gap-y-1.5 text-right tabular-nums">{r.discount > 0 && line('Discount', -r.discount)}{r.tax_rate > 0 && <>{line('Before VAT', r.net)}{line(`VAT at ${r.tax_rate}%`, r.tax)}</>}{line('Total', r.total, true)}{r.deposit_percent && line(`Deposit, ${r.deposit_percent}%`, Math.round(r.total * r.deposit_percent) / 100)}</dl></div>
}

/** New quotation, or a change to one. `start` fills in who it is for. */
export function QuotationForm({ row, start, onClose, onSaved }: { row?: Row; start?: { client_id?: number; lead_id?: number }; onClose: () => void; onSaved: (id: number) => void }) {
  const q = useQuery({ queryKey: ['quotations', 'options'], queryFn: () => api.get('quotations/options') })
  return <Dialog wide title={row ? 'Edit ' + row.code : 'New quotation'} onClose={onClose}><Loaded q={q}>{o => <Editor o={o} row={row} start={start} onClose={onClose} onSaved={onSaved} />}</Loaded></Dialog>
}

function Editor({ o, row, start, onClose, onSaved }: { o: Row; row?: Row; start?: { client_id?: number; lead_id?: number }; onClose: () => void; onSaved: (id: number) => void }) {
  const look = useLookups(), { act, busy } = useAct(), [errors, setErrors] = useState<Record<string, string[]>>({}), [items, setItems] = useState<Row[]>(row ? row.items.map((i: Row) => ({ description: i.description, quantity: String(i.quantity), unit_price: String(i.unit_price) })) : [blankItem])
  const pick = (target: string): Row => { const [kind, id] = target.split('-'), lead = kind === 'lead' && o.leads.find((l: Row) => l.id === +id), client = kind === 'client' && o.clients.find((c: Row) => c.id === +id)
    return { target, client_contact_id: client ? String(client.contacts[0]?.id ?? '') : '', ...(lead?.service_category_id ? { service_category_id: String(lead.service_category_id) } : {}) } }
  const [v, setV] = useState<Row>(() => row ? { target: row.client_id ? 'client-' + row.client_id : 'lead-' + row.lead_id, ...Object.fromEntries(['client_contact_id', 'service_category_id', 'title', 'scope', 'terms', 'valid_until', 'tax_rate', 'deposit_percent'].map(k => [k, String(row[k] ?? '')])), discount: row.discount ? String(row.discount) : '' }
    : { service_category_id: '', title: '', scope: '', terms: o.terms ?? '', valid_until: addDays(today(), 30), tax_rate: '16', discount: '', deposit_percent: '50', ...pick(start?.client_id ? 'client-' + start.client_id : start?.lead_id ? 'lead-' + start.lead_id : '') })
  const [kind, id] = v.target.split('-'), client = kind === 'client' && o.clients.find((c: Row) => c.id === +id), set = (k: string) => (e: any) => setV({ ...v, [k]: e.target.value })
  const sub = itemTotal(items), net = Math.round((sub - Number(v.discount || 0)) * 100) / 100, tax = Math.round(net * Number(v.tax_rate || 0)) / 100
  const save = async (e: FormEvent) => { e.preventDefault(); setErrors({})
    const { target: _, ...rest } = v, body = { ...Object.fromEntries(Object.entries(rest).map(([k, x]) => [k, x === '' ? null : x])), items, ...(row ? {} : { [kind + '_id']: +id }) }
    const saved = await act(async () => { try { return await (row ? api.put('quotations/' + row.id, body) : api.post('quotations', body)) } catch (x) { setErrors((x as ApiError).errors ?? {}); throw x } }, 'Quotation saved')
    if (saved) { onClose(); onSaved(saved.id) } }
  const wrap = (name: string, text: string, el: ReactNode, full = false) => <label className={`block font-semibold ${full ? 'sm:col-span-2' : ''}`}>{text}<div className="mt-1.5 font-normal">{el}</div>{errors[name] && <p className="mt-1 text-[13px] text-[#a3262f]">{errors[name][0]}</p>}</label>
  const other = Object.keys(errors).find(k => k === 'form' || k.startsWith('items') || k.endsWith('_id'))
  return <form onSubmit={save} className="space-y-5">
    {row && row.status !== 'draft' && <p className="rounded-md bg-[#fdf0d5] px-3 py-2 text-[#77500a]">Saving a change returns this quotation to draft. It then needs approval again.</p>}
    <div className="grid gap-4 sm:grid-cols-2">
      {row ? <div className="font-semibold">For<p className="mt-1.5 font-normal">{row.business}</p></div> : wrap('client_id', 'For', <select required className="input" value={v.target} onChange={e => setV({ ...v, ...pick(e.target.value) })}><option value="">Choose…</option><optgroup label="Enquiries">{o.leads.map((l: Row) => <option key={l.id} value={'lead-' + l.id}>{l.business_name}, {l.contact_name}</option>)}</optgroup><optgroup label="Clients">{o.clients.map((c: Row) => <option key={c.id} value={'client-' + c.id}>{c.name}</option>)}</optgroup></select>)}
      {client ? wrap('client_contact_id', 'Contact person', <select required className="input" value={v.client_contact_id} onChange={set('client_contact_id')}><option value="">Choose…</option>{client.contacts.map((c: Row) => <option key={c.id} value={c.id}>{c.name}{c.email ? '' : ' (no email)'}</option>)}</select>) : <div className="max-sm:hidden" />}
      {wrap('title', 'Title', <input required maxLength={255} className="input" value={v.title} onChange={set('title')} />)}{wrap('service_category_id', 'Service', <select required className="input" value={v.service_category_id} onChange={set('service_category_id')}><option value="">Choose…</option>{byId(look.service_categories).map(s => <option key={s.value} value={s.value}>{s.label}</option>)}</select>)}
      {wrap('scope', 'What we will do (optional)', <textarea rows={4} className="input" value={v.scope} onChange={set('scope')} />, true)}</div>
    <Items items={items} onChange={setItems} />
    <div className="grid gap-4 sm:grid-cols-4">{wrap('discount', 'Discount (KES)', <input type="number" min="0" step="0.01" className="input" value={v.discount} onChange={set('discount')} />)}{wrap('tax_rate', 'VAT (%)', <input required type="number" min="0" max="100" step="0.01" className="input" value={v.tax_rate} onChange={set('tax_rate')} />)}{wrap('deposit_percent', 'Deposit (%)', <input type="number" min="0.01" max="100" step="0.01" className="input" value={v.deposit_percent} onChange={set('deposit_percent')} />)}{wrap('valid_until', 'Valid until', <input required type="date" min={today()} className="input" value={v.valid_until} onChange={set('valid_until')} />)}</div>
    {wrap('terms', 'Terms (optional)', <textarea rows={4} className="input" value={v.terms} onChange={set('terms')} />)}
    <p className="text-right tabular-nums">Before VAT {kes(net)}, VAT {kes(tax)}, <b>total {kes(net + tax)}</b></p>
    {other && <p role="alert" className="rounded-md bg-[#fbe6e6] px-3 py-2 font-medium text-[#8f2329]">{errors[other][0]}</p>}
    <div className="flex justify-end gap-2"><Button onClick={onClose}>Cancel</Button><Button kind="primary" type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save quotation'}</Button></div></form>
}

/** The quotations of one client or enquiry, for their own pages. */
export function QuotationList({ rows }: { rows: Row[] }) {
  return <DataTable rows={rows} empty="No quotations yet." cols={[{ head: 'Quotation', cell: r => <><Link className="link" to={'/quotations?open=' + r.id}>{r.title}</Link><div className="text-[13px] text-soft">{r.code}</div></> }, { head: 'Status', cell: r => <State r={r} /> }, { head: 'Valid until', cell: r => date(r.valid_until) }, { head: 'Total', right: true, cell: r => kes(r.total) }]} />
}
