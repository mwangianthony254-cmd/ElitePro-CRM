import { useQuery } from '@tanstack/react-query'
import { Link, useNavigate } from 'react-router-dom'
import { ChevronLeft, ChevronRight, CopyPlus, Plus, Send } from 'lucide-react'
import { api, type Row } from '../lib/api'
import { addDays, byId, date, dateTime, day, LISTS, nameOf, time, today } from '../lib/format'
import { useSession } from '../lib/session'
import { Badge, Button, Confirm, Empty, FilterBar, FormDialog, ListPanel, Loaded, NewButton, Page, Panel, Segments, useAct, useDialog, useFilters, type Col, type Field } from '../lib/ui'
import { Flags, PlanDialog, VisitBadge } from '../lib/visits'

const INTRO: Record<string, string> = { week: 'Plan the coming week by Saturday, then publish it to tell every consultant and client.', attention: 'Visits waiting for you to do something.', list: 'Every visit you can see, newest first.', packages: 'What each client bought, what has been done and what is still owed.' }
const COLS: Col[] = [{ head: 'Visit', cell: r => <><Link className="link" to={'/visits/' + r.id}>{r.title}</Link><div className="text-[13px] text-soft">{r.code}</div></> }, { head: 'Client', cell: r => r.client.name }, { head: 'When', cell: r => dateTime(r.starts_at) }, { head: 'Consultant', cell: r => r.consultant.name },
  { head: 'Status', cell: r => <span className="flex flex-wrap gap-1 max-sm:justify-end"><VisitBadge value={r.status} /><Flags items={r.flags} /></span> }]
export const VisitList = ({ extra, empty = 'No visits yet.' }: { extra?: Row; empty?: string }) => <ListPanel path="visits" extra={extra} empty={empty} cols={COLS} />

export default function Visits() {
  const { can } = useSession(), { values, update } = useFilters(), view = values.view ?? 'week', plan = can('visits.plan'), { open, dialog } = useDialog()
  const views: [string, string][] = [['week', 'Week'], ['attention', 'Attention'], ['list', 'All'], ...(can('projects.view_all') ? [['packages', 'Packages']] as [string, string][] : [])]
  return <Page title={view === 'packages' ? 'Support packages' : view === 'week' ? 'Weekly plan' : 'Visits'} intro={plan || view !== 'week' ? INTRO[view] : 'Your visits. Open one to check in, check out and send the report.'}
    actions={<><div className="lg:hidden"><Segments label="View" value={view} onChange={v => update({ view: v })} items={views} /></div>{plan && (view === 'packages' ? <NewButton onClick={() => open(c => <PackageDialog onClose={c} />)}><Plus size={16} />New package</NewButton> : <NewButton onClick={() => open(c => <PlanDialog onClose={c} onSaved={v => view === 'week' && update({ start: v.starts_at.slice(0, 10) })} />)}><Plus size={16} />Plan a visit</NewButton>)}</>}>
    {view === 'week' ? <Week plan={plan} /> : view === 'packages' ? <Packages plan={plan} /> : view === 'attention' ? <VisitList extra={{ attention: 1 }} empty="Nothing is waiting for you." />
      : <><FilterBar search="Search client, topic or code" filters={[{ name: 'status', label: 'Status', options: LISTS.visitStatus.filter(s => plan || s.value !== 'draft') }]} /><VisitList /></>}{dialog}</Page>
}

function Week({ plan }: { plan: boolean }) {
  const { values, update } = useFilters(), start = values.start ?? '', { open, dialog } = useDialog(), { act, busy } = useAct()
  const q = useQuery({ queryKey: ['visits', 'week', start], queryFn: () => api.get('visits/week?start=' + start), placeholderData: (p: any) => p })
  return <Loaded q={q}>{d => { const days = Array.from({ length: 7 }, (_, i) => addDays(d.start, i)), end = addDays(d.start, 6), on = (x: string) => d.visits.filter((v: Row) => new Date(v.starts_at).toLocaleDateString('en-CA', { timeZone: 'Africa/Nairobi' }) === x), over = end < today()
    return <><div className="mb-4 flex flex-wrap items-center justify-between gap-3"><div className="flex items-center gap-1.5"><Button small aria-label="Previous week" onClick={() => update({ start: addDays(d.start, -7) })}><ChevronLeft size={16} /></Button><Button small aria-label="Next week" onClick={() => update({ start: addDays(d.start, 7) })}><ChevronRight size={16} /></Button><h2 className="ml-2">{date(d.start)} to {date(end)}</h2>{(today() < d.start || over) && <Button small kind="quiet" onClick={() => update({ start: '' })}>This week</Button>}</div>
      {plan && !over && <div className="flex flex-wrap gap-2"><Button disabled={busy} onClick={() => act(async () => api.post('visits/copy-week', { start: d.start }), 'Copied from the week before as drafts. Times already taken were left out.')}><CopyPlus size={16} />Copy the week before</Button>
        {d.drafts > 0 && <Button kind="primary" onClick={() => open(c => <Confirm title={`Publish ${d.drafts} ${d.drafts === 1 ? 'visit' : 'visits'}?`} action="Publish" onClose={c} run={() => api.post('visits/publish', { start: d.start })}>Each consultant and each client contact is told, and clients are asked to confirm.</Confirm>)}><Send size={16} />Publish {d.drafts} {d.drafts === 1 ? 'draft' : 'drafts'}</Button>}</div>}</div>
      {d.attention > 0 && <p className="mb-4 rounded-md bg-[#fdf0d5] px-4 py-2.5 text-[#77500a]">{d.attention} {d.attention === 1 ? 'visit needs' : 'visits need'} your attention. <Link className="font-semibold underline underline-offset-4" to="/visits?view=attention">See {d.attention === 1 ? 'it' : 'them'}</Link></p>}
      {!d.visits.length ? <div className="panel"><Empty>{plan ? 'Nothing is planned for this week. Plan a visit, or copy the week before.' : 'You have no visits this week.'}</Empty></div> : <div className="space-y-4">{days.filter(x => on(x).length).map(x => <Panel key={x} flush title={<>{day(x)}{x === today() && <span className="ml-2 text-[13px] font-semibold text-rose-deep">Today</span>}</>}>
        <ul>{on(x).map((v: Row) => <li key={v.id} className={`border-t border-line ${v.status === 'draft' ? 'bg-[#fafbfc]' : ''}`}><Link to={'/visits/' + v.id} className="grid gap-x-5 gap-y-1 px-5 py-3 hover:bg-rose-pale sm:grid-cols-[7rem_minmax(0,1fr)_minmax(0,11rem)_minmax(0,15rem)]">
          <span className="font-semibold tabular-nums">{time(v.starts_at)} to {time(v.ends_at)}</span><span className="min-w-0"><span className="block font-semibold">{v.client.name}</span><span className="block text-soft">{v.title}</span></span>
          <span>{v.consultant.name}<span className="block text-[13px] text-soft">{v.mode === 'remote' ? 'Online or by phone' : [v.client.town, v.client.county].filter(Boolean).join(', ')}</span></span><span className="flex flex-wrap content-start gap-1 sm:justify-end"><VisitBadge value={v.status} /><Flags items={v.flags} /></span></Link></li>)}</ul></Panel>)}</div>}{dialog}</> }}</Loaded>
}

function PackageDialog({ p, onClose }: { p?: Row; onClose: () => void }) {
  const q = useQuery({ queryKey: ['visits', 'options'], queryFn: () => api.get('visits/options') })
  if (!q.data) return null
  const amount = (k: string): Field => ({ name: 'items.' + k, label: nameOf(LISTS.packageItem, k)!, type: 'number', step: '1', half: true, ...(k === 'document' && { hint: 'Counted from the deliverables of the project.' }) })
  return <FormDialog wide title={p ? 'Edit the package' : 'New support package'} done="Package saved" onClose={onClose} initial={p ? { ...p, items: Object.fromEntries(p.items.map((i: Row) => [i.kind, i.quantity])) } : { active: true }} submit={v => api[p ? 'put' : 'post'](p ? 'packages/' + p.id : 'packages', v)}
    fields={[{ name: 'client_id', label: 'Client', type: 'select', options: byId(p ? [p.client] : q.data.clients), required: true, half: true }, { name: 'name', label: 'Package name', required: true, half: true }, { name: 'starts_on', label: 'Starts', type: 'date', required: true, half: true }, { name: 'ends_on', label: 'Ends', type: 'date', required: true, half: true },
      { ...amount('management_visit'), heading: 'What the client bought' }, ...['virtual_meeting', 'coaching', 'training', 'document'].map(amount),
      { name: 'project_id', label: 'Project', type: 'select', half: true, options: v => byId([...(p?.project && !q.data.projects.some((x: Row) => x.id === p.project.id) ? [p.project] : []), ...q.data.projects.filter((x: Row) => String(x.client_id) === v.client_id)]) }, { name: 'consultant_id', label: 'Consultant responsible', type: 'select', half: true, options: byId(p?.consultant && !q.data.consultants.some((x: Row) => x.id === p.consultant.id) ? [p.consultant, ...q.data.consultants] : q.data.consultants) },
      { name: 'notes', label: 'Notes', type: 'textarea' }, ...(p ? [{ name: 'active', label: 'This package is running', type: 'checkbox' } as Field] : [])]} />
}

function Packages({ plan }: { plan: boolean }) {
  const { values, update } = useFilters(), { open, dialog } = useDialog(), { act, busy } = useAct(), nav = useNavigate()
  const qs = new URLSearchParams(Object.entries({ state: values.open ? '' : values.state ?? 'current', open: values.open ?? '', page: values.page ?? '', search: values.search ?? '' }).filter(([, v]) => v)).toString(), q = useQuery({ queryKey: ['packages', qs], queryFn: () => api.get('packages?' + qs), placeholderData: (p: any) => p })
  return <>{values.open ? <Button small className="mb-4" onClick={() => update({ open: '' })}>Show all packages</Button> : <div className="mb-4 flex flex-wrap items-start gap-3"><Segments label="Show" value={values.state ?? 'current'} onChange={v => update({ state: v })} items={[['current', 'Running'], ['ended', 'Ended']]} /></div>}
    <Loaded q={q}>{d => d.data.length ? <div className="grid items-start gap-5 xl:grid-cols-2">{d.data.map((p: Row) => <Panel key={p.id} title={<Link className="hover:underline" to={'/clients/' + p.client.id}>{p.client.name}</Link>} action={p.behind > 0 ? <Badge value="overdue" text={`${p.behind} behind`} /> : <Badge value={p.active ? 'active' : 'flat'} text={p.active ? 'On track' : 'Closed'} />}>
      <p className="mb-3 text-soft">{p.name}, {date(p.starts_on)} to {date(p.ends_on)}{p.consultant && `. ${p.consultant.name} is responsible`}</p>
      <ul className="space-y-4">{p.progress.map((i: Row) => <li key={i.id}><div className="flex justify-between gap-3"><b>{nameOf(LISTS.packageItem, i.kind)}</b><span className="tabular-nums">{i.completed} of {i.quantity} done</span></div>
        <div className="my-1.5 h-1.5 overflow-hidden rounded-full bg-[#e3e8ee]"><div className="h-full rounded-full bg-series-1" style={{ width: `${Math.min(100, (100 * i.completed) / i.quantity)}%` }} /></div>
        <div className="text-[13px] text-soft">{[`${i.approved} approved by the client`, i.kind !== 'document' && `${i.booked} booked`, i.missed > 0 && `${i.missed} missed`, i.kind === 'document' && `${i.outstanding} still to deliver`].filter(Boolean).join(', ')}{i.unbooked > 0 && <b className="font-semibold text-[#8f2329]">, {i.unbooked} not booked yet</b>}</div></li>)}</ul>
      {plan && <div className="mt-4 flex flex-wrap gap-2 border-t border-line pt-4"><Button small onClick={() => open(c => <PackageDialog p={p} onClose={c} />)}>Edit</Button><Button small disabled={busy} onClick={() => act(() => api.post(`packages/${p.id}/renew`), 'Next period created')}>Repeat for the next period</Button>
        {p.active && p.progress.some((i: Row) => i.kind !== 'document') && <Button small onClick={() => open(c => <PlanDialog initial={{ client_id: p.client.id, consultant_id: p.consultant?.id, package_item_id: p.progress.find((i: Row) => i.kind !== 'document' && i.unbooked > 0)?.id }} onClose={c} onSaved={v => nav('/visits/' + v.id)} />)}>Plan a visit</Button>}</div>}</Panel>)}</div>
      : <div className="panel"><Empty>{values.state === 'ended' ? 'No package has ended yet.' : 'No package is running.'}</Empty></div>}</Loaded>{(q.data?.last_page ?? 1) > 1 && <div className="mt-4 flex justify-end gap-2"><Button small disabled={q.data.current_page === 1} onClick={() => update({ page: q.data.current_page - 1 })}>Previous</Button><Button small disabled={q.data.current_page === q.data.last_page} onClick={() => update({ page: q.data.current_page + 1 })}>Next</Button></div>}{dialog}</>
}
