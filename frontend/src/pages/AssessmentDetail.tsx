import { useEffect, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link, useParams } from 'react-router-dom'
import { api, type Row } from '../lib/api'
import { date, label, LISTS } from '../lib/format'
import { useSession } from '../lib/session'
import { Badge, Bar, Button, DataTable, Loaded, Page, Panel, useAct } from '../lib/ui'

const SCALE = ['Not in place', 'Rarely', 'Partly', 'Mostly', 'Fully in place']

export default function AssessmentDetail() {
  const { id } = useParams(), q = useQuery({ queryKey: ['assessment', id], queryFn: () => api.get('assessments/' + id), refetchOnWindowFocus: false })
  return <Loaded q={q}>{a => <Page back={<Link className="link" to="/assessments">All assessments</Link>} title={a.title} intro={<span className="flex flex-wrap items-center gap-2"><Badge value={a.status} />{a.code}, <Link className="link" to={'/clients/' + a.client.id}>{a.client.name}</Link></span>}
    actions={a.status === 'completed' && <a className="inline-flex min-h-10 items-center rounded-md bg-rose-deep px-4 font-semibold text-white hover:bg-rose-dark" href={`/api/assessments/${id}/pdf`}>Download PDF report</a>}>{a.status === 'completed' ? <Result a={a} /> : <Form key={a.id} a={a} />}</Page>}</Loaded>
}
function Form({ a }: { a: Row }) {
  const { can } = useSession(), { act, busy } = useAct(), edit = can('assessments.manage')
  const [r, setR] = useState<Row[]>(a.responses), [summary, setSummary] = useState(a.summary ?? ''), [dirty, setDirty] = useState(false)
  const done = r.filter(x => x.score).length
  const change = (id: number, c: Row) => { setR(l => l.map(x => (x.id === id ? { ...x, ...c } : x))); setDirty(true) }
  const save = async () => { await api.put('assessments/' + a.id, { summary: summary || null, responses: r.map(x => ({ id: x.id, score: x.score, note: x.note || null })) }); setDirty(false) }
  useEffect(() => { const warn = (e: BeforeUnloadEvent) => e.preventDefault(); if (dirty) window.addEventListener('beforeunload', warn); return () => window.removeEventListener('beforeunload', warn) }, [dirty])
  return <fieldset disabled={!edit} className="space-y-5 pb-20">{LISTS.assessment.map(c => <Panel key={c.value} title={c.label} flush><ul className="divide-y divide-line">{r.filter(x => x.category === c.value).map(x => <li key={x.id} className="grid gap-3 p-5 lg:grid-cols-[1fr_auto]">
      <div><div className="text-[13px] text-soft">{x.area}</div><p className="max-w-[60ch] font-semibold" id={'q' + x.id}>{x.prompt}</p><input aria-label={`Note on ${x.area}`} className="input mt-2 max-w-xl" placeholder="Note or evidence" value={x.note ?? ''} maxLength={1000} onChange={e => change(x.id, { note: e.target.value })} /></div>
      <div role="radiogroup" aria-labelledby={'q' + x.id} className="flex flex-wrap items-start gap-1.5">{SCALE.map((s, i) => <label key={s} title={s} className={`grid w-[4.6rem] cursor-pointer place-items-center rounded-md border px-1 py-2 text-center text-xs leading-tight has-focus-visible:outline-2 ${x.score === i + 1 ? 'border-rose-deep bg-rose-deep text-white' : 'border-[#b8c3d0] bg-white hover:bg-page'}`}><input type="radio" className="sr-only" name={'s' + x.id} checked={x.score === i + 1} onChange={() => change(x.id, { score: i + 1 })} /><b className="text-sm">{i + 1}</b>{s}</label>)}</div></li>)}</ul></Panel>)}
    <Panel title="Assessor's summary"><textarea aria-label="Summary" className="input" rows={4} value={summary} onChange={e => { setSummary(e.target.value); setDirty(true) }} /></Panel>
    {edit && <div className="fixed inset-x-0 bottom-0 z-10 border-t border-line bg-white px-4 py-3 lg:left-60"><div className="mx-auto flex max-w-[1340px] flex-wrap items-center justify-between gap-3"><span>{done} of {r.length} answered{dirty && <span className="text-soft">, unsaved changes</span>}</span><div className="flex gap-2"><Button disabled={busy || !dirty} onClick={() => act(save, 'Draft saved')}>Save draft</Button><Button kind="primary" disabled={busy || done < r.length} onClick={() => act(async () => { await save(); await api.post(`assessments/${a.id}/complete`) }, 'Assessment completed')}>Complete assessment</Button></div></div></div>}
  </fieldset>
}
function Result({ a }: { a: Row }) {
  return <div className="space-y-5"><div className="grid gap-5 lg:grid-cols-3"><Panel title="Result"><div className="mb-4"><span className="text-4xl font-bold">{a.scores.overall}%</span><span className="ml-2 text-soft">overall</span></div><ul className="space-y-3">{LISTS.assessment.filter(c => c.value in a.scores.categories).map(c => <li key={c.value} className="grid grid-cols-2 items-center gap-3">{c.label}<Bar value={a.scores.categories[c.value]} /></li>)}</ul></Panel>
    <Panel title="Summary" className="lg:col-span-2"><p className="max-w-[70ch] whitespace-pre-line">{a.summary || 'No summary was written.'}</p><p className="mt-4 text-soft">Completed {date(a.completed_at)} by {a.assessor?.name ?? 'staff'}.</p></Panel></div>
    <Panel title="Gaps and proposed action plan" flush><DataTable rows={a.improvement_plans} empty="No gaps were found." cols={[{ head: 'Area', cell: r => <><b>{r.area}</b><div className="text-[13px] text-soft">{label(r.category)}</div></> }, { head: 'Gap', cell: r => <div className="max-w-sm">{r.gap}</div> }, { head: 'Recommended action', cell: r => <div className="max-w-md">{r.action}</div> }, { head: 'Priority', cell: r => <Badge value={r.priority} /> }, { head: 'Target', cell: r => date(r.target_date) }]} /></Panel>
    <Panel title="All answers" flush><DataTable rows={a.responses} cols={[{ head: 'Area', cell: r => r.area }, { head: 'Question', cell: r => <div className="max-w-lg">{r.prompt}</div> }, { head: 'Score', cell: r => `${r.score}, ${SCALE[r.score - 1].toLowerCase()}` }, { head: 'Note', cell: r => r.note }]} /></Panel></div>
}
