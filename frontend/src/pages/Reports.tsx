import { useEffect } from 'react'
import { useQuery } from '@tanstack/react-query'
import { ChevronRight, FileSpreadsheet, FileText } from 'lucide-react'
import { api, query, type Row } from '../lib/api'
import { byId, date, dateTime, kes, label, LISTS, nameOf } from '../lib/format'
import { useLookups } from '../lib/session'
import { Button, DataTable, Empty, Loaded, Page, Panel, useFilters } from '../lib/ui'

const NAMES: Record<string, string> = { county: 'County', client: 'Client', consultant: 'Consultant', department: 'Department', tier: 'Tier', service: 'Service' }, KEYS = Object.keys(NAMES)
const BUTTON = 'inline-flex min-h-10 items-center gap-2 rounded-md border border-[#b8c3d0] bg-white px-4 font-semibold hover:bg-page'
const count = (v: number, digits = 0) => new Intl.NumberFormat('en-KE', { minimumFractionDigits: digits, maximumFractionDigits: digits }).format(v)

function show(v: any, format: string, report: string): string {
  if (v && typeof v === 'object') return show(v.value, v.format, report)
  if (v === null || v === undefined) return format === 'label' ? 'Not set' : ''
  if (format === 'money') return kes(v)
  if (format === 'number') return count(v)
  if (format === 'percent') return `${+(+v).toFixed(2)}%`
  if (format === 'rating') return count(v, 1) + ' of 5'
  if (format === 'decimal') return count(v, 1)
  if (format === 'date') return date(v)
  if (format === 'month') return new Date(v + '-15T12:00:00Z').toLocaleDateString('en-GB', { month: 'long', year: 'numeric' })
  if (format === 'label') return (report === 'daily' && nameOf(LISTS.visitStatus, v)) || (report === 'commission' && v === 'earned' ? 'Waiting for approval' : label(v))
  return String(v)
}

export default function Reports() {
  const { values, update } = useFilters(), q = useQuery({ queryKey: ['reports'], queryFn: () => api.get('reports') })
  const run = useQuery({ queryKey: ['reports', 'run', values.run], enabled: !!values.run, queryFn: () => api.get('reports/runs/' + values.run), retry: false })
  // A notification names the announced report; the address then shows its dates like any other.
  useEffect(() => { if (run.data) update({ run: '', report: run.data.key, from: run.data.from_on, to: run.data.to_on }) }, [run.data])
  if (values.run) return <Page title="Reports"><Loaded q={run}>{() => null}</Loaded></Page>
  return <Loaded q={q}>{d => { const r = d.reports.find((x: Row) => x.key === values.report); return r ? <Report key={r.key} r={r} options={d.options} /> : <List d={d} /> }}</Loaded>
}

const clear = () => Object.fromEntries([...KEYS, 'from', 'to'].map(k => [k, '']))
function List({ d }: { d: Row }) {
  const { update } = useFilters(), go = (key: string, from?: string, to?: string) => { update({ ...clear(), report: key, from: from ?? '', to: to ?? '' }); window.scrollTo(0, 0) }
  return <Page title="Reports" intro="Every report is worked out from the records when you open it. Nothing needs to be typed in or prepared."><div className="grid items-start gap-5 xl:grid-cols-[2fr_1fr]">
    <div className="panel divide-y divide-line">{d.reports.map((r: Row) => <button key={r.key} onClick={() => go(r.key)} className="flex w-full items-center justify-between gap-4 px-5 py-3.5 text-left hover:bg-[#fafbfc]"><span><span className="block font-semibold">{r.title}</span><span className="text-soft">{r.about}</span></span><ChevronRight size={18} className="shrink-0 text-soft" aria-hidden /></button>)}{!d.reports.length && <Empty>Your role has no reports.</Empty>}</div>
    <Panel title="Ready for you"><p className="mb-3 text-soft">Last week's report is ready every Monday, and last month's on the first of the month.</p>{d.runs.length ? <ul className="divide-y divide-line">{d.runs.map((x: Row) => <li key={x.id} className="py-2.5"><button className="link text-left" onClick={() => go(x.key, x.from_on, x.to_on)}>{x.title}</button><div className="text-[13px] text-soft">{date(x.from_on)} to {date(x.to_on)}</div></li>)}</ul> : <p className="text-soft">None yet.</p>}</Panel></div></Page>
}

function Report({ r, options }: { r: Row; options: Row }) {
  const { values, update } = useFilters(), look = useLookups(), from = values.from ?? r.from, to = values.to ?? (r.key === 'daily' ? from : values.from && r.to < values.from ? values.from : r.to)
  const lists: Record<string, { value: string; label: string }[]> = { county: LISTS.county, client: byId(options.client), consultant: byId(options.consultant), department: byId(look.departments), tier: byId(look.tiers), service: byId(look.service_categories) }
  const qs = query({ from, to, ...Object.fromEntries(r.filters.map((k: string) => [k, values[k]])) }), q = useQuery({ queryKey: ['reports', r.key, qs], enabled: from <= to, queryFn: () => api.get(`reports/${r.key}?${qs}`), placeholderData: (p: any) => p })
  const set = (k: string) => (e: React.ChangeEvent<HTMLInputElement>) => e.target.value && update({ [k]: e.target.value }), day = r.key === 'daily'
  return <Page back={<button className="link" onClick={() => update({ ...clear(), report: '' })}>All reports</button>} title={r.title} intro={r.about} actions={<><a className={BUTTON} href={`/api/reports/${r.key}/pdf?${qs}`}><FileText size={16} aria-hidden />PDF</a><a className={BUTTON} href={`/api/reports/${r.key}/excel?${qs}`}><FileSpreadsheet size={16} aria-hidden />Excel</a></>}>
    <div className="mb-5 flex flex-wrap items-center gap-2">
      {day ? <label className="flex items-center gap-2 text-soft">Day<input type="date" className="input h-10 w-auto" value={from} onChange={e => e.target.value && update({ from: e.target.value, to: e.target.value })} /></label> : <><label className="flex items-center gap-2 text-soft">From<input type="date" className="input h-10 w-auto" value={from} max={to} onChange={set('from')} /></label><label className="flex items-center gap-2 text-soft">to<input type="date" className="input h-10 w-auto" value={to} min={from} onChange={set('to')} /></label></>}
      {r.filters.map((k: string) => <select key={k} aria-label={NAMES[k]} className="input h-10 w-auto max-w-56" value={values[k] ?? ''} onChange={e => update({ [k]: e.target.value })}><option value="">{NAMES[k]}: all</option>{lists[k].map(o => <option key={o.value} value={o.value}>{o.label}</option>)}</select>)}
      {KEYS.some(k => values[k]) && <Button kind="quiet" onClick={() => update(Object.fromEntries(KEYS.map(k => [k, ''])))}>Clear filters</Button>}</div>
    {from > to ? <div className="panel"><Empty>The first date must be before the last.</Empty></div> : <Loaded q={q}>{d => <div className={`space-y-5 ${q.isPlaceholderData ? 'opacity-60' : ''}`}>
      {d.parts.map((p: Row) => p.figures ? <Panel key={p.title} title={p.title}><dl className="grid grid-cols-2 gap-x-6 gap-y-5 md:grid-cols-3 xl:grid-cols-5">{p.figures.map((f: Row) => <div key={f.name}><dt className="text-[13px] text-soft">{f.name}</dt><dd className={`mt-0.5 text-lg font-bold tabular-nums ${f.format === 'money' && f.value < 0 ? 'text-[#8f2329]' : ''}`}>{f.value === null ? <span className="text-base font-normal text-soft">No data</span> : show(f.value, f.format, d.key)}</dd></div>)}</dl></Panel>
        : <Panel key={p.title} title={p.title} flush><DataTable empty="Nothing in this period." rows={[...p.rows.map((x: any[], i: number) => ({ id: i, x })), ...(p.total ? [{ id: 'total', x: p.total, total: true }] : [])]} cols={p.columns.map(([head, format]: [string, string], i: number) => ({ head, right: !['text', 'label', 'date', 'month'].includes(format), cell: (row: Row) => { const v = i === 0 && row.total ? 'Total' : show(row.x[i], format, d.key); return row.total || i === 0 ? <b className="font-semibold">{v}</b> : v } }))} /></Panel>)}
      <div className="space-y-1 text-[13px] text-soft">{d.notes.map((n: string) => <p key={n}>{n}</p>)}<p>Worked out {dateTime(d.made_at)}.</p></div></div>}</Loaded>}
  </Page>
}
