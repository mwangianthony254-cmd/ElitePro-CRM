import { useState, type FormEvent, type ReactNode } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useLocation } from 'react-router-dom'
import { Star } from 'lucide-react'
import { api, type Row } from '../lib/api'
import { day, time } from '../lib/format'
import { Brand } from '../lib/shell'
import { Button, Loaded } from '../lib/ui'

const HEAD: Record<string, [string, string?]> = {
  awaiting_client: ['Can we come at this time?', 'Please confirm, or tell us what would suit you better.'], confirmed: ['You have confirmed this visit', 'Thank you. You can still change your answer before it starts.'], reschedule_requested: ['You asked for another time', 'We will contact you with a new time.'], declined: ['You declined this visit', 'You can change your answer before it was due to start.'],
  past: ['This visit is due or under way', 'Contact us if nobody has arrived.'], working: ['The visit has started', 'We will ask for your approval when we have checked the report.'], approve: ['Are you happy with the work?', 'Read what was done, then tell us.'], decided: ['Thank you for your answer'], cancelled: ['This visit was cancelled', 'Contact us if you did not expect this.'], missed: ['This visit did not take place', 'We are sorry. We will contact you about a new time.'],
}

/** What a client sees from the private link in their message. No account is needed. */
export default function VisitLink() {
  const token = useLocation().pathname.split('/')[2] ?? '', url = 'public/visits/' + token, q = useQuery({ queryKey: ['public', token], queryFn: () => api.get(url), retry: false })
  return <div className="min-h-dvh"><header className="bg-navy px-4 py-4 sm:px-8"><Brand tagline="Kenya" /></header><main className="mx-auto max-w-2xl px-4 py-8">
    {q.error ? <div className="panel p-6"><h1 className="mb-2">This link does not work</h1><p>{(q.error as any).status === 404 ? 'It may have expired or been copied incompletely. Please contact Salons Assured.' : q.error.message}</p></div> : <Loaded q={q}>{v => <Visit v={v} url={url} token={token} />}</Loaded>}</main></div>
}

function Visit({ v, url, token }: { v: Row; url: string; token: string }) {
  const qc = useQueryClient(), [mode, setMode] = useState(''), [note, setNote] = useState(''), [rating, setRating] = useState(0), [busy, setBusy] = useState(false), [message, setMessage] = useState(''), [told, setTold] = useState(false)
  const send = async (path: string, body: Row) => { setBusy(true); setMessage(''); try { qc.setQueryData(['public', token], await api.post(`${url}/${path}`, body)); setMode(''); setNote(''); if (path === 'concern') setTold(true); else window.scrollTo(0, 0) } catch (e) { setMessage((e as Error).message) } finally { setBusy(false) } }
  const [title, sub] = HEAD[v.stage], when = `${day(v.starts_at)}, ${time(v.starts_at)} to ${time(v.ends_at)}`
  const ask = (path: string, body: Row, text: string, action: string) => <form className="mt-5" onSubmit={(e: FormEvent) => { e.preventDefault(); send(path, body) }}><label className="block font-semibold">{text}<textarea autoFocus required rows={4} maxLength={1000} className="input mt-1.5 font-normal" value={note} onChange={e => setNote(e.target.value)} /></label><div className="mt-3 flex flex-wrap gap-2"><Button type="submit" kind="primary" disabled={busy}>{busy ? 'Sending…' : action}</Button><Button onClick={() => setMode('')}>Back</Button></div></form>
  const line = (name: string, x: ReactNode) => x ? <div><dt className="text-[13px] text-soft">{name}</dt><dd className="mt-0.5 font-medium whitespace-pre-line">{x}</dd></div> : null
  return <div className="space-y-5"><div><p className="mb-1 text-soft">Hello {v.name},</p><h1>{title}</h1>{sub && <p className="mt-1 text-soft">{sub}</p>}</div>
    <section className="panel p-5 sm:p-6"><h2 className="text-lg">{v.title}</h2><p className="mt-1 text-base font-semibold text-rose-deep">{when}</p><dl className="mt-4 space-y-3">{line('Business', v.business)}{line('Consultant', [v.consultant, v.consultant_title].filter(Boolean).join(', '))}{line('Where', v.mode === 'remote' ? 'Online or by phone' : 'At your business')}{line('What it covers', v.details)}{line('What you will get', v.expected)}{line('What is needed', v.resources)}</dl>
      {v.answer_note && ['reschedule_requested', 'declined'].includes(v.stage) && <p className="mt-4 border-t border-line pt-4">Your message: {v.answer_note}</p>}
      {v.can.answer && !mode && <div className="mt-6 grid gap-2 sm:grid-cols-3">{v.stage !== 'confirmed' && <Button kind="primary" className="h-12" disabled={busy} onClick={() => send('answer', { answer: 'confirmed' })}>Confirm</Button>}{v.stage !== 'reschedule_requested' && <Button className="h-12" onClick={() => setMode('reschedule_requested')}>Ask for another time</Button>}{v.stage !== 'declined' && <Button className="h-12" onClick={() => setMode('declined')}>Decline</Button>}</div>}
      {mode === 'reschedule_requested' && ask('answer', { answer: mode, note }, 'Which days and times suit you?', 'Send')}{mode === 'declined' && ask('answer', { answer: mode, note }, 'Why are you declining?', 'Decline the visit')}</section>
    {v.report && <section className="panel p-5 sm:p-6"><h2 className="mb-4 text-lg">What was done</h2><dl className="space-y-3">{line('Time at your business', v.report.arrived && v.report.left && `${time(v.report.arrived)} to ${time(v.report.left)}`)}{line('Work done', v.report.activities)}{line('Topics covered', v.report.topics)}{line('People who attended', v.report.attendees)}{line('Recommendations', v.report.recommendations)}{line('Follow-up', v.report.follow_up)}</dl>
      {v.can.decide && <div className="mt-6 border-t border-line pt-5"><fieldset><legend className="font-semibold">How was it? <span className="font-normal text-soft">(optional)</span></legend><div className="mt-2 flex gap-1">{[1, 2, 3, 4, 5].map(n => <button key={n} type="button" aria-label={`${n} out of 5`} aria-pressed={rating === n} onClick={() => setRating(rating === n ? 0 : n)} className="grid size-11 place-items-center rounded-md hover:bg-rose-pale"><Star size={28} className={n <= rating ? 'fill-rose-deep text-rose-deep' : 'text-[#8a95a8]'} /></button>)}</div></fieldset>
        {!mode ? <div className="mt-5 grid gap-2 sm:grid-cols-3"><Button kind="primary" className="h-12" disabled={busy} onClick={() => send('decide', { decision: 'approved', rating: rating || null })}>Approve</Button><Button className="h-12" onClick={() => setMode('partial')}>Approve only part</Button><Button className="h-12" onClick={() => setMode('rejected')}>Do not accept</Button></div>
          : (mode === 'partial' || mode === 'rejected') && ask('decide', { decision: mode, comment: note, rating: rating || null }, mode === 'partial' ? 'Which part was not done?' : 'What went wrong?', 'Send')}</div>}
      {v.decision && <p className="mt-5 border-t border-line pt-4 font-semibold">{{ approved: 'You approved this work.', partial: 'You approved part of this work.', rejected: 'You did not accept this work. We will contact you.' }[v.decision as string]}</p>}</section>}
    {message && <p role="alert" className="rounded-md bg-[#fbe6e6] px-3 py-2 font-medium text-[#8f2329]">{message}</p>}
    {told ? <p role="status" className="panel p-5">We have your message and will contact you.</p> : mode === 'concern' ? <section className="panel px-5 pb-5">{ask('concern', { details: note }, 'What is your concern?', 'Send')}</section> : <p className="text-soft">Something else on your mind? <button className="link" onClick={() => { setMode('concern'); setNote('') }}>Raise a concern</button></p>}</div>
}
