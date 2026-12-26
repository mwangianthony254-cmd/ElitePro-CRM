import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { api, type Row } from '../lib/api'
import { date, isPast, LISTS, progress } from '../lib/format'
import { MonthFigures } from '../lib/visits'
import { useSession } from '../lib/session'
import { Badge, Bar, DataTable, Empty, Loaded, Page, Panel, useAct } from '../lib/ui'

export default function MyWork() {
  const q = useQuery({ queryKey: ['my-work'], queryFn: () => api.get('my-work') }), { act, busy } = useAct(), { can } = useSession()
  return <Page title="My work" intro="Your open tasks, projects and deliverables."><Loaded q={q}>{d => <div className="space-y-5">
    <p>{d.tasks.length} open tasks, {d.completed_tasks} completed{d.allocation != null && `, ${d.allocation}% of your time allocated`}.</p>
    {can('visits.deliver') && <MonthFigures />}
    <Panel title="Open tasks" flush><DataTable rows={d.tasks} empty="No open tasks." cols={[
      { head: 'Task', cell: r => <Link className="link" to={`/projects/${r.project_id}?tab=tasks`}>{r.title}</Link> }, { head: 'Project', cell: r => r.project?.name }, { head: 'Priority', cell: r => <Badge value={r.priority} /> },
      { head: 'Due', cell: r => <span className={isPast(r.due_date) ? 'font-semibold text-[#8f2329]' : ''}>{date(r.due_date)}</span> },
      { head: 'Status', cell: r => <select aria-label={`Status of ${r.title}`} className="input w-36 py-1.5" disabled={busy} value={r.status} onChange={e => act(() => api.patch(`projects/${r.project_id}/tasks/${r.id}`, { status: e.target.value }), 'Task updated')}>{LISTS.taskStatus.map(s => <option key={s.value} value={s.value}>{s.label}</option>)}</select> }]} /></Panel>
    <div className="grid gap-5 lg:grid-cols-2">
      <Panel title="Projects">{d.projects.length ? <ul className="divide-y divide-line">{d.projects.map((p: Row) => <li key={p.id} className="py-3 first:pt-0"><div className="flex justify-between gap-3"><Link className="link" to={`/projects/${p.id}`}>{p.name}</Link><Badge value={p.status} /></div><div className="my-1 text-[13px] text-soft">{p.client?.name}, due {date(p.due_date)}</div><Bar value={progress(p)} /></li>)}</ul> : <Empty>No projects yet.</Empty>}</Panel>
      <Panel title="Deliverables to finish">{d.deliverables.length ? <ul className="divide-y divide-line">{d.deliverables.map((x: Row) => <li key={x.id} className="flex justify-between gap-3 py-3 first:pt-0"><div><Link className="link" to={`/projects/${x.project_id}?tab=deliverables`}>{x.title}</Link><div className="text-[13px] text-soft">{x.project?.name}, due {date(x.due_date)}</div></div><Badge value={x.status} /></li>)}</ul> : <Empty>Nothing outstanding.</Empty>}</Panel>
    </div></div>}</Loaded></Page>
}
