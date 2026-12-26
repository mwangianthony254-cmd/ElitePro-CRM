import { useQuery } from '@tanstack/react-query'
import { api, type Row } from './api'
import { date, label, LISTS, today } from './format'
import { useSession } from './session'
import { Button, Dialog, FormDialog, Loaded, useDialog } from './ui'

/** What one person has been told and has agreed to. */
export function Consents({ type, id, erased }: { type: 'lead' | 'client_contact' | 'consultant'; id: number; erased?: boolean }) {
  const { can } = useSession(), { open, dialog } = useDialog(), path = `consents/${type}/${id}`, visible = can('consents.manage') || can('privacy.view')
  const q = useQuery({ queryKey: ['consents', type, id], queryFn: () => api.get(path), enabled: visible })
  if (!visible) return null
  const add = () => open(c => <FormDialog title="Record consent" done="Consent recorded" onClose={c} initial={{ given_on: today() }} submit={v => api.post(path, v)} intro="Record only what the person clearly agreed to, or that you gave them the privacy notice."
    fields={[{ name: 'purpose', label: 'What for', type: 'select', required: true, options: LISTS.consent.filter(o => type === 'consultant' || !['future_roles', 'fieldwork_location'].includes(o.value)) }, { name: 'given_on', label: 'Date', type: 'date', required: true, half: true }, { name: 'channel', label: 'How', type: 'select', options: LISTS.consentChannel, required: true, half: true }, { name: 'evidence', label: 'Proof', type: 'textarea', hint: 'For example, where the signed form or message is kept.' }]} />)
  const withdraw = (r: Row) => open(c => <FormDialog title={`Withdraw: ${label(r.purpose)}`} action="Withdraw consent" done="Consent withdrawn" onClose={c} fields={[{ name: 'withdrawal_note', label: 'Note' }]} submit={v => api.post(`consents/${r.id}/withdraw`, v)} />)
  return <><Loaded q={q}>{d => d.length ? <ul className="divide-y divide-line">{d.map((r: Row) => <li key={r.id} className="flex items-start justify-between gap-3 py-2.5 first:pt-0"><div><span className={r.withdrawn_at ? 'text-soft line-through' : 'font-medium'}>{label(r.purpose)}</span><div className="text-[13px] text-soft">{date(r.given_on)}, {label(r.channel).toLowerCase()}{r.purpose === 'privacy_notice' && r.notice && `, version ${r.notice.version}`}{r.withdrawn_at && `. Withdrawn ${date(r.withdrawn_at)}`}{r.evidence && <div>{r.evidence}</div>}</div></div>
    {can('consents.manage') && !erased && !r.withdrawn_at && r.purpose !== 'privacy_notice' && <Button small kind="quiet" onClick={() => withdraw(r)}>Withdraw</Button>}</li>)}</ul> : <p className="text-soft">Nothing recorded yet.</p>}</Loaded>
    {can('consents.manage') && !erased && <Button small className="mt-3" onClick={add}>Record consent</Button>}{dialog}</>
}

export const ConsentDialog = ({ name, onClose, ...p }: { name: string; onClose: () => void; type: 'lead' | 'client_contact' | 'consultant'; id: number }) => <Dialog title={`Consent: ${name}`} onClose={onClose}><Consents {...p} /></Dialog>
