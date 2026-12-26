import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Upload } from 'lucide-react'
import { api, query, toForm, type Row } from '../lib/api'
import { byId, date, fileSize, isPast, label, LISTS } from '../lib/format'
import { useSession } from '../lib/session'
import { Button, Confirm, DataTable, Dialog, FilterBar, FormDialog, ListPanel, Loaded, NewButton, Page, Panel, useDialog, type Col, type Field } from '../lib/ui'

const FIELDS: Field[] = [{ name: 'title', label: 'Title', required: true }, { name: 'category', label: 'Category', type: 'select', options: LISTS.document, required: true, half: true }, { name: 'expires_at', label: 'Expires', type: 'date', half: true }]
const FILE: Field = { name: 'file', label: 'File', type: 'file', required: true, hint: 'PDF, Office, image, text or zip file, up to 20 MB' }

function useDocs() {
  const { can } = useSession(), d = useDialog(), manage = can('documents.manage')
  const add = (link: Row = {}, extra: Field[] = []) => d.open(c => <FormDialog title="Upload a document" action="Upload" done="Document uploaded" onClose={c} fields={[...FIELDS, ...extra, FILE]} submit={v => api.post('documents', toForm({ ...link, ...v }))} />)
  const cols: Col[] = [{ head: 'Document', cell: r => <><button className="link text-left" onClick={() => d.open(c => <Detail id={r.id} onClose={c} manage={manage} />)}>{r.title}</button><div className="text-[13px] text-soft">{label(r.category)}</div></> },
    { head: 'Belongs to', cell: r => r.project ? <Link className="hover:underline" to={'/projects/' + r.project.id}>{r.project.name}</Link> : r.client ? <Link className="hover:underline" to={'/clients/' + r.client.id}>{r.client.name}</Link> : r.consultant ? r.consultant.name : 'Company' },
    { head: 'Version', cell: r => r.latest_version?.version }, { head: 'Updated', cell: r => <>{date(r.latest_version?.created_at)}<div className="text-[13px] text-soft">{r.latest_version?.uploader?.name}</div></> },
    { head: 'Expires', cell: r => (r.expires_at ? <span className={isPast(r.expires_at) ? 'font-semibold text-[#8f2329]' : ''}>{date(r.expires_at)}</span> : 'Never') }, { head: 'File', right: true, cell: r => <a className="link" href={`/api/documents/${r.id}/download`}>Download</a> }]
  return { add, cols, manage, dialog: d.dialog }
}
function Detail({ id, onClose, manage }: { id: number; onClose: () => void; manage: boolean }) {
  const q = useQuery({ queryKey: ['document', id], queryFn: () => api.get('documents/' + id) }), { open, dialog } = useDialog()
  return <Dialog wide title={q.data?.title ?? 'Document'} onClose={onClose}><Loaded q={q}>{d => <><p className="mb-4 text-soft">{label(d.category)}{d.expires_at && `, expires ${date(d.expires_at)}`}</p>
    {manage && <div className="mb-4 flex flex-wrap gap-2"><Button small onClick={() => open(c => <FormDialog title="Edit details" done="Document saved" onClose={c} fields={FIELDS} initial={d} submit={v => api.put('documents/' + id, v)} />)}>Edit details</Button>{d.owner_type !== 'project_deliverable' && <><Button small onClick={() => open(c => <FormDialog title="Upload a new version" action="Upload" done="New version uploaded" onClose={c} fields={[FILE]} submit={v => api.post(`documents/${id}/versions`, toForm(v))} />)}>New version</Button><Button small kind="danger" onClick={() => open(c => <Confirm title={`Delete "${d.title}"?`} action="Delete document" onClose={() => { c(); onClose() }} run={() => api.del('documents/' + id)}>It will no longer be available to anyone in the system.</Confirm>)}>Delete</Button></>}</div>}
    <DataTable rows={d.versions} cols={[{ head: 'Version', cell: v => v.version }, { head: 'File', cell: v => <span className="break-all">{v.original_name}</span> }, { head: 'Size', cell: v => fileSize(v.size) }, { head: 'Uploaded', cell: v => <>{date(v.created_at)}<div className="text-[13px] text-soft">{v.uploader?.name}</div></> }, { head: 'Download', right: true, cell: v => <a className="link" href={`/api/documents/${id}/download/${v.version}`}>Download</a> }]} /></>}</Loaded>{dialog}</Dialog>
}
export function DocumentList({ link, canAdd = true }: { link: Row; canAdd?: boolean }) {
  const { add, cols, manage, dialog } = useDocs(), qs = query({ ...link, per_page: 200 }), q = useQuery({ queryKey: ['documents', qs], queryFn: () => api.get('documents?' + qs) })
  return <Panel flush title="Documents" action={manage && canAdd && <Button small onClick={() => add(link)}>Upload</Button>}><Loaded q={q}>{d => <DataTable rows={d.data} cols={cols} empty="No documents yet." />}</Loaded>{dialog}</Panel>
}
export default function Documents() {
  const { add, cols, manage, dialog } = useDocs(), { can } = useSession()
  const clients = byId(useQuery({ queryKey: ['clients', 'options'], enabled: can('clients.view'), queryFn: () => api.get('clients?per_page=200'), staleTime: 60_000 }).data?.data)
  return <Page title="Documents" intro="You only see files your role and projects allow. Every download is recorded." actions={manage && <NewButton onClick={() => add({}, [{ name: 'client_id', label: 'Client', type: 'select', options: clients, hint: 'Leave empty for a company document. Upload project files from the project page.' }])}><Upload size={16} />Upload</NewButton>}>
    <FilterBar search="Search by title" filters={[{ name: 'category', label: 'Category', options: [...LISTS.document, { value: 'deliverable', label: 'Deliverable' }] }, ...(clients.length ? [{ name: 'client_id', label: 'Client', options: clients }] : []), { name: 'expiring', label: 'Expiry', options: [{ value: '1', label: 'Expired or within 30 days' }] }]} /><ListPanel path="documents" cols={cols} empty="No documents yet." />{dialog}</Page>
}
