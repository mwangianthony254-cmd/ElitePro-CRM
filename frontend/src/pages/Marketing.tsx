import { useQuery } from '@tanstack/react-query'
import { Link, useNavigate } from 'react-router-dom'
import { Plus } from 'lucide-react'
import { api, type Row } from '../lib/api'
import { byId, label, LISTS, today } from '../lib/format'
import { useSession } from '../lib/session'
import { Badge, Bar, FilterBar, FormDialog, ListPanel, NewButton, Page, useDialog } from '../lib/ui'

export default function Marketing() {
  const { can } = useSession(), { open, dialog } = useDialog(), nav = useNavigate(), manage = can('marketing.manage')
  return <Page title="Digital marketing" intro="Each account holds the plan, content and results for one client, or for the company itself." actions={manage && <NewButton onClick={() => open(c => <AccountForm onClose={c} onSaved={id => nav('/marketing/' + id)} />)}><Plus size={16} />New account</NewButton>}>
    <FilterBar search="Search accounts" filters={[{ name: 'status', label: 'Status', options: [{ value: 'active', label: 'Active' }, { value: 'ended', label: 'Ended' }] }]} />
    <ListPanel path="marketing" empty={manage ? 'No accounts yet. Add one for each client whose marketing you run.' : 'You have no marketing accounts yet. Your manager gives them to you.'} cols={[{ head: 'Account', cell: r => <><Link className="link" to={'/marketing/' + r.id}>{r.name}</Link><div className="text-[13px] text-soft">{r.client?.name ?? 'Our own marketing'}</div></> }, { head: 'Channels', cell: r => r.channels.map(label).join(', ') }, { head: 'Who does the work', cell: r => r.consultant?.name ?? r.user?.name ?? 'Nobody yet' },
      { head: 'This week', cell: r => (r.week.promised ? <><Bar value={Math.floor((100 * r.week.published) / r.week.promised)} /><div className="text-[13px] text-soft">{r.week.published} of {r.week.promised} published</div></> : '') }, { head: 'Missing', right: true, cell: r => (r.week.behind ? <b className="text-[#8f2329]">{r.week.behind}</b> : 0) }, { head: 'To approve', right: true, cell: r => r.waiting }, { head: 'Status', cell: r => <Badge value={r.status} /> }]} />{dialog}</Page>
}

export function AccountForm({ a, onClose, onSaved }: { a?: Row; onClose: () => void; onSaved?: (id: number) => void }) {
  const o = useQuery({ queryKey: ['marketing', 'options'], queryFn: () => api.get('marketing/options') }).data
  const who = a?.consultant_id ? 'consultant' : a?.user_id ? 'staff' : ''
  return <FormDialog wide title={a ? 'Edit the account' : 'New marketing account'} action={a ? 'Save' : 'Create account'} done={a ? 'Account saved' : undefined} onClose={onClose} initial={a ? { ...a, who } : { starts_on: today(), channels: ['instagram'] }}
    submit={async v => { const d = { ...v, consultant_id: v.who === 'consultant' ? v.consultant_id : null, user_id: v.who === 'staff' ? v.user_id : null, client_approves: v.client_approves ?? false, quotas: a?.quotas ?? [] }; const r = a ? await api.put('marketing/' + a.id, d) : await api.post('marketing', d); onSaved?.(r.id) }}
    fields={[{ name: 'name', label: 'Name', required: true, hint: 'For example, Lulu Nail Studio social media' }, { name: 'client_id', label: 'Client', type: 'select', options: byId(o?.clients), half: true, hint: 'Leave empty for our own marketing.' }, { name: 'who', label: 'Who does the work', type: 'select', options: [{ value: 'consultant', label: 'A consultant' }, { value: 'staff', label: 'A member of staff' }], half: true }, { name: 'consultant_id', label: 'Consultant', type: 'select', options: byId(o?.consultants), required: true, show: v => v.who === 'consultant' }, { name: 'user_id', label: 'Member of staff', type: 'select', options: byId(o?.staff), required: true, show: v => v.who === 'staff' },
      { name: 'starts_on', label: 'Starts', type: 'date', required: true, half: true }, { name: 'ends_on', label: 'Ends', type: 'date', half: true }, { name: 'channels', label: 'Channels', type: 'checks', options: LISTS.channels }, { name: 'client_approves', label: 'The client approves content before it is published', type: 'checkbox', show: v => !!v.client_id }, { name: 'monthly_ad_budget', label: 'Advert budget each month (KES)', type: 'number', half: true }, { name: 'mood_board_url', label: 'Link to the mood board', type: 'url', half: true },
      { name: 'brand', label: 'Brand assessment', type: 'textarea', heading: 'Strategy', hint: 'How the brand looks and sounds today, and what should change.' }, { name: 'audience', label: 'Target audience', type: 'textarea' }, { name: 'strategy', label: 'Strategy', type: 'textarea', rows: 5 }]} />
}
