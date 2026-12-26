import { useState, type FormEvent, type ReactNode } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useLocation } from 'react-router-dom'
import { Download } from 'lucide-react'
import { api, type Row } from '../lib/api'
import { date, dateTime, kes } from '../lib/format'
import { Brand } from '../lib/shell'
import { Badge, Bar, Button, Loaded } from '../lib/ui'
import { Budget, PayState, StageState } from './Setup'

/** What an owner sees from the private link to their project. No account is needed. */
export default function ProjectLink() {
  const token = useLocation().pathname.split('/')[2] ?? '', url = 'public/projects/' + token, q = useQuery({ queryKey: ['public', token], queryFn: () => api.get(url), retry: false })
  return <div className="min-h-dvh"><header className="bg-navy px-4 py-4 sm:px-8"><Brand tagline="Kenya" /></header><main className="mx-auto max-w-4xl px-4 py-8">
    {q.error ? <div className="panel p-6"><h1 className="mb-2">This link does not work</h1><p>{(q.error as any).status === 404 ? 'It may have been closed or copied incompletely. Please contact Salons Assured.' : q.error.message}</p></div> : <Loaded q={q}>{v => <Project v={v} url={url} token={token} />}</Loaded>}</main></div>
}

function Project({ v, url, token }: { v: Row; url: string; token: string }) {
  const waiting = v.decisions.filter((d: Row) => d.status === 'waiting'), answered = v.decisions.filter((d: Row) => d.status !== 'waiting'), late = v.stages.filter((s: Row) => s.late), money = v.investment_budget != null || v.planned > 0 || v.spent > 0
  const section = (title: string, el: ReactNode) => <section className="panel p-5 sm:p-6"><h2 className="mb-4 text-lg">{title}</h2>{el}</section>
  return <div className="space-y-5"><div><p className="mb-1 text-soft">Hello {v.name},</p><h1>{v.project}</h1><p className="mt-1 text-soft">{v.business}{v.manager && `. Your project manager is ${v.manager}`}.</p></div>
    <section className="panel p-5 sm:p-6">{v.progress != null && <><div className="mb-1.5 flex justify-between"><span className="font-semibold">Overall progress</span><span className="text-soft">{v.stages.filter((s: Row) => s.state === 'completed').length} of {v.stages.length} stages complete</span></div><Bar value={v.progress} /></>}
      <div className="mt-4 flex flex-wrap items-center gap-x-6 gap-y-2"><Badge value={v.status} /><span>Started {date(v.start_date)}</span><span>Expected completion <b>{date(v.due_date)}</b></span></div>
      {late.length > 0 && <p className="mt-4 rounded-md bg-[#fbe6e6] px-3 py-2 text-[#8f2329]"><b>Running late:</b> {late.map((s: Row) => s.name).join(', ')}.</p>}</section>
    {waiting.length > 0 && section(waiting.length === 1 ? 'A decision needs your answer' : `${waiting.length} decisions need your answer`, <ul className="divide-y divide-line">{waiting.map((d: Row) => <Decision key={d.id} d={d} url={url} token={token} />)}</ul>)}
    {v.stages.length > 0 && section('Stages', <ol className="divide-y divide-line">{v.stages.map((s: Row) => <li key={s.id} className="py-4 first:pt-0"><div className="flex flex-wrap items-start justify-between gap-2"><span className="font-semibold">{s.name}</span><StageState s={s} /></div>
      <div className="mt-1 text-[13px] text-soft">{[s.due_date && (s.start_date ? `${date(s.start_date)} to ${date(s.due_date)}` : `Due ${date(s.due_date)}`), s.responsible && `responsible: ${s.responsible}`].filter(Boolean).join(', ')}</div>{s.waits_for.length > 0 && s.state !== 'completed' && <div className="text-[13px] text-soft">Starts after {s.waits_for.join(', ')}</div>}{s.state === 'in_progress' && <div className="mt-2 max-w-xs"><Bar value={s.progress} /></div>}</li>)}</ol>)}
    {money && section('Your budget', <><Budget d={v} left={(v.investment_budget ?? 0) - v.spent} />{v.stages.some((s: Row) => s.budget || s.spent) && <ul className="mt-5 divide-y divide-line border-t border-line">{v.stages.filter((s: Row) => s.budget || s.spent).map((s: Row) => <li key={s.id} className="flex flex-wrap justify-between gap-2 py-2.5"><span className="font-medium">{s.name}</span><span className={s.budget != null && s.spent > s.budget ? 'font-semibold text-[#8f2329]' : ''}>{kes(s.spent)} spent{s.budget != null && ` of ${kes(s.budget)}`}</span></li>)}</ul>}</>)}
    {v.payments.length > 0 && section('Your payments to Salons Assured', <ul className="divide-y divide-line">{v.payments.map((p: Row) => <li key={p.id} className="flex flex-wrap items-start justify-between gap-2 py-3 first:pt-0"><div><div className="font-semibold">{p.name}</div><div className="text-[13px] text-soft">{p.invoice ? `Invoice ${p.invoice.code}, ${kes(p.invoice.total)} with VAT${p.state === 'paid' ? '' : `, due ${date(p.invoice.due_date)}`}` : p.when}</div></div><div className="text-right"><div className="font-semibold">{kes(p.amount)}</div><div className="mb-1 text-[13px] text-soft">before VAT</div><PayState p={p} owner /></div></li>)}</ul>)}
    {answered.length > 0 && section('What you decided', <ul className="divide-y divide-line">{answered.map((d: Row) => <li key={d.id} className="py-3 first:pt-0"><div className="font-semibold">{d.title}</div><div>{d.choice ?? (d.status === 'approved' ? 'Approved' : 'You asked for changes')}{d.answer_note && `: ${d.answer_note}`}</div><div className="text-[13px] text-soft">{d.answered_by && `${d.answered_by}, `}{dateTime(d.answered_at)}{d.file && <>, <a className="link" href={`/api/${url}/decisions/${d.id}/file`}>file</a></>}</div></li>)}</ul>)}
  </div>
}

function Decision({ d, url, token }: { d: Row; url: string; token: string }) {
  const qc = useQueryClient(), [choice, setChoice] = useState(''), [mode, setMode] = useState(''), [note, setNote] = useState(''), [busy, setBusy] = useState(false), [message, setMessage] = useState('')
  const send = async (body: Row) => { setBusy(true); setMessage(''); try { qc.setQueryData(['public', token], await api.post(`${url}/decisions/${d.id}`, body)) } catch (x) { setMessage((x as Error).message); setBusy(false) } }
  return <li className="py-5 first:pt-0 last:pb-0"><h3 className="font-bold">{d.title}</h3><div className="text-[13px] text-soft">{d.stage}{d.answer_by && <span className={d.late ? 'font-semibold text-[#8f2329]' : ''}>{d.stage && ', '}{d.late ? 'was needed by ' : 'please answer by '}{date(d.answer_by)}</span>}</div>
    {d.details && <p className="mt-2 whitespace-pre-line">{d.details}</p>}{d.file && <a className="link mt-2 inline-flex min-h-10 items-center gap-2" href={`/api/${url}/decisions/${d.id}/file`}><Download size={16} />Open the file</a>}
    {mode === 'changes' ? <form className="mt-3" onSubmit={(e: FormEvent) => { e.preventDefault(); send({ answer: 'changes_requested', note }) }}><label className="block font-semibold">What would you like us to change?<textarea autoFocus required rows={4} maxLength={1000} className="input mt-1.5 font-normal" value={note} onChange={e => setNote(e.target.value)} /></label><div className="mt-3 flex gap-2"><Button type="submit" kind="primary" className="h-12" disabled={busy}>Send</Button><Button className="h-12" onClick={() => setMode('')}>Back</Button></div></form>
      : <form className="mt-3" onSubmit={(e: FormEvent) => { e.preventDefault(); send({ answer: 'approved', choice: choice || null }) }}>{d.options && <fieldset className="mb-3 space-y-2"><legend className="mb-2 font-semibold">Choose one</legend>{d.options.map((o: string) => <label key={o} className="flex min-h-11 cursor-pointer items-center gap-3 rounded-md border border-line px-3 py-2"><input required type="radio" name={'choice' + d.id} className="size-5 shrink-0 accent-rose-deep" checked={choice === o} onChange={() => setChoice(o)} />{o}</label>)}</fieldset>}
        <div className="flex flex-wrap gap-2"><Button type="submit" kind="primary" className="h-12" disabled={busy}>{d.options ? 'Confirm my choice' : 'Approve'}</Button><Button className="h-12" onClick={() => setMode('changes')}>{d.options ? 'None of these' : 'Ask for changes'}</Button></div></form>}
    {message && <p role="alert" className="mt-3 rounded-md bg-[#fbe6e6] px-3 py-2 font-medium text-[#8f2329]">{message}</p>}</li>
}
