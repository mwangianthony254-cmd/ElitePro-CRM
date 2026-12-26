import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { TriangleAlert } from 'lucide-react'
import { api, type Row } from './api'
import { byId, kes, LISTS, localInput, nameOf, options, today } from './format'
import { Badge, FormDialog, Loaded, Panel, useToast, type Field } from './ui'

export const VisitBadge = ({ value }: { value: string }) => <Badge value={value} text={nameOf(LISTS.visitStatus, value)} />

const FLAGS: Record<string, string> = { late: 'Started late', short: 'Left early', outside: 'Away from the business', no_location: 'No location shared', unconfirmed: 'Client had not confirmed', manual: 'Entered by staff' }
export const Flags = ({ items }: { items: string[] }) => <>{items.map(f => <span key={f} className="inline-flex items-center gap-1 rounded bg-[#fdf0d5] px-2 py-0.5 text-xs font-semibold whitespace-nowrap text-[#77500a]"><TriangleAlert size={12} aria-hidden />{FLAGS[f]}</span>)}</>

const LENGTHS = [30, 60, 90, 120, 180, 240, 300, 360, 480].map(m => ({ value: String(m), label: m < 60 ? m + ' minutes' : m === 60 ? '1 hour' : m / 60 + ' hours' }))
const KIND: Record<string, string> = { management_visit: 'management visit', virtual_meeting: 'online meeting', coaching: 'coaching session', training: 'training session' }

/** Plans a new visit, or changes one. */
export function PlanDialog({ visit, initial, onClose, onSaved }: { visit?: Row; initial?: Row; onClose: () => void; onSaved?: (v: Row) => void }) {
  const q = useQuery({ queryKey: ['visits', 'options'], queryFn: () => api.get('visits/options') }), cats = useQuery({ queryKey: ['lookups'], queryFn: () => api.get('lookups'), staleTime: 60_000 }).data?.service_categories, toast = useToast()
  if (!q.data) return null
  const d = q.data, src = visit ?? initial, mins = src?.starts_at && src?.ends_at ? String(Math.round((+new Date(src.ends_at) - +new Date(src.starts_at)) / 60000)) : '120'
  // Keep whoever and whatever is already chosen, even if they can no longer be picked for new visits.
  const keep = (list: Row[], x?: Row | null) => byId(x && !list.some(i => i.id === x.id) ? [x as any, ...list] : list as any)
  const fields: Field[] = [
    { name: 'client_id', label: 'Client', type: 'select', options: keep(d.clients, src?.client), required: true, half: true }, { name: 'consultant_id', label: 'Consultant', type: 'select', options: keep(d.consultants, src?.consultant), required: true, half: true },
    { name: 'title', label: 'Topic or purpose', required: true, hint: 'The client and the consultant both see this.' },
    { name: 'starts_at', label: 'Starts', type: 'datetime-local', required: true, half: true }, { name: 'duration', label: 'How long', type: 'select', options: LENGTHS.some(l => l.value === mins) ? LENGTHS : [...LENGTHS, { value: mins, label: mins + ' minutes' }], required: true, half: true },
    { name: 'mode', label: 'Where', type: 'select', options: [{ value: 'on_site', label: 'At the business' }, { value: 'remote', label: 'Online or by phone' }], required: true, half: true }, { name: 'service_category_id', label: 'Service', type: 'select', options: byId(cats), half: true },
    { name: 'details', label: 'What it covers', type: 'textarea', rows: 2, hint: 'Shown to the client.' }, { name: 'expected', label: 'What the client will get', type: 'textarea', rows: 2, half: true }, { name: 'resources', label: 'What is needed', type: 'textarea', rows: 2, half: true },
    { name: 'project_id', label: 'Project', type: 'select', half: true, options: v => keep(d.projects.filter((p: Row) => String(p.client_id) === v.client_id), src?.project && String(src.client_id) === v.client_id ? src.project : null) },
    { name: 'package_item_id', label: 'Counts towards', type: 'select', half: true, options: v => d.items.filter((i: Row) => String(i.client_id) === v.client_id).map((i: Row) => ({ value: String(i.id), label: `${i.name}: ${KIND[i.kind]}` })) },
    { name: 'work_value', label: 'Value of the work, before VAT (KES)', type: 'number', half: true, hint: 'What the client pays for it. The consultant does not see this.' }, { name: 'consultant_fee', label: 'Consultant fee (KES)', type: 'number', half: true, hint: 'Leave empty to work it out from their pay agreement. Never shown to the client.' }, { name: 'report_due_at', label: 'Report due', type: 'datetime-local', half: true, hint: 'Empty means 24 hours after the end.' },
  ]
  const live = visit && visit.status !== 'draft'
  return <FormDialog wide title={visit ? 'Change the visit' : 'Plan a visit'} action={visit ? 'Save' : 'Save as draft'} done={visit ? 'Visit saved' : 'Draft saved. Publish it to tell the client and consultant.'} onClose={onClose} fields={fields}
    intro={live ? 'A new time, consultant, place or topic is sent to the client to confirm again.' : undefined}
    initial={{ mode: 'on_site', ...src, duration: mins, starts_at: visit || initial?.starts_at ? localInput(src!.starts_at) : '', report_due_at: visit ? localInput(visit.report_due_at) : '' }}
    submit={async v => { const saved = await api[visit ? 'put' : 'post'](visit ? 'visits/' + visit.id : 'visits', v); const c = d.clients.find((x: Row) => x.id === saved.client_id); if (c && !c.mapped && saved.mode === 'on_site') toast(`Saved. ${c.name} has no map location, so check-in cannot be compared with it.`); onSaved?.(saved) }} />
}

/** One consultant's month. Pay appears only for those allowed to see it. */
export function MonthFigures({ consultant }: { consultant?: number }) {
  const [month, setMonth] = useState(today().slice(0, 7)), q = useQuery({ queryKey: ['visits', 'performance', consultant, month], queryFn: () => api.get(`visits/performance?month=${month}${consultant ? '&consultant_id=' + consultant : ''}`), placeholderData: (p: any) => p })
  return <Panel title="Visits this month" action={<input type="month" aria-label="Month" className="input h-9 w-auto" value={month} max="2099-12" onChange={e => e.target.value && setMonth(e.target.value)} />}><Loaded q={q}>{p => <dl className="grid grid-cols-2 gap-x-6 gap-y-4 md:grid-cols-4">{([['Assigned', String(p.assigned)], ['Completed', String(p.completed)], ['Still to do', String(p.outstanding)], ['Missed', String(p.missed)], ['Approved by clients', String(p.client_approved)], ['Waiting for approval', String(p.pending_approval)], ['Started late', String(p.late)], ['Hours on site or online', String(p.hours)],
    ['Client rating', p.rating != null ? `${p.rating} out of 5, from ${p.ratings}` : 'No ratings yet'], ...(p.fees_validated != null ? [['Fees validated', kes(p.fees_validated)], ['Fees not validated yet', kes(p.fees_waiting)]] : [])] as [string, string][]).map(([k, x]) => <div key={k}><dt className="text-[13px] text-soft">{k}</dt><dd className="mt-0.5 font-semibold">{x}</dd></div>)}</dl>}</Loaded></Panel>
}

export const RATINGS = options(['5', '4', '3', '2', '1']).map((o, i) => ({ ...o, label: ['5, excellent', '4, good', '3, acceptable', '2, poor', '1, very poor'][i] }))
export const DECISIONS = [{ value: 'approved', label: 'Approve all of the work' }, { value: 'partial', label: 'Approve only part of it' }, { value: 'rejected', label: 'Do not accept it' }]
