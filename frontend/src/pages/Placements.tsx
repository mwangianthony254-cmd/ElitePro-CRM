import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Plus } from 'lucide-react'
import { api, type Row } from '../lib/api'
import { byId, date, today } from '../lib/format'
import { Badge, Button, FilterBar, FormDialog, ListPanel, NewButton, Page, useDialog } from '../lib/ui'

/** People hired by clients through the company. Reports count them without their names. */
export default function Placements() {
  const { open, dialog } = useDialog(), form = (r?: Row) => open(c => <Form r={r} onClose={c} />)
  return <Page title="Placements" intro="People that clients hired through us. Record each one when they start, so that recruitment reports are complete." actions={<NewButton onClick={() => form()}><Plus size={16} />Record a placement</NewButton>}>
    <FilterBar search="Search name or job" filters={[{ name: 'state', label: 'Status', options: [{ value: 'employed', label: 'Still employed' }, { value: 'left', label: 'Left' }] }]} />
    <ListPanel path="placements" empty="No placements yet." cols={[{ head: 'Person', cell: r => <><span className="font-medium">{r.name}</span><div className="text-[13px] text-soft">{r.code}{r.phone && `, ${r.phone}`}</div></> }, { head: 'Job', cell: r => r.job_title }, { head: 'Client', cell: r => <Link className="link" to={'/clients/' + r.client.id}>{r.client.name}</Link> }, { head: 'Recruited by', cell: r => r.consultant?.name ?? '' }, { head: 'Started', cell: r => date(r.started_on) }, { head: 'Status', cell: r => (r.left_on && r.left_on <= today() ? <Badge value="inactive" text={'Left ' + date(r.left_on)} /> : <Badge value="active" text="Employed" />) }, { head: 'Actions', right: true, cell: r => !r.erased_at && <Button small onClick={() => form(r)}>Edit</Button> }]} />{dialog}</Page>
}

function Form({ r, onClose }: { r?: Row; onClose: () => void }) {
  const list = (key: string, url: string): any[] | undefined => useQuery({ queryKey: [key, 'choices', url], queryFn: () => api.get(url) }).data?.data
  const clients = list('clients', 'clients?per_page=200&kind=clients'), consultants = list('consultants', 'consultants?per_page=200&status=active'), projects = list('projects', 'projects?per_page=200')
  const with_ = (rows: any[] | undefined, own: Row | null | undefined) => (own && !rows?.some(x => x.id === own.id) ? [own, ...(rows ?? [])] : rows) as any[] | undefined
  return <FormDialog title={r ? `Edit ${r.name}` : 'Record a placement'} done="Placement saved" onClose={onClose} initial={r ?? { started_on: today() }} submit={v => (r ? api.put('placements/' + r.id, v) : api.post('placements', v))} fields={[{ name: 'client_id', label: 'Client', type: 'select', options: byId(with_(clients, r?.client)), required: true }, { name: 'name', label: 'Name of the person', required: true, half: true }, { name: 'job_title', label: 'Job', required: true, half: true }, { name: 'phone', label: 'Phone', type: 'tel', half: true }, { name: 'email', label: 'Email', type: 'email', half: true },
    { name: 'started_on', label: 'Started', type: 'date', required: true, half: true }, { name: 'left_on', label: 'Left', type: 'date', half: true }, { name: 'project_id', label: 'Recruitment project', type: 'select', options: v => byId(with_(projects, r?.project)?.filter(p => !p.client || String(p.client.id) === v.client_id)), half: true }, { name: 'consultant_id', label: 'Recruited by', type: 'select', options: byId(with_(consultants, r?.consultant)), half: true }, { name: 'note', label: 'Note', type: 'textarea' }]} />
}
