import { useState, type FormEvent } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useLocation } from 'react-router-dom'
import { api, type Row } from '../lib/api'
import { label } from '../lib/format'
import { APPLYING, Checklist, Learner, levelName, when } from '../lib/learning'
import { Brand } from '../lib/shell'
import { Badge, Button, Loaded } from '../lib/ui'

/** What a learner, or the owner of their business, sees from a private link. No account is needed. */
export default function TrainingLink() {
  const token = useLocation().pathname.split('/')[2] ?? '', url = 'public/training/' + token, qc = useQueryClient(), q = useQuery({ queryKey: ['public', token], queryFn: () => api.get(url), retry: false }), save = (d: Row) => qc.setQueryData(['public', token], d)
  return <div className="min-h-dvh"><header className="bg-navy px-4 py-4 sm:px-8"><Brand tagline="Kenya" /></header><main className="mx-auto max-w-4xl px-4 py-8">
    {q.error ? <div className="panel p-6"><h1 className="mb-2">This link does not work</h1><p>{(q.error as any).status === 404 ? 'It may have expired or been copied incompletely. Please contact Salons Assured.' : q.error.message}</p></div>
      : <Loaded q={q}>{d => <><div className="mb-6"><p className="mb-1 text-soft">Hello {d.name},</p><h1>{d.title}</h1>{d.business && <p className="mt-1 text-soft">{d.business}</p>}</div>{d.kind === 'owner' ? <Owner d={d} url={url} onData={save} /> : <Learner d={d} url={url} certificate={`/api/${url}/certificate`} onData={save} />}</>}</Loaded>}</main></div>
}

function Owner({ d, url, onData }: { d: Row; url: string; onData: (d: Row) => void }) {
  const block = 'panel p-5 sm:p-6'
  return <div className="space-y-5">
    <section className={block}><h2 className="mb-1 text-lg">Your team</h2><p className="mb-4 text-soft">Tell us whether each person uses what they learned. It helps us plan the follow-up.</p>{d.people.length ? <ul className="divide-y divide-line">{d.people.map((p: Row) => <Person key={p.id} p={p} url={url} onData={onData} />)}</ul> : <p className="text-soft">Nobody has been added yet.</p>}</section>
    {d.recommendations && <section className={block}><h2 className="mb-3 text-lg">What we recommend next</h2><p className="whitespace-pre-line">{d.recommendations}</p></section>}
    <section className={block}><h2 className="mb-4 text-lg">Sessions</h2><ul className="divide-y divide-line">{d.sessions.map((s: Row) => <li key={s.id} className="flex flex-wrap items-start justify-between gap-2 py-3 first:pt-0"><div><div className="font-semibold">{s.title}</div><div className="text-soft">{when(s)}</div>{s.topics.length > 0 && <div className="mt-0.5 text-[13px] text-soft">{s.held ? 'Taught: ' : 'Planned: '}{s.topics.join(', ')}</div>}</div><Badge value={s.held ? 'done' : 'draft'} text={s.held ? 'Held' : 'Planned'} /></li>)}</ul></section>
    {d.objectives && <section className={block}><h2 className="mb-3 text-lg">What the training covers</h2><p className="whitespace-pre-line">{d.objectives}</p></section>}</div>
}

function Person({ p, url, onData }: { p: Row; url: string; onData: (d: Row) => void }) {
  const [open, setOpen] = useState(false), [applying, setApplying] = useState(''), [note, setNote] = useState(''), [busy, setBusy] = useState(false), [message, setMessage] = useState('')
  const send = async (e: FormEvent) => { e.preventDefault(); setBusy(true); setMessage(''); try { onData(await api.post(`${url}/people/${p.id}/check`, { applying: +applying, note })); setOpen(false); setApplying(''); setNote('') } catch (x) { setMessage((x as Error).message) } finally { setBusy(false) } }
  return <li className="py-5 first:pt-0"><div className="flex flex-wrap items-start justify-between gap-3"><div><h3 className="font-bold">{p.name}</h3><p className="text-soft">{p.job_title}</p></div>{p.certified && <Badge value="done" text="Certified" />}</div>
    <div className="mt-3 grid gap-4 sm:grid-cols-2"><Checklist steps={p.steps} /><div>{(p.before != null || p.after != null) && <p>Average skill: {p.before != null && <>before <b>{p.before}</b>, </>}{p.after != null ? <>now <b>{p.after}</b></> : 'not marked after the training yet'} <span className="text-soft">out of 4. {levelName(3)} is 3.</span></p>}{p.improve && <p className="mt-2 whitespace-pre-line"><b>To work on:</b> {p.improve}</p>}
      <p className="mt-2 text-soft">{p.check ? `You said: uses it ${label(APPLYING.find(a => +a.value === p.check.applying)?.label.slice(3)).toLowerCase()}.${p.check.note ? ' ' + p.check.note : ''}` : 'You have not said yet whether they use it.'}</p>{!open && <Button className="mt-3" onClick={() => setOpen(true)}>{p.check ? 'Update' : 'Do they use it?'}</Button>}</div></div>
    {open && <form onSubmit={send} className="mt-4 space-y-3 rounded-md bg-page p-4"><label className="block font-semibold">Does {p.name} use what they learned?<select autoFocus required className="input mt-1.5 font-normal" value={applying} onChange={e => setApplying(e.target.value)}><option value="">Choose…</option>{APPLYING.map(o => <option key={o.value} value={o.value}>{o.label}</option>)}</select></label><label className="block font-semibold">What have you seen? <span className="font-normal text-soft">(optional)</span><textarea rows={3} maxLength={1000} className="input mt-1.5 font-normal" value={note} onChange={e => setNote(e.target.value)} /></label>{message && <p role="alert" className="font-medium text-[#8f2329]">{message}</p>}<div className="flex gap-2"><Button type="submit" kind="primary" className="h-12" disabled={busy}>{busy ? 'Sending…' : 'Send'}</Button><Button className="h-12" onClick={() => setOpen(false)}>Back</Button></div></form>}</li>
}
