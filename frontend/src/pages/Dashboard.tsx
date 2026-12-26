import { useState, type ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { ArrowDown, ArrowUp, FolderKanban, SlidersHorizontal, Target, UserPlus, Users, Wallet } from 'lucide-react'
import { api, query, type Row } from '../lib/api'
import { byId, date, dateTime, isPast, kes, kesShort, label } from '../lib/format'
import { Pipeline } from '../lib/pipeline'
import { Columns } from '../lib/charts'
import { useLookups, useSession } from '../lib/session'
import { TargetPanel } from '../lib/targets'
import { Bar, Button, Empty, Loaded, Page, Panel, StatCard, Timeline, useFilters } from '../lib/ui'

const LINKS: Record<string, string> = { client: '/clients/', project: '/projects/', assessment: '/assessments/', consultant: '/consultants/' }
const ORDER = ['draft', 'pending_approval', 'approved', 'not_started', 'in_progress', 'under_review', 'on_hold', 'completed', 'cancelled']

function Stat({ name, value, note, to }: { name: string; value: ReactNode; note?: ReactNode; to?: string }) {
  const body = <><div className="text-[13px] text-soft">{name}</div><div className="mt-1 text-lg font-bold whitespace-nowrap">{value}</div>{note && <div className="text-[13px] text-soft">{note}</div>}</>
  return to ? <Link to={to} className="block bg-white p-4 hover:bg-rose-pale">{body}</Link> : <div className="bg-white p-4">{body}</div>
}
function Ring({ parts, size, width, name, children }: { parts: [number, string][]; size: number; width: number; name: string; children?: ReactNode }) {
  const r = (size - width) / 2, round = 2 * Math.PI * r, total = parts.reduce((n, p) => n + p[0], 0), gap = parts.filter(p => p[0]).length > 1 ? 2 : 0
  let at = 0
  return <div className="relative shrink-0" style={{ width: size, height: size }}><svg width={size} height={size} role="img" aria-label={name} className="-rotate-90"><circle cx={size / 2} cy={size / 2} r={r} fill="none" stroke="#ebeaf0" strokeWidth={total ? 0 : width} />
    {parts.map(([v, c], i) => { if (!v) return null; const len = (round * v) / total, from = at; at += len; return <circle key={i} cx={size / 2} cy={size / 2} r={r} fill="none" stroke={c} strokeWidth={width} strokeDasharray={`${Math.max(1, len - gap)} ${round}`} strokeDashoffset={-from} /> })}</svg>
    <div className="absolute inset-0 grid place-items-center text-center">{children}</div></div>
}
function Spark({ values }: { values: number[] }) {
  if (values.length < 2) return null
  const max = Math.max(...values, 1), points = values.map((v, i) => `${(70 * i) / (values.length - 1)},${30 - (26 * v) / max}`).join(' ')
  return <svg viewBox="0 0 70 32" className="hidden h-8 w-18 shrink-0 min-[400px]:block" aria-hidden><polygon points={`0,32 ${points} 70,32`} fill="var(--color-rose-pale)" /><polyline points={points} fill="none" stroke="var(--color-series-1)" strokeWidth="2" strokeLinejoin="round" /></svg>
}
function Change({ now, before }: { now: number; before: number }) {
  if (!before) return <>None by this day last month</>
  const pct = Math.round((100 * (now - before)) / before), Icon = pct < 0 ? ArrowDown : ArrowUp
  return <>{pct !== 0 && <span className={`font-semibold ${pct < 0 ? 'text-[#8f2329]' : 'text-[#17603a]'}`}><Icon size={13} className="mb-0.5 inline" aria-label={pct < 0 ? 'Down' : 'Up'} />{Math.abs(pct)}%</span>}{pct === 0 ? 'Same as this day last month' : ' vs this day last month'}</>
}
function LeadsOverview({ outcomes: o, conversion }: { outcomes: Row; conversion: number | null }) {
  const total = o.open + o.won + o.lost, rows: [string, number, string][] = [['Still open', o.open, 'var(--color-series-1)'], ['Won', o.won, 'var(--color-series-2)'], ['Lost', o.lost, '#c9cad6']]
  return <Panel title="Leads overview" action={<Link className="link" to="/leads?view=list">View all</Link>}><div className="flex flex-wrap items-center justify-center gap-x-8 gap-y-5">
    <Ring size={168} width={25} name={rows.map(r => `${r[0]} ${r[1]}`).join(', ')} parts={rows.map(r => [r[1], r[2]])}><div><div className="text-2xl font-extrabold">{total}</div><div className="text-[13px] text-soft">new leads</div></div></Ring>
    <div className="min-w-52 flex-1"><ul className="space-y-3">{rows.map(([name, n, c]) => <li key={name} className="flex items-center gap-2.5"><i className="size-3 rounded-full" style={{ background: c }} />{name}<span className="ml-auto tabular-nums">{n} <span className="text-soft">({total ? Math.round((100 * n) / total) : 0}%)</span></span></li>)}</ul>
      <div className="mt-4 border-t border-line pt-3"><div className="text-[13px] text-soft">Closed leads won</div><div className="text-xl font-bold text-rose-deep">{conversion != null ? `${conversion}%` : 'None closed yet'}</div></div></div></div></Panel>
}
function Ranked({ rows, format = String }: { rows: { name: string; value: number; to?: string }[]; format?: (n: number) => string }) {
  const max = Math.max(...rows.map(r => r.value), 1)
  if (!rows.length) return <Empty>No records for these filters.</Empty>
  return <ul className="space-y-3">{rows.map(r => <li key={r.name} title={`${r.name}: ${format(r.value)}`}><div className="mb-1 flex justify-between gap-3"><span>{r.to ? <Link className="hover:underline" to={r.to}>{r.name}</Link> : r.name}</span><span className="font-semibold tabular-nums">{format(r.value)}</span></div><div className="h-2 rounded-r bg-[#f0eff4]"><div className="h-full rounded-r bg-series-1" style={{ width: `${(100 * r.value) / max}%` }} /></div></li>)}</ul>
}
export default function Dashboard() {
  const { me, can } = useSession(), look = useLookups(), { values, update } = useFilters()
  const qs = query(values)
  const q = useQuery({ queryKey: ['dashboard', qs], queryFn: () => api.get('dashboard?' + qs), placeholderData: (p: any) => p })
  const pick = (name: string, title: string, rows: any) => <select aria-label={title} className="input h-10 w-auto max-w-52" value={values[name] ?? ''} onChange={e => update({ [name]: e.target.value })}><option value="">{title}: all</option>{byId(rows).map(o => <option key={o.value} value={o.value}>{o.label}</option>)}</select>
  const extra = ['service_category_id', 'manager_id', 'department_id'].filter(k => values[k]).length, [more, setMore] = useState(extra > 0)
  return <Page title={`Welcome back, ${me!.name.split(' ')[0]}`} intro={q.data && `Here is how the business did from ${date(q.data.period.from)} to ${date(q.data.period.to)}.`} actions={<>
    <div role="group" aria-label="Period" className="flex h-10 items-center gap-1 rounded-md border border-line bg-white px-2 shadow-[0_1px_3px_rgb(15_32_65/0.05)]"><input type="date" aria-label="From" className="bg-transparent px-1 font-medium" value={values.from ?? q.data?.period.from ?? ''} onChange={e => update({ from: e.target.value })} /><span className="text-soft">to</span><input type="date" aria-label="To" className="bg-transparent px-1 font-medium" value={values.to ?? q.data?.period.to ?? ''} onChange={e => update({ to: e.target.value })} /></div>
    <Button aria-expanded={more} onClick={() => setMore(!more)}><SlidersHorizontal size={16} />Filters{extra > 0 && ` (${extra})`}</Button></>}>
    {more && <div className="mb-5 flex flex-wrap items-center gap-2">{pick('service_category_id', 'Service', look.service_categories)}{pick('manager_id', 'Project manager', look.staff)}{pick('department_id', 'Department', look.departments)}{extra > 0 && <Button kind="quiet" onClick={() => update({ service_category_id: '', manager_id: '', department_id: '' })}>Clear</Button>}</div>}
    <Loaded q={q}>{d => { const k = d.kpis, money = k.total_revenue != null, leads = !!d.pipeline; return <div className="space-y-5">
      <div className="grid gap-4 sm:grid-cols-2 2xl:grid-cols-4">
        <StatCard icon={UserPlus} tone="rose" name="New leads" value={k.new_leads} note="In this period" to={can('leads.view') ? '/leads' : undefined} aside={<Spark values={d.acquisition.map((m: Row) => m.leads)} />} />
        <StatCard icon={FolderKanban} tone="navy" name="Active projects" value={k.active_projects} note={`${k.pending_projects} pending, ${k.delayed_projects} late`} to="/projects" />
        {money ? <StatCard icon={Wallet} tone="blue" name="Received this month" value={kes(k.monthly_revenue)} note={<Change now={k.monthly_revenue} before={k.previous_monthly_revenue} />} /> : <StatCard icon={Users} tone="blue" name="Clients" value={k.total_clients} note={`${k.active_clients} active`} to="/clients" />}
        {d.target?.target ? <StatCard icon={Target} tone="pale" name={`Sales target ${d.target.year}`} value={`${d.target.percent}%`} note={`${kesShort(d.target.achieved)} of ${kesShort(d.target.target)}`} to="/targets" aside={<Ring size={64} width={8} name={`${d.target.percent}% of the sales target reached`} parts={[[Math.min(100, d.target.percent), "var(--color-series-1)"], [Math.max(0, 100 - d.target.percent), "#ebeaf0"]]} />} /> : <StatCard icon={Target} tone="pale" name="Closed leads won" value={k.lead_conversion != null ? `${k.lead_conversion}%` : 'None yet'} note="In this period" aside={k.lead_conversion != null && <Ring size={64} width={8} name={`${k.lead_conversion}% of closed leads won`} parts={[[k.lead_conversion, 'var(--color-series-1)'], [100 - k.lead_conversion, '#ebeaf0']]} />} />}
      </div>
      {leads && <Pipeline stages={d.pipeline} action={<Link className="link" to="/leads">View all</Link>} />}
      {(money || leads) && <div className="grid gap-5 xl:grid-cols-2">
        {money ? <TargetPanel target={d.target} title={`Sales target ${d.target.year}`} note="Whole company, full year. Filters do not change it." action={<Link className="link" to={`/targets?year=${d.target.year}`}>View targets</Link>} /> : d.my_target && <TargetPanel target={d.my_target} title={`Your sales target ${d.my_target.year}`} note="Payments received this year from clients you manage." />}
        {leads && <LeadsOverview outcomes={d.lead_outcomes} conversion={k.lead_conversion} />}
      </div>}
      <div className={`grid grid-cols-2 gap-px overflow-hidden rounded-lg border border-line bg-line md:grid-cols-3 ${money ? 'xl:grid-cols-6' : ''}`}>
        {money && <><Stat name="Outstanding invoices" value={kes(k.outstanding)} to="/finance?status=open" /><Stat name="Overdue" value={kes(k.overdue)} note="Part of outstanding" to="/finance?status=overdue" /><Stat name="Clients" value={k.total_clients} note={`${k.active_clients} active`} to="/clients" /></>}
        <Stat name="Completed projects" value={k.completed_projects} note="In this period" to="/projects?status=completed" /><Stat name="Active consultants" value={k.active_consultants} note={`${k.pending_consultants} in onboarding`} to={can('consultants.view') ? '/consultants' : undefined} />
        <Stat name="Client satisfaction" value={k.client_satisfaction != null ? `${k.client_satisfaction} / 5` : 'No ratings'} note={k.ratings_count ? `From ${k.ratings_count} projects` : undefined} /></div>
      <div className="grid gap-5 xl:grid-cols-2">
        {money && <Panel title="Revenue received" action={<Link className="link" to="/finance">View invoices</Link>}><div className="text-[13px] text-soft">Total in this period</div><div className="mb-2 text-2xl font-extrabold tracking-tight text-rose-deep">{kes(k.total_revenue)}</div><Columns data={d.revenue} series={[['value', 'Revenue', 'var(--color-series-1)']]} format={kesShort} /></Panel>}
        <Panel title="New leads and clients by month"><Columns data={d.acquisition} series={[['leads', 'Leads', 'var(--color-series-1)'], ['clients', 'Clients', 'var(--color-series-2)']]} format={String} /></Panel>
        <Panel title="Projects by status"><Ranked rows={ORDER.filter(s => d.projects_by_status[s]).map(s => ({ name: label(s), value: d.projects_by_status[s], to: '/projects?status=' + s }))} /></Panel>
        {d.revenue_by_service ? <Panel title="Revenue by service"><Ranked rows={d.revenue_by_service} format={kes} /></Panel> : <Panel title="Projects by service"><Ranked rows={d.projects_by_service} /></Panel>}
        {d.revenue_by_service && <Panel title="Projects by service"><Ranked rows={d.projects_by_service} /></Panel>}
        <Panel title="Consultant workload">{d.workload.length ? <ul className="space-y-3">{d.workload.map((w: Row) => <li key={w.id} className="grid grid-cols-[1fr_1.4fr] items-center gap-4"><span>{w.name}</span><Bar value={w.value} /></li>)}</ul> : <Empty>No active consultants yet.</Empty>}</Panel>
      </div>
      <div className="grid gap-5 xl:grid-cols-3">
        <Panel title="Waiting for a decision">{d.approvals.engagements.length + d.approvals.deliverables.length + d.follow_ups.length + d.expiring_documents ? <ul className="divide-y divide-line">
          {d.approvals.engagements.map((e: Row) => <li key={'e' + e.id} className="py-2.5"><Link className="link" to="/engagements?status=pending_approval">{e.title}</Link><div className="text-[13px] text-soft">Engagement for {e.client?.name}</div></li>)}
          {d.approvals.deliverables.map((e: Row) => <li key={'d' + e.id} className="py-2.5"><Link className="link" to={`/projects/${e.project_id}?tab=deliverables`}>{e.title}</Link><div className="text-[13px] text-soft">Deliverable for {e.project?.name}</div></li>)}
          {d.follow_ups.map((l: Row) => <li key={'l' + l.id} className="py-2.5"><Link className="link" to={`/leads?open=${l.id}`}>{l.business_name}</Link><div className="text-[13px] text-soft">Follow-up due {date(l.next_follow_up)}</div></li>)}
          {d.expiring_documents > 0 && <li className="py-2.5"><Link className="link" to="/documents?expiring=1">{d.expiring_documents} document(s) expired or expiring soon</Link></li>}</ul> : <Empty>Nothing is waiting for you.</Empty>}</Panel>
        <Panel title="Deadlines in the next 14 days">{d.deadlines.length ? <ul className="divide-y divide-line">{d.deadlines.map((t: Row) => <li key={t.id} className="py-2.5"><Link className="link" to={`/projects/${t.project_id}?tab=tasks`}>{t.title}</Link><div className="text-[13px] text-soft">{t.project?.name}, {t.assignee?.name ?? 'unassigned'}</div><div className={`text-[13px] ${isPast(t.due_date) ? 'font-semibold text-[#8f2329]' : 'text-soft'}`}>{isPast(t.due_date) ? 'Overdue since' : 'Due'} {date(t.due_date)}</div></li>)}</ul> : <Empty>No deadlines coming up.</Empty>}</Panel>
        <Panel title="Recent activity"><Timeline items={d.activity.map((a: Row) => ({ id: a.id, title: LINKS[a.subject_type] && a.action !== 'deleted' ? <Link className="hover:underline" to={LINKS[a.subject_type] + a.subject_id}>{a.description}</Link> : a.description, meta: `${a.user?.name ?? 'System'}, ${dateTime(a.created_at)}` }))} /></Panel>
      </div></div> }}</Loaded>
  </Page>
}
