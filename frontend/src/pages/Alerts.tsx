import { useQuery } from '@tanstack/react-query'
import { api, query } from '../lib/api'
import { AlertRow } from '../lib/alerts'
import { Button, Empty, Loaded, Page, Segments, useAct, useFilters } from '../lib/ui'

export default function Alerts() {
  const { values, update } = useFilters(), { act, busy } = useAct(), unread = values.show === 'unread', page = +(values.page ?? 1)
  const q = useQuery({ queryKey: ['alerts', unread, page], queryFn: () => api.get('alerts?' + query({ unread, page })), placeholderData: (p: any) => p })
  return <Page title="Notifications" intro="Visits, complaints, new enquiries and applications for you, and actions on projects in your line. Project notifications are turned on in each project's Updates tab." actions={<><Segments label="Show" value={unread ? 'unread' : 'all'} onChange={v => update({ show: v === 'unread' ? v : '' })} items={[['all', 'All'], ['unread', 'Unread']]} /><Button disabled={busy || !q.data?.unread} onClick={() => act(() => api.post('alerts/read'), 'All marked as read')}>Mark all as read</Button></>}>
    <div className="panel max-w-3xl p-2"><Loaded q={q}>{d => <>{d.data.length ? <ul className="divide-y divide-line">{d.data.map((a: any) => <li key={a.id}><AlertRow a={a} /></li>)}</ul> : <Empty>{unread ? 'You have read everything.' : 'No notifications yet.'}</Empty>}
      {d.last_page > 1 && <div className="flex items-center justify-between border-t border-line p-3"><span className="text-soft">Page {d.current_page} of {d.last_page}</span><div className="flex gap-2"><Button small disabled={page === 1} onClick={() => update({ page: page - 1 })}>Newer</Button><Button small disabled={page >= d.last_page} onClick={() => update({ page: page + 1 })}>Older</Button></div></div>}</>}</Loaded></div>
  </Page>
}