import { useState, type FormEvent } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useLocation } from 'react-router-dom'
import { Download } from 'lucide-react'
import { api, type Row } from '../lib/api'
import { date, dateTime } from '../lib/format'
import { Brand } from '../lib/shell'
import { Button, Loaded } from '../lib/ui'
import { Prices } from './Quotations'

const HEAD: Record<string, [string, string?]> = {
  sent: ['Your quotation', 'Read it, then accept it, ask for changes or decline.'], changes_requested: ['You asked for changes', 'We will contact you. You can still accept this quotation as it is.'], accepted: ['You accepted this quotation', 'Thank you. We will contact you about the next step.'], declined: ['You declined this quotation', 'Contact us if you change your mind.'],
  expired: ['This quotation has run out', 'Contact us and we will prepare a new one.'], replaced: ['We are preparing a new version', 'You will get a new link when it is ready.'], withdrawn: ['This quotation was withdrawn', 'Contact us if you did not expect this.'],
}
const PREPARING: [string, string?] = ['This quotation is being updated', 'Please check again later.']

/** What a client sees from the private link to their quotation. No account is needed. */
export default function QuotationLink() {
  const token = useLocation().pathname.split('/')[2] ?? '', url = 'public/quotations/' + token, q = useQuery({ queryKey: ['public', token], queryFn: () => api.get(url), retry: false })
  return <div className="min-h-dvh"><header className="bg-navy px-4 py-4 sm:px-8"><Brand tagline="Kenya" /></header><main className="mx-auto max-w-3xl px-4 py-8">
    {q.error ? <div className="panel p-6"><h1 className="mb-2">This link does not work</h1><p>{(q.error as any).status === 404 ? 'It may have expired or been copied incompletely. Please contact Salons Assured.' : q.error.message}</p></div> : <Loaded q={q}>{v => <Quotation v={v} url={url} token={token} />}</Loaded>}</main></div>
}

function Quotation({ v, url, token }: { v: Row; url: string; token: string }) {
  const qc = useQueryClient(), [mode, setMode] = useState(''), [note, setNote] = useState(''), [name, setName] = useState(v.name ?? ''), [agree, setAgree] = useState(false), [busy, setBusy] = useState(false), [message, setMessage] = useState('')
  const send = async (e: FormEvent) => { e.preventDefault(); setBusy(true); setMessage(''); try { qc.setQueryData(['public', token], await api.post(url + '/answer', mode === 'accepted' ? { answer: mode, name, agree } : { answer: mode, note })); setMode(''); setNote(''); window.scrollTo(0, 0) } catch (x) { setMessage((x as Error).message) } finally { setBusy(false) } }
  const [title, sub] = HEAD[v.stage] ?? PREPARING, buttons = (action: string) => <div className="mt-4 flex flex-wrap gap-2"><Button type="submit" kind="primary" className="h-12" disabled={busy}>{busy ? 'Sending…' : action}</Button><Button className="h-12" onClick={() => setMode('')}>Back</Button></div>
  return <div className="space-y-5"><div>{v.name && <p className="mb-1 text-soft">Hello {v.name},</p>}<h1>{title}</h1>{sub && <p className="mt-1 text-soft">{sub}</p>}</div>
    {v.items && <section className="panel space-y-6 p-5 sm:p-6">
      <div className="flex flex-wrap items-start justify-between gap-3"><div><h2 className="text-lg">{v.title}</h2><p className="mt-1 text-soft">{v.code}, for {v.business}</p>{v.can_answer && <p className="mt-1 font-semibold text-rose-deep">Valid until {date(v.valid_until)}</p>}</div><a className="link inline-flex min-h-10 items-center gap-2" href={`/api/${url}/pdf`}><Download size={16} />Download PDF</a></div>
      {v.scope && <div><h3 className="mb-1 font-bold">What we will do</h3><p className="whitespace-pre-line">{v.scope}</p></div>}
      <Prices r={v} />
      {v.terms && <div><h3 className="mb-1 font-bold">Terms</h3><p className="whitespace-pre-line">{v.terms}</p></div>}
      {v.answered_at && <p className="border-t border-line pt-4">{v.stage === 'accepted' ? 'Accepted' : 'Answered'}{v.answered_by && ` by ${v.answered_by}`}, {dateTime(v.answered_at)}.{v.answer_note && ` Your message: ${v.answer_note}`}</p>}
      {v.can_answer && <div className="border-t border-line pt-5">
        {!mode && <div className="grid gap-2 sm:grid-cols-3"><Button kind="primary" className="h-12" onClick={() => setMode('accepted')}>Accept</Button><Button className="h-12" onClick={() => setMode('changes_requested')}>Ask for changes</Button><Button className="h-12" onClick={() => setMode('declined')}>Decline</Button></div>}
        {mode === 'accepted' && <form onSubmit={send}><label className="block font-semibold">Your full name<input autoFocus required minLength={3} maxLength={255} autoComplete="name" className="input mt-1.5 font-normal" value={name} onChange={e => setName(e.target.value)} /></label><label className="mt-4 flex items-start gap-2"><input required type="checkbox" className="mt-0.5 size-5 shrink-0 accent-rose-deep" checked={agree} onChange={e => setAgree(e.target.checked)} />I accept this quotation and its terms for {v.business}.</label>{buttons('Accept the quotation')}</form>}
        {['changes_requested', 'declined'].includes(mode) && <form onSubmit={send}><label className="block font-semibold">{mode === 'declined' ? 'Why are you declining?' : 'What would you like us to change?'}<textarea autoFocus required rows={4} maxLength={1000} className="input mt-1.5 font-normal" value={note} onChange={e => setNote(e.target.value)} /></label>{buttons(mode === 'declined' ? 'Decline the quotation' : 'Send')}</form>}
      </div>}</section>}
    {message && <p role="alert" className="rounded-md bg-[#fbe6e6] px-3 py-2 font-medium text-[#8f2329]">{message}</p>}</div>
}
