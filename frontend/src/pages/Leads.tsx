import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link, useNavigate } from 'react-router-dom'
import { Banknote, Plus, Target, Trophy, Users } from 'lucide-react'
import { api, query, type Row } from '../lib/api'
import { Board, Calendar } from '../lib/board'
import { Consents } from '../lib/consent'
import { byId, date, dateTime, isPast, kes, kesShort, label, LISTS, today } from '../lib/format'
import { Pipeline } from '../lib/pipeline'
import { useLookups, useSession } from '../lib/session'
import { QuotationForm, QuotationList } from './Quotations'
import { Avatar, Badge, Bar, Button, DataTable, Dialog, Empty, Facts, FilterBar, FormDialog, ListPanel, Loaded, NewButton, Page, Panel, Segments, StatCard, Timeline, useAct, useDialog, useFilters, type Field } from '../lib/ui'

export default function Leads() {
  const { can } = useSession(), look = useLookups(), { values, update } = useFilters(), { open, dialog } = useDialog(), { act } = useAct(), nav = useNavigate()
  const view = values.view ?? 'pipeline', manage = can('leads.manage')
  const fields: Field[] = [
    { name: 'business_name', label: 'Business name', required: true, half: true }, { name: 'business_category', label: 'Business type', type: 'select', options: LISTS.clientCategory, half: true },
    { name: 'contact_name', label: 'Contact person', required: true, half: true }, { name: 'phone', label: 'Phone', type: 'tel', half: true, hint: 'Give a phone number or an email.' },
    { name: 'email', label: 'Email', type: 'email', half: true }, { name: 'county', label: 'County', type: 'select', options: LISTS.county, half: true },
    { name: 'source', label: 'Where they heard about us', type: 'select', options: LISTS.source, required: true, half: true }, { name: 'service_category_id', label: 'Service of interest', type: 'select', options: byId(look.service_categories), half: true },
    { name: 'estimated_value', label: 'Estimated value (KES)', type: 'number', half: true }, { name: 'next_follow_up', label: 'Next follow-up', type: 'date', half: true },
    { name: 'assigned_to', label: 'Assigned to', type: 'select', options: byId(look.staff), half: true }, { name: 'enquiry', label: 'What they need', type: 'textarea' }]
  const edit = (r?: Row) => open(c => <FormDialog wide title={r ? 'Edit lead' : 'New lead'} fields={fields} initial={r} onClose={c} done="Lead saved" submit={v => (r ? api.put('leads/' + r.id, v) : api.post('leads', v))} />)
  const convert = (r: Row) => open(c => <FormDialog title={`Convert ${r.business_name} to a client`} action="Convert" done="Lead converted to a client" onClose={c} intro="This creates the client record and starts the onboarding checklist."
    initial={{ category: r.business_category, create_engagement: true, service_category_id: r.service_category_id, contract_value: r.estimated_value }}
    fields={[{ name: 'category', label: 'Client category', type: 'select', options: LISTS.clientCategory, required: true }, { name: 'service_category_id', label: 'Service', type: 'select', options: byId(look.service_categories), required: true },
      { name: 'create_engagement', label: 'Also draft an engagement', type: 'checkbox' }, { name: 'engagement_title', label: 'Engagement title', required: true, show: v => v.create_engagement }, { name: 'contract_value', label: 'Contract value (KES)', type: 'number', show: v => v.create_engagement }]}
    submit={async v => { const client = await api.post(`leads/${r.id}/convert`, v); nav('/clients/' + client.id) }} />)
  const move = (r: Row, to: string) => {
    if (!manage) return
    if (to === 'won') return convert(r)
    if (to === 'lost') return open(c => <FormDialog title={`Mark ${r.business_name} as lost`} action="Mark as lost" done="Lead closed" onClose={c} fields={[{ name: 'lost_reason', label: 'Reason', required: true }]} submit={v => api.patch(`leads/${r.id}/stage`, { stage: 'lost', ...v })} />)
    act(() => api.patch(`leads/${r.id}/stage`, { stage: to }), `Moved to ${label(to).toLowerCase()}`)
  }
  const { view: _v, open: opened, new: _n, ...rest } = values
  const board = useQuery({ queryKey: ['leads', 'board', rest], enabled: view === 'board', queryFn: () => api.get('leads?' + query({ ...rest, per_page: 200 })), placeholderData: (p: any) => p })
  const m = today().slice(0, 7), [range, setRange] = useState([m + '-01', new Date(Date.UTC(+m.slice(0, 4), +m.slice(5), 0)).toISOString().slice(0, 10)])
  const cal = useQuery({ queryKey: ['consultations', range], enabled: view === 'calendar', queryFn: () => api.get(`consultations?from=${range[0]}&to=${range[1]}`) })
  return <Page title="Leads and enquiries" intro="Follow each enquiry from first contact to a signed client." actions={<><div className="lg:hidden"><Segments label="View" value={view} onChange={v => update({ view: v })} items={[['pipeline', 'Pipeline'], ['board', 'Board'], ['list', 'List'], ['calendar', 'Visits']]} /></div>{manage && <NewButton onClick={() => edit()}><Plus size={16} />New lead</NewButton>}</>}>
    {view === 'pipeline' && <Overview />}
    {['board', 'list'].includes(view) && <FilterBar search="Search leads" filters={[{ name: 'source', label: 'Source', options: LISTS.source }, { name: 'assigned_to', label: 'Assigned to', options: byId(look.staff) }, ...(view === 'list' ? [{ name: 'stage', label: 'Stage', options: LISTS.stage }] : []), { name: 'follow_up_due', label: 'Follow-ups', options: [{ value: '1', label: 'Due now' }] }]} />}
    {view === 'board' && <Loaded q={board}>{d => <><Board rows={d.data} columns={LISTS.stage} field="stage" onMove={move} locked={r => !manage || r.stage === 'won'} card={r => <><button className="text-left font-semibold hover:underline" onClick={() => update({ open: r.id })}>{r.business_name}</button><div className="text-[13px] text-soft">{r.contact_name}</div>{r.estimated_value != null && <div className="mt-1 font-medium">{kes(r.estimated_value)}</div>}{r.next_follow_up && <div className={`text-[13px] ${isPast(r.next_follow_up) ? 'font-semibold text-[#8f2329]' : 'text-soft'}`}>Follow up {date(r.next_follow_up)}</div>}{r.lost_reason && <div className="text-[13px] text-soft">{r.lost_reason}</div>}</>} />{d.total > d.data.length && <p className="text-soft">Showing the latest {d.data.length} of {d.total} leads. Use the filters or the list view to find others.</p>}</>}</Loaded>}
    {view === 'list' && <ListPanel path="leads" extra={{ open: '' }} empty="No leads yet. Add the first enquiry." cols={[
      { head: 'Lead', cell: r => <><button className="link text-left" onClick={() => update({ open: r.id })}>{r.business_name}</button><div className="text-[13px] text-soft">{r.code}, {r.contact_name}</div></> }, { head: 'Stage', cell: r => <Badge value={r.stage} /> }, { head: 'Source', cell: r => label(r.source) },
      { head: 'Service', cell: r => r.service_category?.name ?? 'Not set' }, { head: 'Assigned to', cell: r => r.assignee?.name ?? 'Nobody' }, { head: 'Follow-up', cell: r => date(r.next_follow_up) }, { head: 'Value', right: true, cell: r => (r.estimated_value != null ? kes(r.estimated_value) : '') }]} />}
    {view === 'calendar' && <Loaded q={cal}>{d => <Calendar onMonth={(a, b) => setRange([a, b])} events={d.map((x: Row) => ({ key: x.id, date: new Date(x.scheduled_at).toLocaleDateString('en-CA', { timeZone: 'Africa/Nairobi' }), node: <>{new Date(x.scheduled_at).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Nairobi' })} {x.lead ? <button className="text-left underline" onClick={() => update({ open: x.lead.id })}>{x.lead.business_name}</button> : x.client?.name}</> }))} />}</Loaded>}
    {opened && <LeadDialog id={opened} onClose={() => update({ open: '' })} onEdit={edit} onConvert={convert} manage={manage} />}
    {dialog}
  </Page>
}

function Overview() {
  const q = useQuery({ queryKey: ['leads', 'overview'], queryFn: () => api.get('leads/overview') })
  const name = (l: Row) => <Link className="flex items-center gap-2.5 font-medium max-sm:justify-start hover:underline" to={`/leads?open=${l.id}`}><Avatar name={l.business_name} className="size-7 text-[10px]" />{l.business_name}</Link>
  return <Loaded q={q}>{d => { const k = d.kpis; return <div className="space-y-5">
    <div className="grid gap-4 sm:grid-cols-2 2xl:grid-cols-4">
      <StatCard icon={Banknote} tone="rose" name="Open pipeline value" value={kes(k.value)} note="Estimated, not yet won" />
      <StatCard icon={Users} tone="navy" name="Open leads" value={k.open} note={k.follow_ups_due ? `${k.follow_ups_due} to follow up now` : 'No follow-ups due'} to="/leads?view=list&follow_up_due=1" />
      <StatCard icon={Target} tone="blue" name="Win rate" value={k.win_rate != null ? `${k.win_rate}%` : 'None closed'} note={`${k.closed} closed in 12 months`} />
      <StatCard icon={Trophy} tone="pale" name="Average won lead" value={k.average_won ? kesShort(k.average_won) : 'No values yet'} note="Where a value was recorded" />
    </div>
    <Pipeline stages={d.pipeline} action={<Link className="link" to="/leads?view=board">Open board</Link>} />
    <div className="grid gap-5 xl:grid-cols-2">
      <Panel title="Pipeline by owner" flush><DataTable rows={d.owners.map((o: Row) => ({ ...o, id: o.id ?? 0 }))} cols={[{ head: 'Name', cell: o => <span className="flex items-center gap-2.5 font-medium"><Avatar name={o.name} className="size-7 text-[10px]" />{o.name}</span> }, { head: 'Open', right: true, cell: o => o.open }, { head: 'Value', right: true, cell: o => kes(o.value) }, { head: 'Win rate', cell: o => (o.won + o.lost ? <div className="w-32"><Bar value={Math.round((100 * o.won) / (o.won + o.lost))} /></div> : <span className="text-soft">None closed</span>) }]} /></Panel>
      <Panel title="Quiet for a week or more" flush><DataTable rows={d.quiet} empty="Every open lead has had activity this week." cols={[{ head: 'Lead', cell: name }, { head: 'Value', right: true, cell: l => (l.estimated_value != null ? kes(l.estimated_value) : '') }, { head: 'Stage', cell: l => <Badge value={l.stage} /> }, { head: 'Quiet for', cell: l => <span className="font-medium text-[#8f2329]">{l.idle_days} days</span> }]} /></Panel>
      <Panel title="Follow-ups this week" action={<Link className="link" to="/leads?view=list&follow_up_due=1">View due</Link>}>{d.follow_ups.length ? <ul className="divide-y divide-line">{d.follow_ups.map((l: Row) => { const late = isPast(l.next_follow_up); return <li key={l.id} className="flex items-center gap-3 py-2.5"><Avatar name={l.business_name} /><div className="min-w-0 flex-1"><Link className="font-medium hover:underline" to={`/leads?open=${l.id}`}>{l.business_name}</Link><div className="text-[13px] text-soft">{l.contact_name}, {label(l.stage).toLowerCase()}</div></div><span className={`text-right text-[13px] ${late ? 'font-semibold text-[#8f2329]' : 'text-soft'}`}>{late ? 'Overdue since ' : ''}{date(l.next_follow_up)}</span></li> })}</ul> : <Empty>No follow-ups this week.</Empty>}</Panel>
      <Panel title="Recent lead activity"><Timeline items={d.activity.map((a: Row) => ({ id: a.id, title: a.action === 'deleted' ? a.description : <Link className="hover:underline" to={`/leads?open=${a.subject_id}`}>{a.description}</Link>, meta: `${a.user?.name ?? 'System'}, ${dateTime(a.created_at)}` }))} /></Panel>
    </div></div> }}</Loaded>
}

function ReferredBy({ lead, onClose }: { lead: Row; onClose: () => void }) {
  const q = useQuery({ queryKey: ['referrers', 'options'], queryFn: () => api.get('referrers/options') })
  return <FormDialog title={`Who referred ${lead.business_name}?`} action="Save" done="Referral recorded" onClose={onClose} intro="Add people under Client retention first. The reward rate is fixed today and cannot be changed for this referral." submit={v => api.post(`leads/${lead.id}/referrer`, v)} fields={[{ name: 'referrer_id', label: 'Referrer', type: 'select', required: true, options: (q.data ?? []).map((r: Row) => ({ value: String(r.id), label: `${r.name}, ${LISTS.referrerType.find(t => t.value === r.type)?.label.toLowerCase()}` })) }]} />
}

function LeadDialog({ id, onClose, onEdit, onConvert, manage }: { id: string; onClose: () => void; onEdit: (r: Row) => void; onConvert: (r: Row) => void; manage: boolean }) {
  const q = useQuery({ queryKey: ['lead', id], queryFn: () => api.get('leads/' + id) }), { open, dialog } = useDialog(), look = useLookups(), { act, busy } = useAct(), { can } = useSession(), nav = useNavigate()
  return <Dialog wide title={q.data?.business_name ?? 'Lead'} onClose={onClose}><Loaded q={q}>{l => { const openLead = !['won', 'lost'].includes(l.stage); return <div className="space-y-6">
    <div className="flex flex-wrap items-center gap-2"><Badge value={l.stage} /><span className="text-soft">{l.code}</span>{l.client && <Link className="link" to={'/clients/' + l.client.id}>Open client record</Link>}
      {manage && !l.erased_at && <div className="ml-auto flex flex-wrap gap-2"><Button small onClick={() => onEdit(l)}>Edit</Button><Button small onClick={() => open(c => <FormDialog title="Log a contact" done="Contact logged" onClose={c} initial={{ type: 'call', next_follow_up: l.next_follow_up }} submit={v => api.post(`leads/${id}/interactions`, v)} fields={[{ name: 'type', label: 'Type', type: 'select', options: LISTS.interaction, required: true, half: true }, { name: 'next_follow_up', label: 'Next follow-up', type: 'date', half: true }, { name: 'body', label: 'What happened', type: 'textarea', required: true }]} />)}>Log contact</Button>
        {openLead && <><Button small onClick={() => open(c => <FormDialog title="Schedule a consultation" done="Consultation scheduled" onClose={c} submit={v => api.post(`leads/${id}/consultations`, v)} fields={[{ name: 'scheduled_at', label: 'Date and time', type: 'datetime-local', required: true, half: true }, { name: 'channel', label: 'Channel', type: 'select', options: LISTS.channel, required: true, half: true }, { name: 'host_id', label: 'Hosted by', type: 'select', options: byId(look.staff), required: true, half: true }, { name: 'location', label: 'Place or link', half: true }]} />)}>Schedule consultation</Button><Button small kind="primary" onClick={() => onConvert(l)}>Convert to client</Button></>}</div>}</div>
    <Facts items={[['Contact', l.contact_name], ['Phone', l.phone], ['Email', l.email], ['County', l.county], ['Source', label(l.source)], ['Referred by', l.referred_by ? `, % reward` : openLead && can('loyalty.manage') && !l.erased_at ? <Button small onClick={() => open(c => <ReferredBy lead={l} onClose={c} />)}>Choose referrer</Button> : null], ['Service', l.service_category?.name], ['Estimated value', l.estimated_value != null && kes(l.estimated_value)], ['Assigned to', l.assignee?.name], ['Next follow-up', l.next_follow_up && date(l.next_follow_up)], ['Lost because', l.lost_reason], ['What they need', l.enquiry]]} />
    {l.consultations.length > 0 && <div><h3 className="mb-2 font-bold">Consultations</h3><ul className="divide-y divide-line">{l.consultations.map((x: Row) => <li key={x.id} className="flex flex-wrap items-center gap-3 py-2.5"><span className="font-medium">{dateTime(x.scheduled_at)}</span><span className="text-soft">{label(x.channel)}, {x.host?.name}</span><Badge value={x.status} />{x.outcome && <span className="w-full text-soft">{x.outcome}</span>}
      {manage && x.status === 'scheduled' && <span className="ml-auto flex gap-2"><Button small onClick={() => open(c => <FormDialog title="Complete consultation" done="Consultation completed" onClose={c} fields={[{ name: 'outcome', label: 'Outcome', type: 'textarea', required: true }]} submit={v => api.patch('consultations/' + x.id, { status: 'completed', ...v })} />)}>Complete</Button><Button small disabled={busy} onClick={() => act(() => api.patch('consultations/' + x.id, { status: 'no_show' }), 'Marked as a no-show')}>No show</Button></span>}</li>)}</ul></div>}
    {l.quotations && (l.quotations.length > 0 || (openLead && can('quotations.manage'))) && <div><div className="mb-2 flex items-center justify-between"><h3 className="font-bold">Quotations</h3>{openLead && !l.erased_at && can('quotations.manage') && <Button small onClick={() => open(c => <QuotationForm start={{ lead_id: l.id }} onClose={c} onSaved={x => nav('/quotations?open=' + x)} />)}>New quotation</Button>}</div><QuotationList rows={l.quotations} /></div>}
    <div><h3 className="mb-2 font-bold">Privacy and consent</h3><Consents type="lead" id={l.id} erased={!!l.erased_at} /></div>
    <div><h3 className="mb-2 font-bold">Contact history</h3><Timeline items={l.interactions.map((i: Row) => ({ id: i.id, title: label(i.type), body: i.body, meta: `${i.user?.name ?? 'Staff'}, ${dateTime(i.created_at)}` }))} /></div>
  </div> }}</Loaded>{dialog}</Dialog>
}
