import { useQuery } from '@tanstack/react-query'
import { Link, useNavigate } from 'react-router-dom'
import { Plus } from 'lucide-react'
import { api } from '../lib/api'
import { byId, date, options } from '../lib/format'
import { useSession } from '../lib/session'
import { Badge, Button, FilterBar, FormDialog, ListPanel, Page, useDialog } from '../lib/ui'

export const useClientOptions = () => byId(useQuery({ queryKey: ['clients', 'options'], queryFn: () => api.get('clients?per_page=200'), staleTime: 60_000 }).data?.data)

export default function Assessments() {
  const { can } = useSession(), { open, dialog } = useDialog(), nav = useNavigate(), clients = useClientOptions()
  return <Page title="Business assessments" intro="Score a client across people, systems, growth and client experience, then turn the gaps into an action plan." actions={can('assessments.manage') && <Button kind="primary" onClick={() => open(c => <FormDialog title="Start an assessment" action="Start" onClose={c} initial={{ title: 'Business assessment' }} fields={[{ name: 'client_id', label: 'Client', type: 'select', options: clients, required: true }, { name: 'title', label: 'Title', required: true }]} submit={async v => nav('/assessments/' + (await api.post('assessments', v)).id)} />)}><Plus size={16} />Start assessment</Button>}>
    <FilterBar search="Search assessments" filters={[{ name: 'status', label: 'Status', options: options(['in_progress', 'completed']) }]} />
    <ListPanel path="assessments" empty="No assessments yet." cols={[{ head: 'Assessment', cell: r => <><Link className="link" to={'/assessments/' + r.id}>{r.title}</Link><div className="text-[13px] text-soft">{r.code}</div></> }, { head: 'Client', cell: r => <Link className="hover:underline" to={'/clients/' + r.client?.id}>{r.client?.name}</Link> }, { head: 'Assessor', cell: r => r.assessor?.name }, { head: 'Status', cell: r => <Badge value={r.status} /> }, { head: 'Answered', cell: r => `${r.answered_count} of ${r.responses_count}` }, { head: 'Completed', cell: r => (r.completed_at ? date(r.completed_at) : '') }, { head: 'Score', right: true, cell: r => (r.scores ? r.scores.overall + '%' : '') }]} />{dialog}</Page>
}
