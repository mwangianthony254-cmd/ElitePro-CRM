import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link, useNavigate } from 'react-router-dom'
import { QRCodeSVG } from 'qrcode.react'
import { Copy, Handshake, MapPin, Plus, Share2, Store, Users } from 'lucide-react'
import { api, type Row } from '../lib/api'
import { byId, label, LISTS } from '../lib/format'
import { useLookups, useSession } from '../lib/session'
import { Badge, Button, DataTable, Dialog, FilterBar, FormDialog, ListPanel, Loaded, NewButton, Page, Panel, Segments, StatCard, useDialog, useFilters, useToast } from '../lib/ui'
import { clientFields } from './Clients'

export default function Businesses() {
  const { can } = useSession(), look = useLookups(), nav = useNavigate(), { open, dialog } = useDialog(), { values, update } = useFilters(), list = values.view === 'list'
  const tiers = [...byId(look.tiers), { value: 'none', label: 'Not classified' }]
  return <Page title="Businesses" intro="Every salon, barbershop, spa and wellness business you know about, whether or not they are a client." actions={<><div className="lg:hidden"><Segments label="View" value={list ? 'list' : 'coverage'} onChange={v => update({ view: v })} items={[['coverage', 'By county'], ['list', 'List']]} /></div><Button onClick={() => open(c => <Share onClose={c} />)}><Share2 size={16} />Sign-up links</Button>
    {can('clients.manage') && <NewButton onClick={() => open(c => <FormDialog wide title="Map a business" intro="Only the name, category and status are required. Add the rest as you learn it." fields={clientFields(look, true)} initial={{ status: 'prospect', county: values.county }} done="Business added" onClose={c} submit={async v => nav('/clients/' + (await api.post('clients', v)).id)} />)}><Plus size={16} />Map a business</NewButton>}</>}>
    {list ? <><FilterBar search="Search name, town or training need" filters={[{ name: 'county', label: 'County', options: LISTS.county }, { name: 'tier_id', label: 'Tier', options: tiers }, { name: 'category', label: 'Category', options: LISTS.clientCategory }, { name: 'kind', label: 'Relationship', options: [{ value: 'prospects', label: 'Not a client yet' }, { value: 'clients', label: 'Clients' }] }, { name: 'service_category_id', label: 'Service needed', options: byId(look.service_categories) }]} />
      <ListPanel path="clients" empty="No businesses mapped yet." cols={[{ head: 'Business', cell: r => <><Link className="link" to={'/clients/' + r.id}>{r.name}</Link><div className="text-[13px] text-soft">{label(r.category)}</div></> }, { head: 'Place', cell: r => <>{r.county ?? 'Not set'}<div className="text-[13px] text-soft">{[r.town, r.subcounty].filter(Boolean).join(', ')}</div></> },
        { head: 'Contact', cell: r => <>{r.primary_contact?.name ?? 'None yet'}<div className="text-[13px] text-soft">{r.primary_contact?.phone}</div></> }, { head: 'Tier', cell: r => r.tier?.name ?? 'Not classified' }, { head: 'Training needs', cell: r => <div className="max-w-56">{r.training_needs ?? 'Not set'}</div> }, { head: 'Status', cell: r => <Badge value={r.status} /> }]} /></> : <Coverage />}
    {dialog}</Page>
}

function Coverage() {
  const q = useQuery({ queryKey: ['businesses', 'coverage'], queryFn: () => api.get('businesses/coverage') }), [show, setShow] = useState('all')
  return <Loaded q={q}>{d => { const t = d.totals, max = Math.max(1, ...d.tiers.map((x: Row) => x.value), d.untiered)
    const rows = d.counties.filter((c: Row) => show === 'all' || (show === 'gap' ? c.businesses > 0 && !c.consultants : !c.businesses)).sort((a: Row, b: Row) => b.businesses - a.businesses || a.name.localeCompare(b.name)).map((c: Row) => ({ ...c, id: c.name }))
    const to = (c: Row, extra = '') => `/businesses?view=list&county=${encodeURIComponent(c.name)}${extra}`
    return <div className="space-y-5"><div className="grid gap-4 sm:grid-cols-2 2xl:grid-cols-4">
      <StatCard icon={Store} tone="rose" name="Businesses mapped" value={t.businesses} note={t.elsewhere ? `${t.elsewhere} without a county` : 'All with a county'} to="/businesses?view=list" />
      <StatCard icon={MapPin} tone="navy" name="Counties reached" value={`${t.counties} of 47`} note="At least one business mapped" />
      <StatCard icon={Users} tone="blue" name="Not clients yet" value={t.prospects} note="Mapped prospects" to="/businesses?view=list&kind=prospects" />
      <StatCard icon={Handshake} tone="pale" name="Clients" value={t.clients} note={`${t.active} active now`} to="/clients" /></div>
      <div className="grid items-start gap-5 xl:grid-cols-3"><Panel flush className="xl:col-span-2" title="By county" action={<Segments label="Counties" value={show} onChange={setShow} items={[['all', 'All 47'], ['gap', 'No consultant'], ['none', 'Not mapped']]} />}>
        <DataTable rows={rows} empty={show === 'gap' ? 'Every mapped county has a consultant.' : 'Every county has been mapped.'} cols={[{ head: 'County', cell: c => c.businesses ? <Link className="link" to={to(c)}>{c.name}</Link> : c.name }, { head: 'Businesses', right: true, cell: c => c.businesses }, { head: 'Not clients yet', right: true, cell: c => c.prospects }, { head: 'Clients', right: true, cell: c => c.clients },
          { head: 'Consultants', right: true, cell: c => c.consultants ? <Link className="link" to={'/consultants?status=active&county=' + encodeURIComponent(c.name)}>{c.consultants}</Link> : c.businesses ? <span className="font-semibold text-[#8f2329]">None</span> : 0 }]} /></Panel>
        <Panel title="By tier"><ul className="space-y-3">{[...d.tiers, { id: 'none', name: 'Not classified', value: d.untiered }].map((x: Row) => <li key={x.id}><Link to={'/businesses?view=list&tier_id=' + x.id} className="block hover:underline"><span className="mb-1 flex justify-between"><span>{x.name}</span><b className="tabular-nums">{x.value}</b></span><span className="block h-1.5 overflow-hidden rounded-full bg-[#e3e8ee]"><span className={`block h-full rounded-full ${x.id === 'none' ? 'bg-[#9aa6b8]' : 'bg-series-1'}`} style={{ width: `${(100 * x.value) / max}%` }} /></span></Link></li>)}</ul></Panel></div></div> }}</Loaded>
}

const CHANNELS = LISTS.source.filter(s => ['website', 'instagram', 'tiktok', 'facebook', 'linkedin', 'google', 'whatsapp', 'qr_code', 'event'].includes(s.value))
function Share({ onClose }: { onClose: () => void }) {
  const [from, setFrom] = useState('instagram'), [page, setPage] = useState(''), toast = useToast(), url = `${location.origin}/join${page}?from=${from}`
  const copy = () => navigator.clipboard.writeText(url).then(() => toast('Link copied'), () => toast('Copy the link by hand.', true))
  return <Dialog title="Sign-up links" onClose={onClose}><p className="mb-4 text-soft">Use a different link in each place, so you can see which one brings paying clients.</p>
    <div className="grid gap-4 sm:grid-cols-2"><label className="font-semibold">Where you will share it<select className="input mt-1.5 font-normal" value={from} onChange={e => setFrom(e.target.value)}>{CHANNELS.map(c => <option key={c.value} value={c.value}>{c.label}</option>)}</select></label>
      <label className="font-semibold">Opens<select className="input mt-1.5 font-normal" value={page} onChange={e => setPage(e.target.value)}><option value="">A choice of both forms</option><option value="/business">Business registration</option><option value="/consultant">Consultant application</option></select></label></div>
    <div className="mt-5 flex flex-wrap items-center gap-5"><QRCodeSVG value={url} size={132} title="QR code for this link" /><div className="min-w-0 flex-1"><p className="font-medium break-all">{url}</p><Button className="mt-3" onClick={copy}><Copy size={16} />Copy link</Button></div></div></Dialog>
}