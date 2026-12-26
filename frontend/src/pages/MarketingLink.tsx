import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useLocation } from 'react-router-dom'
import { api, type Row } from '../lib/api'
import { date, dateTime, kes, label } from '../lib/format'
import { Delivery, number, pieces, RESULTS } from '../lib/marketing'
import { Brand } from '../lib/shell'
import { Button, Loaded, Panel } from '../lib/ui'

/** What a client sees from the private link to their marketing. No account is needed. */
export default function MarketingLink() {
  const token = useLocation().pathname.split('/')[2] ?? '', url = 'public/marketing/' + token, q = useQuery({ queryKey: ['public', token], queryFn: () => api.get(url), retry: false })
  return <div className="min-h-dvh"><header className="bg-navy px-4 py-4 sm:px-8"><Brand tagline="Kenya" /></header><main className="mx-auto max-w-3xl px-4 py-8">
    {q.error ? <div className="panel p-6"><h1 className="mb-2">This link does not work</h1><p>{(q.error as any).status === 404 ? 'It may have been closed or copied incompletely. Please contact Salons Assured.' : q.error.message}</p></div> : <Loaded q={q}>{v => <Marketing v={v} url={url} token={token} />}</Loaded>}</main></div>
}

function Marketing({ v, url, token }: { v: Row; url: string; token: string }) {
  const of = (s: string) => v.items.filter((i: Row) => i.status === s), waiting = of('waiting'), next = of('approved'), done = [...of('published')].reverse()
  return <div className="space-y-5"><div><p className="mb-1 text-soft">Hello {v.name},</p><h1>{waiting.length ? (waiting.length === 1 ? 'One piece of content is waiting' : `${waiting.length} pieces of content are waiting`) : 'Your marketing is up to date'}</h1><p className="mt-1 text-soft">{v.title}, for {v.business}. {v.client_approves ? 'Nothing is published until you approve it.' : 'Our team approves content before it is published.'}</p></div>
    {v.staff && v.client_approves && <p className="rounded-md bg-[#fdf0d5] px-4 py-3 text-[#77500a]">You are signed in as staff, so you can look but not answer for the client.</p>}
    {waiting.map((i: Row) => <Content key={i.id} i={i} url={url}>{v.client_approves && !v.staff && <Answer i={i} url={url} token={token} />}</Content>)}
    {v.delivery.length > 0 && <Panel title="This month so far"><Delivery rows={v.delivery} /></Panel>}
    {next.length > 0 && <Panel title="Coming up"><ul className="divide-y divide-line">{next.map((i: Row) => <li key={i.id} className="py-2.5 first:pt-0"><div className="font-semibold">{i.title}</div><div className="text-[13px] text-soft">{label(i.channel)}, {dateTime(i.planned_at)}</div></li>)}</ul></Panel>}
    {done.length > 0 && <Panel title="Published in the last two weeks"><ul className="divide-y divide-line">{done.map((i: Row) => <li key={i.id} className="flex flex-wrap items-center justify-between gap-2 py-2.5 first:pt-0"><div><div className="font-semibold">{i.title}</div><div className="text-[13px] text-soft">{label(i.channel)}, {pieces(i.published_quantity, i.kind)}, {dateTime(i.published_at)}</div></div>{i.url ? <a className="link" href={i.url} target="_blank" rel="noreferrer">See it</a> : i.files.length > 0 && <a className="link" href={`/api/${url}/content/${i.id}/files/${i.files.at(-1).id}`}>See the proof</a>}</li>)}</ul></Panel>}
    {v.results.length > 0 && <Panel title="Results"><ul className="divide-y divide-line">{v.results.map((r: Row) => <li key={r.id} className="py-3 first:pt-0"><div className="font-semibold">{label(r.channel)}</div><div className="text-[13px] text-soft">{date(r.starts_on)} to {date(r.ends_on)}</div><dl className="mt-2 grid grid-cols-2 gap-x-6 gap-y-2 sm:grid-cols-4">{[...RESULTS.filter(([k]) => r[k] != null).map(([k, n]) => [n, number(r[k])]), ...(r.review_score ? [['Google rating', r.review_score]] : []), ...(r.ad_spend != null ? [['Spent on adverts', kes(r.ad_spend)]] : [])].map(([k, n]) => <div key={k}><dt className="text-[13px] text-soft">{k}</dt><dd className="font-semibold">{n}</dd></div>)}</dl></li>)}</ul></Panel>}</div>
}

const Content = ({ i, url, children }: { i: Row; url: string; children: React.ReactNode }) => <section className="panel space-y-4 p-5 sm:p-6"><div><h2 className="text-lg">{i.title}</h2><p className="mt-0.5 text-soft">{label(i.channel)}, {pieces(i.quantity, i.kind)}, planned for {dateTime(i.planned_at)}</p></div>
  {i.caption && <p className="whitespace-pre-line">{i.caption}</p>}{(i.draft_url || i.files.length > 0) && <ul className="space-y-1">{i.draft_url && <li><a className="link" href={i.draft_url} target="_blank" rel="noreferrer">Open the design or video</a></li>}{i.files.map((f: Row) => <li key={f.id}><a className="link break-all" href={`/api/${url}/content/${i.id}/files/${f.id}`}>{f.name}</a></li>)}</ul>}{children}</section>

function Answer({ i, url, token }: { i: Row; url: string; token: string }) {
  const qc = useQueryClient(), [change, setChange] = useState(false), [note, setNote] = useState(''), [busy, setBusy] = useState(false), [message, setMessage] = useState('')
  const send = async (decision: string) => { setBusy(true); setMessage(''); try { qc.setQueryData(['public', token], await api.post(`${url}/content/${i.id}/decide`, { decision, note })) } catch (x) { setMessage((x as Error).message); setBusy(false) } }
  return <div className="border-t border-line pt-4">{change ? <form onSubmit={e => { e.preventDefault(); send('changes') }}><label className="block font-semibold">What should we change?<textarea autoFocus required rows={3} maxLength={1000} className="input mt-1.5 font-normal" value={note} onChange={e => setNote(e.target.value)} /></label><div className="mt-3 flex flex-wrap gap-2"><Button type="submit" kind="primary" className="h-12" disabled={busy}>Send</Button><Button className="h-12" onClick={() => setChange(false)}>Back</Button></div></form>
    : <div className="flex flex-wrap gap-2"><Button kind="primary" className="h-12" disabled={busy} onClick={() => send('approved')}>Approve</Button><Button className="h-12" onClick={() => setChange(true)}>Ask for changes</Button></div>}{message && <p role="alert" className="mt-3 rounded-md bg-[#fbe6e6] px-3 py-2 font-medium text-[#8f2329]">{message}</p>}</div>
}
