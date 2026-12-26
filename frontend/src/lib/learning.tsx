import { useState, type FormEvent, type ReactNode } from 'react'
import { CheckCircle2, Circle, Download, ExternalLink } from 'lucide-react'
import { api, type Row } from './api'
import { date, dateTime, fileSize, time } from './format'
import { Badge, Button } from './ui'

export const LEVELS = [{ value: '1', label: 'Not yet' }, { value: '2', label: 'With help' }, { value: '3', label: 'Meets the standard' }, { value: '4', label: 'Above the standard' }]
export const levelName = (n?: number | null) => LEVELS.find(l => +l.value === n)?.label
export const APPLYING = [{ value: '5', label: '5, always' }, { value: '4', label: '4, mostly' }, { value: '3', label: '3, sometimes' }, { value: '2', label: '2, rarely' }, { value: '1', label: '1, not at all' }]

export const Checklist = ({ steps }: { steps: Row[] }) => <ul className="space-y-2.5">{steps.map(s => <li key={s.key} className="flex gap-2.5">{s.done ? <CheckCircle2 size={20} className="mt-0.5 shrink-0 text-[#17603a]" aria-label="Done" /> : <Circle size={20} className="mt-0.5 shrink-0 text-[#8a97a8]" aria-label="Not done" />}<div><div className="font-medium">{s.name}</div><div className="text-[13px] text-soft">{s.detail}</div></div></li>)}</ul>
export const Links = ({ links, files, base }: { links: Row[]; files: Row[]; base: string }) => <ul className="divide-y divide-line">
  {links.map((l, i) => <li key={i} className="py-2.5"><a className="link inline-flex min-h-8 items-center gap-2" href={l.url} target="_blank" rel="noreferrer noopener"><ExternalLink size={16} aria-hidden />{l.title}</a></li>)}
  {files.map(f => <li key={f.id} className="py-2.5"><a className="link inline-flex min-h-8 items-center gap-2" href={`/api/${base}/files/${f.id}`}><Download size={16} aria-hidden />{f.title}</a><span className="ml-2 text-[13px] text-soft">{fileSize(f.size)}</span></li>)}</ul>
const Block = ({ title, children }: { title: string; children: ReactNode }) => <section className="panel p-5 sm:p-6"><h2 className="mb-4 text-lg">{title}</h2>{children}</section>
const Wrong = ({ children }: { children: string }) => (children ? <p role="alert" className="rounded-md bg-[#fbe6e6] px-3 py-2 font-medium text-[#8f2329]">{children}</p> : null)
export const when = (s: Row) => `${dateTime(s.starts_at)} to ${s.starts_at.slice(0, 10) === s.ends_at.slice(0, 10) ? time(s.ends_at) : dateTime(s.ends_at)}`

/** One person's course: what to learn, the exam, the assignment and the certificate. */
export function Learner({ d, url, certificate, onData }: { d: Row; url: string; certificate: string; onData: (d: Row) => void }) {
  const next = d.sessions.find((s: Row) => new Date(s.ends_at) > new Date())
  return <div className="space-y-5">
    {d.cancelled && <Wrong>This training was cancelled. Please contact Salons Assured.</Wrong>}
    {d.certificate && <section className="panel flex flex-wrap items-center justify-between gap-4 p-5 sm:p-6"><div><h2 className="text-lg">You have your certificate</h2><p className="mt-1 text-soft">{d.certificate.no}, {date(d.certificate.on)}{d.certificate.expires_on && `. Valid until ${date(d.certificate.expires_on)}`}</p></div><a className="inline-flex h-12 items-center gap-2 rounded-md bg-rose-deep px-5 font-semibold text-white hover:bg-rose-dark" href={certificate}><Download size={17} aria-hidden />Download certificate</a></section>}
    <div className="grid gap-5 lg:grid-cols-2">
      {!d.certificate && d.steps.length > 0 && <Block title="What you need for your certificate"><Checklist steps={d.steps} /></Block>}
      {d.sessions.length > 0 && <Block title="Schedule">{d.place && <p className="mb-3 text-soft">{d.place}{d.trainer && `, with ${d.trainer}`}</p>}<ul className="divide-y divide-line">{d.sessions.map((s: Row) => <li key={s.id} className="flex flex-wrap items-start justify-between gap-2 py-3 first:pt-0"><div><div className="font-semibold">{s.title}</div><div className="text-soft">{when(s)}</div>{s.topics.length > 0 && <div className="mt-0.5 text-[13px] text-soft">{s.topics.join(', ')}</div>}</div>{s.attendance ? <Badge value={s.attendance === 'absent' ? 'missed' : 'done'} text={{ present: 'You came', late: 'You came late', absent: 'You were absent' }[s.attendance as string]} /> : s === next && <Badge value="in_progress" text="Next" />}</li>)}</ul></Block>}
    </div>
    {(d.summary || d.objectives) && <Block title="About this course">{d.summary && <p className="whitespace-pre-line">{d.summary}</p>}{d.objectives && <><h3 className="mt-4 mb-1 font-bold">What you will be able to do</h3><p className="whitespace-pre-line">{d.objectives}</p></>}{d.equipment && <><h3 className="mt-4 mb-1 font-bold">What you need</h3><p className="whitespace-pre-line">{d.equipment}</p></>}</Block>}
    {(d.links.length > 0 || d.files.length > 0) && <Block title="Videos and documents"><Links links={d.links} files={d.files} base={url} /></Block>}
    {d.topics.length > 0 && <Block title="Topics"><div className="divide-y divide-line">{d.topics.map((t: Row) => <details key={t.id} className="py-3 first:pt-0"><summary className="cursor-pointer font-semibold">{t.name}{t.level && <span className="ml-2"><Badge value={t.level >= 3 ? 'done' : 'review'} text={levelName(t.level)} /></span>}</summary><div className="mt-2 space-y-2">{t.content && <p className="whitespace-pre-line">{t.content}</p>}{t.standard && <p><b>The standard:</b> {t.standard}</p>}{t.practical && <p className="text-soft">You practise this in a demonstration.</p>}{!t.content && !t.standard && !t.practical && <p className="text-soft">Covered in class.</p>}</div></details>)}</div></Block>}
    {d.improve && <Block title="What to work on"><p className="whitespace-pre-line">{d.improve}</p></Block>}
    {d.assignment && <Assignment d={d} url={url} onData={onData} />}
    {d.exam && <Exam key={d.exam.tries_left} d={d} url={url} onData={onData} />}
  </div>
}

function Assignment({ d, url, onData }: { d: Row; url: string; onData: (d: Row) => void }) {
  const a = d.assignment, [text, setText] = useState(a.mine ?? ''), [busy, setBusy] = useState(false), [message, setMessage] = useState('')
  const send = async (e: FormEvent) => { e.preventDefault(); setBusy(true); setMessage(''); try { onData(await api.post(url + '/assignment', { text })) } catch (x) { setMessage((x as Error).message) } finally { setBusy(false) } }
  return <Block title="Assignment"><p className="whitespace-pre-line">{a.text}</p>
    {a.feedback && <p className="mt-4 rounded-md bg-page px-4 py-3 whitespace-pre-line"><b>Feedback:</b> {a.feedback}</p>}
    {a.status === 'approved' ? <><p className="mt-4 font-semibold text-[#17603a]">Your assignment was approved.</p><p className="mt-2 whitespace-pre-line text-soft">{a.mine}</p></>
      : <form onSubmit={send} className="mt-4 space-y-3"><label className="block font-semibold">Your work<textarea className="input mt-1.5 font-normal" rows={7} required minLength={20} maxLength={10000} value={text} onChange={e => setText(e.target.value)} /></label>{a.status === 'submitted' && <p className="text-soft">We have your work and will give feedback. You can still change it.</p>}<Wrong>{message}</Wrong><Button type="submit" kind="primary" className="h-12" disabled={busy || d.cancelled || text === a.mine}>{busy ? 'Sending…' : a.status ? 'Send again' : 'Send my work'}</Button></form>}</Block>
}

function Exam({ d, url, onData }: { d: Row; url: string; onData: (d: Row) => void }) {
  const x = d.exam, [answers, setAnswers] = useState<Record<string, number>>({}), [open, setOpen] = useState(false), [busy, setBusy] = useState(false), [message, setMessage] = useState('')
  const send = async (e: FormEvent) => { e.preventDefault(); setBusy(true); setMessage(''); try { onData(await api.post(url + '/exam', { answers })) } catch (err) { setMessage((err as Error).message); setBusy(false) } }
  return <Block title="Exam">{x.passed ? <p className="font-semibold text-[#17603a]">You passed with {x.score}%.</p> : <>
    <p>You need {x.pass_mark}% to pass.{x.score != null && ` Your best score so far is ${x.score}%.`} {x.tries_left ? `You have ${x.tries_left} ${x.tries_left === 1 ? 'try' : 'tries'} left.` : 'You have used every try. Ask your trainer for another one.'}</p>
    {x.questions && !open && <Button kind="primary" className="mt-4 h-12" onClick={() => setOpen(true)}>Start the exam</Button>}
    {x.questions && open && <form onSubmit={send} className="mt-5 space-y-6">{x.questions.map((q: Row, i: number) => <fieldset key={q.id}><legend className="mb-2 font-semibold">{i + 1}. {q.question}</legend><div className="space-y-1">{q.options.map((o: string, n: number) => <label key={n} className="flex min-h-10 items-center gap-2.5"><input type="radio" required name={'q' + q.id} className="size-5 shrink-0 accent-rose-deep" checked={answers[q.id] === n} onChange={() => setAnswers(a => ({ ...a, [q.id]: n }))} />{o}</label>)}</div></fieldset>)}<Wrong>{message}</Wrong><Button type="submit" kind="primary" className="h-12" disabled={busy}>{busy ? 'Marking…' : 'Send my answers'}</Button></form>}</>}</Block>
}
