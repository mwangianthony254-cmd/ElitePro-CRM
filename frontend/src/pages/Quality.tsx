import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Plus } from 'lucide-react'
import { api, type Row } from '../lib/api'
import { byId, dateTime, label, LISTS } from '../lib/format'
import { useLookups, useSession } from '../lib/session'
import { Badge, DataTable, Dialog, FilterBar, FormDialog, ListPanel, Loaded, NewButton, Page, Segments, useDialog, useFilters } from '../lib/ui'

export default function Quality() {
  const { values, update } = useFilters(), people = values.tab === 'consultants', look = useLookups(), { open, dialog } = useDialog()
  const clients = useQuery({ queryKey: ['clients', 'choices'], queryFn: () => api.get('clients?per_page=200') })
  const add = () => open(c => <FormDialog title="Record a complaint or incident" action="Save" done="Complaint recorded" onClose={() => { c(); update({ client: '', visit: '' }) }} initial={{ client_id: values.client, severity: 'medium' }} submit={v => api.post('complaints', { ...v, visit_id: values.visit && String(v.client_id) === values.client ? +values.visit : null })}
    fields={[{ name: 'client_id', label: 'Client', type: 'select', options: byId(clients.data?.data), required: true }, { name: 'kind', label: 'About', type: 'select', options: LISTS.complaintKind, required: true, half: true }, { name: 'severity', label: 'How serious', type: 'select', options: LISTS.severity, required: true, half: true, hint: 'High: resolve in 1 day. Medium: 3 days. Low: 7 days.' }, { name: 'details', label: 'What happened', type: 'textarea', required: true, rows: 4 }, { name: 'assigned_to', label: 'Who will handle it', type: 'select', options: byId(look.staff) }]} />)
  return <Page title={people ? 'Consultant quality' : 'Complaints'} intro={people ? 'The last 90 days for each active consultant.' : 'Management is told when a complaint is not resolved in time.'} actions={<><div className="lg:hidden"><Segments label="View" value={people ? 'consultants' : 'complaints'} onChange={v => update({ tab: v })} items={[['complaints', 'Complaints'], ['consultants', 'Consultants']]} /></div>{!people && <NewButton onClick={add}><Plus size={16} />Record a complaint</NewButton>}</>}>
    {people ? <Consultants /> : <><FilterBar search="Search the details or code" filters={[{ name: 'status', label: 'Status', options: [{ value: 'unresolved', label: 'Not resolved' }, ...LISTS.complaintStatus] }, { name: 'kind', label: 'About', options: LISTS.complaintKind }]} />
      <ListPanel path="complaints" empty="No complaints. When a client raises one, it appears here." cols={[{ head: 'Complaint', cell: r => <><button className="link text-left" onClick={() => update({ open: r.id })}>{label(r.kind)}</button><div className="line-clamp-2 max-w-80 text-[13px] text-soft">{r.details}</div></> }, { head: 'Client', cell: r => r.client.name }, { head: 'Consultant', cell: r => r.consultant?.name ?? '' }, { head: 'Serious', cell: r => <Badge value={r.severity} /> }, { head: 'Handled by', cell: r => r.assignee?.name ?? 'Nobody yet' },
        { head: 'Resolve by', cell: r => r.status === 'resolved' ? '' : <span className={new Date(r.due_at) < new Date() ? 'font-semibold text-[#8f2329]' : ''}>{dateTime(r.due_at)}</span> }, { head: 'Status', cell: r => <Badge value={r.status} /> }]} /></>}
    {values.open && <Complaint id={values.open} staff={byId(look.staff)} onClose={() => update({ open: '' })} />}{dialog}</Page>
}

function Complaint({ id, staff, onClose }: { id: string; staff: { value: string; label: string }[]; onClose: () => void }) {
  const q = useQuery({ queryKey: ['complaints', 'one', id], queryFn: () => api.get('complaints/' + id) }), c = q.data as Row | undefined
  if (!c) return <Dialog title="Complaint" onClose={onClose}><Loaded q={q}>{() => null}</Loaded></Dialog>
  return <FormDialog wide title={`${c.code}: ${label(c.kind)}`} done="Complaint saved" onClose={onClose} initial={c} submit={v => api.put('complaints/' + id, v)}
    intro={<div className="text-ink"><p className="text-base whitespace-pre-line">{c.details}</p><p className="mt-2 text-soft">{c.contact?.name ? `${c.contact.name}, ` : ''}<Link className="link" to={'/clients/' + c.client.id}>{c.client.name}</Link>, {dateTime(c.created_at)}. {c.recorder ? `Recorded by ${c.recorder.name}.` : 'Sent through their private link.'}{c.visit && <> About <Link className="link" to={'/visits/' + c.visit.id}>{c.visit.title}</Link>.</>}{c.escalated_at && ` Management was told on ${dateTime(c.escalated_at)}.`}</p></div>}
    fields={[{ name: 'status', label: 'Status', type: 'select', options: LISTS.complaintStatus, required: true, half: true }, { name: 'assigned_to', label: 'Who handles it', type: 'select', options: staff, half: true }, { name: 'kind', label: 'About', type: 'select', options: LISTS.complaintKind, required: true, half: true }, { name: 'severity', label: 'How serious', type: 'select', options: LISTS.severity, required: true, half: true }, { name: 'corrective_action', label: 'What will be put right', type: 'textarea' }, { name: 'follow_up_on', label: 'Follow up on', type: 'date', half: true }, { name: 'resolution', label: 'How it was resolved', type: 'textarea', required: true, show: v => v.status === 'resolved' }]} />
}

function Consultants() {
  const { can } = useSession(), q = useQuery({ queryKey: ['quality'], queryFn: () => api.get('quality/consultants') })
  return <div className="panel"><Loaded q={q}>{rows => <DataTable rows={rows} empty="No active consultants." cols={[{ head: 'Consultant', cell: r => <>{can('consultants.view') ? <Link className="link" to={'/consultants/' + r.id}>{r.name}</Link> : r.name}<div className="text-[13px] text-soft">{r.title}</div></> }, { head: 'Visits done', right: true, cell: r => r.visits }, { head: 'Client rating', right: true, cell: r => (r.rating != null ? `${r.rating} from ${r.ratings}` : 'None yet') }, { head: 'Low ratings', right: true, cell: r => <Bad n={r.low_ratings} /> }, { head: 'Started late', right: true, cell: r => <Bad n={r.late} /> }, { head: 'Missed', right: true, cell: r => <Bad n={r.missed} /> }, { head: 'Complaints', right: true, cell: r => <Bad n={r.complaints} /> },
    { head: 'Standing', cell: r => r.low_ratings > 1 || r.missed > 1 || r.complaints > 1 ? <Badge value="overdue" text="Review needed" /> : r.ratings >= 3 && r.rating >= 4.5 && !r.missed && !r.complaints && r.late <= r.visits / 10 ? <Badge value="active" text="High performer" /> : '' }]} />}</Loaded></div>
}
const Bad = ({ n }: { n: number }) => (n ? <b className="font-semibold text-[#8f2329]">{n}</b> : <>0</>)
