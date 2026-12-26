import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useParams } from 'react-router-dom'
import { api, type Row } from '../lib/api'
import { date, dateTime } from '../lib/format'
import { Learner } from '../lib/learning'
import { Badge, Bar, DataTable, Loaded, Page } from '../lib/ui'

/** A consultant's own courses. */
export default function MyLearning() {
  const { id } = useParams(), qc = useQueryClient(), url = 'my-learning' + (id ? '/' + id : ''), q = useQuery({ queryKey: ['my-learning', id ?? 'all'], queryFn: () => api.get(url) })
  if (id) return <Loaded q={q}>{d => <Page back={<Link className="link" to="/my-learning">All my courses</Link>} title={d.title} intro={d.business}><Learner d={d} url={url} certificate={'/api/certificates/' + d.certificate?.id} onData={x => qc.setQueryData(['my-learning', id], x)} /></Page>}</Loaded>
  return <Page title="My learning" intro="Courses you take. Those marked as required keep you ready for client work."><div className="panel"><Loaded q={q}>{rows => <DataTable rows={rows} empty="You have no courses yet." cols={[{ head: 'Course', cell: r => <><Link className="link" to={'/my-learning/' + r.id}>{r.title}</Link><div className="text-[13px] text-soft">{r.class ? r.starts_at ? `Class, starts ${dateTime(r.starts_at)}` : 'Class' : 'Study in your own time'}</div></> }, { head: 'Required', cell: r => (r.required ? 'Yes' : '') },
    { head: 'Progress', cell: r => (r.certified_at || !r.steps.length ? '' : <Bar value={Math.round((100 * r.steps.filter((s: Row) => s.done).length) / r.steps.length)} />) }, { head: 'Status', cell: r => (r.certified_at ? <Badge value={r.valid ? 'done' : 'expired'} text={r.valid ? 'Certified' : 'Run out'} /> : <Badge value={r.status === 'cancelled' ? 'cancelled' : 'in_progress'} />) }, { head: 'Valid until', cell: r => (r.certified_at ? r.expires_on ? date(r.expires_on) : 'No end date' : '') }]} />}</Loaded></div></Page>
}
