import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { api, query, type Row } from '../lib/api'
import { Board, Calendar, Gantt } from '../lib/board'
import { byId, date, isPast, LISTS, progress } from '../lib/format'
import { useLookups, useSession } from '../lib/session'
import { Badge, Bar, FilterBar, ListPanel, Loaded, Page, Segments, useAct, useFilters } from '../lib/ui'

export const late = (p: Row) => isPast(p.due_date) && !['completed', 'cancelled'].includes(p.status)

export default function Projects() {
  const { can } = useSession(), look = useLookups(), { values, update } = useFilters(), { act } = useAct(), view = values.view ?? 'list', staff = can('projects.view_all')
  const { view: _v, page: _p, ...rest } = values
  const q = useQuery({ queryKey: ['projects', 'all', rest], enabled: view !== 'list', queryFn: () => api.get('projects?' + query({ ...rest, per_page: 200 })), placeholderData: (p: any) => p })
  return <Page title="Projects" intro={staff ? 'Projects start from an approved engagement.' : 'Projects you are assigned to.'} actions={<div className="lg:hidden"><Segments label="View" value={view} onChange={v => update({ view: v })} items={[['list', 'List'], ['board', 'Board'], ['calendar', 'Calendar'], ['timeline', 'Timeline']]} /></div>}>
    <FilterBar search="Search projects" filters={[{ name: 'status', label: 'Status', options: LISTS.projectStatus }, { name: 'service_category_id', label: 'Service', options: byId(look.service_categories) }, ...(staff ? [{ name: 'manager_id', label: 'Manager', options: byId(look.staff) }] : []), { name: 'delayed', label: 'Schedule', options: [{ value: '1', label: 'Late' }] }]} />
    {view === 'list' ? <ListPanel path="projects" empty={staff ? 'No projects yet. Approve an engagement, then create its project.' : 'You are not assigned to any projects yet.'} cols={[{ head: 'Project', cell: r => <><Link className="link" to={'/projects/' + r.id}>{r.name}</Link><div className="text-[13px] text-soft">{r.code}, {r.service_category?.name}</div></> }, { head: 'Client', cell: r => r.client?.name }, { head: 'Status', cell: r => <Badge value={r.status} /> }, { head: 'Priority', cell: r => <Badge value={r.priority} /> }, { head: 'Manager', cell: r => r.manager?.name ?? 'Nobody' }, { head: 'Team', cell: r => r.assignments.map((a: Row) => a.consultant?.name).join(', ') || 'Nobody yet' }, { head: 'Due', cell: r => <span className={late(r) ? 'font-semibold text-[#8f2329]' : ''}>{date(r.due_date)}{late(r) && ' (late)'}</span> }, { head: 'Progress', cell: r => <Bar value={progress(r)} /> }]} />
      : <Loaded q={q}>{d => view === 'board' ? <Board rows={d.data} columns={LISTS.projectStatus} field="status" locked={() => !can('projects.manage')} onMove={(r, to) => act(() => api.patch(`projects/${r.id}/status`, { status: to }), 'Status updated')} card={r => <><Link className="font-semibold hover:underline" to={'/projects/' + r.id}>{r.name}</Link><div className="text-[13px] text-soft">{r.client?.name}</div><div className={`my-1 text-[13px] ${late(r) ? 'font-semibold text-[#8f2329]' : 'text-soft'}`}>Due {date(r.due_date)}</div><Bar value={progress(r)} /></>} />
        : view === 'calendar' ? <Calendar events={d.data.flatMap((r: Row) => [r.start_date && { key: r.id + 's', date: r.start_date, node: <Link className="hover:underline" to={'/projects/' + r.id}>Starts: {r.name}</Link> }, r.due_date && { key: r.id + 'd', date: r.due_date, node: <Link className="font-semibold hover:underline" to={'/projects/' + r.id}>Due: {r.name}</Link> }].filter(Boolean))} />
        : <div className="panel"><Gantt rows={d.data.map((r: Row) => ({ id: r.id, start: r.start_date, end: r.due_date, progress: progress(r), late: late(r), label: <Link className="hover:underline" to={'/projects/' + r.id}>{r.name}</Link> }))} /></div>}</Loaded>}
  </Page>
}
