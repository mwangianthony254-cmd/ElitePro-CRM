import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { api, type Row } from '../lib/api'
import { dateTime } from '../lib/format'
import { Badge, Button, Empty, Loaded, Panel, useAct } from '../lib/ui'

const STATE: Record<string, [string, string]> = { sent: ['approved', 'Sent'], pending: ['on_hold', 'Sending'], sending: ['on_hold', 'Sending'], failed: ['lost', 'Not sent'], logged: ['', 'Not sent: email not set up'] }

export function ProjectUpdates({ base, manage }: { base: string; manage: boolean }) {
  const q = useQuery({ queryKey: ['project-updates', base], queryFn: () => api.get(base + '/notifications') })
  const { act, busy } = useAct(), [message, setMessage] = useState('')
  return <Loaded q={q}>{d => {
    const contact = d.contacts.find((c: Row) => c.id === d.client_contact_id)
    const save = (change: Row) => act(() => api.put(base + '/notifications', { notify_line: d.notify_line, client_contact_id: d.client_contact_id, ...change }), 'Notification settings saved')
    return <div className="grid items-start gap-5 lg:grid-cols-2">
      <Panel title="Management line">
        <label className="flex items-start gap-3"><input type="checkbox" className="mt-0.5 size-4 accent-rose-deep" disabled={!manage || busy} checked={d.notify_line} onChange={e => save({ notify_line: e.target.checked })} /><span><span className="block font-semibold">Notify managers of every action on this project</span><span className="text-soft">Tasks, milestones, deliverables, comments, files, team and status. They see it under the bell.</span></span></label>
        <h3 className="mt-5 mb-1 font-semibold">Who is told</h3>
        {d.line.length ? <ol className="space-y-1">{d.line.map((u: Row, i: number) => <li key={u.id}>{i + 1}. {u.name}{i === 0 && <span className="text-soft"> (first in line)</span>}</li>)}</ol> : <p className="text-soft">Nobody yet. Give the project a manager first.</p>}
        <p className="mt-3 text-[13px] text-soft">The line starts with the project manager and follows “Reports to” in Settings, Users. Nobody is notified of their own actions.</p>
      </Panel>
      <Panel title="Client updates">
        <label className="mb-1.5 block font-semibold" htmlFor="update-contact">Email progress to</label>
        <select id="update-contact" className="input" disabled={!manage || busy} value={d.client_contact_id ?? ''} onChange={e => save({ client_contact_id: e.target.value ? +e.target.value : null })}><option value="">Nobody (off)</option>{d.contacts.map((c: Row) => <option key={c.id} value={c.id} disabled={!c.email}>{c.name}, {c.email ?? 'no email address'}</option>)}</select>
        <p className="mt-2 text-[13px] text-soft">Sent automatically when the project starts, goes on hold, enters review or is completed, when a milestone is completed, and when a deliverable is approved. Tasks, comments and cancellations are never sent.</p>
        {!d.email_ready && <p className="mt-3 rounded-md bg-[#fdf0d5] px-3 py-2 text-[#77500a]">Email is not set up on this system yet, so updates are recorded here but do not reach the client.</p>}
        {manage && contact && <form className="mt-5 border-t border-line pt-4" onSubmit={async e => { e.preventDefault(); if (await act(() => api.post(base + '/updates', { message }), d.email_ready ? 'Update is being sent' : 'Update recorded')) setMessage('') }}><label className="mb-1.5 block font-semibold" htmlFor="client-message">Write an update to {contact.name}</label><textarea id="client-message" className="input" rows={4} required maxLength={3000} value={message} onChange={e => setMessage(e.target.value)} /><Button type="submit" kind="primary" className="mt-2" disabled={busy || !message.trim()}>Send update</Button></form>}
      </Panel>
      <Panel title="Updates to the client" className="lg:col-span-2" action={<Button small disabled={q.isFetching} onClick={() => q.refetch()}>Refresh</Button>}>{d.updates.length ? <ul className="divide-y divide-line">{d.updates.map((u: Row) => <li key={u.id} className="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0"><div className="min-w-0"><p className="break-words whitespace-pre-line">{u.message}</p><div className="mt-1 text-[13px] text-soft">To {u.contact?.name ?? 'a removed contact'}, {u.author ? `written by ${u.author.name}` : 'automatic'}, {dateTime(u.sent_at ?? u.created_at)}</div></div><div className="flex items-center gap-2"><Badge value={STATE[u.status][0]} text={STATE[u.status][1]} />{manage && u.can_resend && d.email_ready && <Button small disabled={busy} onClick={() => act(() => api.post(`${base}/updates/${u.id}/resend`), 'Update is being sent')}>Send again</Button>}</div></li>)}</ul> : <Empty>No updates yet.</Empty>}</Panel>
    </div> }}</Loaded>
}