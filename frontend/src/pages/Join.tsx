import { useState, type FormEvent, type ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link, useLocation, useSearchParams } from 'react-router-dom'
import { LocateFixed, Store, UserRoundCheck } from 'lucide-react'
import { api, ApiError, type Row } from '../lib/api'
import { byId, LISTS } from '../lib/format'
import { Brand } from '../lib/shell'
import { Button, Loaded } from '../lib/ui'

/** Public pages: no sign-in, and nothing here reads company data. */
export default function Join() {
  const { pathname } = useLocation(), [params] = useSearchParams(), given = params.get('from') ?? '', ref = params.get('ref') ?? '', from = ref ? 'referral' : LISTS.source.some(s => s.value === given) ? given : ''
  const q = useQuery({ queryKey: ['public'], queryFn: () => api.get('public/options'), staleTime: Infinity }), [sent, setSent] = useState(false), keep = ref ? '?ref=' + encodeURIComponent(ref) : from ? '?from=' + from : ''
  const kind = pathname.startsWith('/join/business') ? 'business' : pathname.startsWith('/join/consultant') ? 'consultant' : null
  return <div className="min-h-dvh"><header className="bg-navy px-4 py-4 sm:px-8"><Link to={'/join' + keep} onClick={() => setSent(false)}><Brand tagline="Kenya" /></Link></header>
    <main className="mx-auto max-w-2xl px-4 py-8">
      {sent ? <div className="panel p-6 sm:p-8"><h1 className="mb-3">Thank you, we have received it</h1><p>{kind === 'consultant' ? 'We will review your application and contact you by phone or email about the next step.' : 'Our team will contact you on the number you gave.'} If you have written to us before, we will use the details we already have.</p></div>
        : !kind ? <><h1>Work with Salons Assured</h1><p className="mt-2 mb-6 text-soft">Tell us which describes you.</p><div className="grid gap-4 sm:grid-cols-2"><Choice to={'/join/business' + keep} icon={Store} title="I own or run a business">Register your salon, barbershop or spa and ask for help with training, staff, systems or growth.</Choice><Choice to={'/join/consultant' + keep} icon={UserRoundCheck} title="I am a consultant or trainer">Apply to work with clients in the counties you can reach.</Choice></div></>
        : <Loaded q={q}>{d => { const notice = d.notices[kind === 'business' ? 'clients' : 'consultants']
          return !notice ? <div className="panel p-6"><h1 className="mb-2">This form is not open yet</h1><p>Please contact us directly for now.</p></div> : <Form key={kind} kind={kind} d={d} notice={notice} from={from} code={ref} onSent={() => { setSent(true); window.scrollTo(0, 0) }} /> }}</Loaded>}
    </main></div>
}
const Choice = ({ to, icon: Icon, title, children }: { to: string; icon: any; title: string; children: ReactNode }) => <Link to={to} className="panel block p-5 hover:border-rose"><Icon className="mb-3 text-rose-deep" aria-hidden /><h2 className="mb-1 text-lg">{title}</h2><p className="text-soft">{children}</p></Link>

function Form({ kind, d, notice, from, code, onSent }: { kind: 'business' | 'consultant'; d: Row; notice: Row; from: string; code: string; onSent: () => void }) {
  const [v, setV] = useState<Row>({ source: from, wants_contact: true, service_ids: [], specialisation_ids: [], counties_served: [], fee_unit: 'day' }), [errors, setErrors] = useState<Record<string, string[]>>({}), [message, setMessage] = useState(''), [busy, setBusy] = useState(false), [place, setPlace] = useState('')
  const set = (k: string, x: any) => { setV(o => ({ ...o, [k]: x })); setErrors(({ [k]: _, ...e }) => e) }
  const submit = async (e: FormEvent) => {
    e.preventDefault(); setBusy(true); setMessage(''); setErrors({})
    const f = new FormData()
    if (code && kind === 'business') f.append('ref', code.slice(0, 20))
    for (const [k, x] of Object.entries(v)) {
      if (Array.isArray(x)) x.forEach(i => f.append(k + '[]', i))
      else if (typeof x === 'boolean') f.append(k, x ? '1' : '0')
      else if (x != null && x !== '' && (k !== 'fee_unit' || v.expected_fee)) f.append(k, x)
    }
    try { await api.post('public/' + kind, f); onSent() }
    catch (err) { const x = err as ApiError; setErrors(x.errors); setMessage(Object.keys(x.errors).length ? 'Please check the answers marked in red.' : x.message); setBusy(false) }
  }
  const error = (k: string) => Object.entries(errors).find(([e]) => e === k || e.startsWith(k + '.'))?.[1][0]
  const note = (k: string, hint?: string) => (error(k) || hint) && <span id={k + '-h'} className={`mt-1 block text-[13px] ${error(k) ? 'font-semibold text-[#a3262f]' : 'text-soft'}`}>{error(k) ?? hint}</span>
  const head = (text: string, req?: boolean) => <span className="mb-1.5 block font-semibold">{text}{!req && <span className="font-normal text-soft"> (optional)</span>}</span>
  const input = (k: string, text: string, o: { req?: boolean; type?: string; hint?: string; half?: boolean; [k: string]: any } = {}) => { const { req, half, hint, ...rest } = o; return <label className={half ? '' : 'sm:col-span-2'}>{head(text, req)}<input className="input" required={req} aria-invalid={!!error(k)} aria-describedby={k + '-h'} value={v[k] ?? ''} onChange={e => set(k, e.target.value)} {...rest} />{note(k, hint)}</label> }
  const area = (k: string, text: string, req?: boolean, hint?: string) => <label className="sm:col-span-2">{head(text, req)}<textarea className="input" rows={3} required={req} maxLength={3000} value={v[k] ?? ''} onChange={e => set(k, e.target.value)} />{note(k, hint)}</label>
  const select = (k: string, text: string, opts: { value: string; label: string }[], req = true) => <label>{head(text, req)}<select className="input" required={req} value={v[k] ?? ''} onChange={e => set(k, e.target.value)}><option value="">Choose…</option>{opts.map(o => <option key={o.value} value={o.value}>{o.label}</option>)}</select>{note(k)}</label>
  const checks = (k: string, text: string, opts: { value: string; label: string }[], req?: boolean) => <fieldset className="sm:col-span-2"><legend>{head(text, req)}</legend><div className={`grid gap-2 sm:grid-cols-2 ${opts.length > 24 ? 'max-h-60 overflow-y-auto rounded-md border border-line p-3' : ''}`}>{opts.map(o => <label key={o.value} className="flex items-center gap-2.5 py-0.5"><input type="checkbox" className="size-5 shrink-0 accent-rose-deep" checked={v[k].includes(o.value)} onChange={e => set(k, e.target.checked ? [...v[k], o.value] : v[k].filter((x: string) => x !== o.value))} />{o.label}</label>)}</div>{note(k)}</fieldset>
  const tick = (k: string, text: ReactNode, req?: boolean) => <label className="flex items-start gap-2.5 py-1 sm:col-span-2"><input type="checkbox" className="mt-0.5 size-5 shrink-0 accent-rose-deep" required={req} checked={!!v[k]} onChange={e => set(k, e.target.checked)} /><span>{text}{note(k)}</span></label>
  const file = (k: string, text: string, req?: boolean, multiple?: boolean) => <label className="sm:col-span-2">{head(text, req)}<input type="file" className="input" required={req} multiple={multiple} accept=".pdf,.doc,.docx,.jpg,.jpeg,.png" onChange={e => set(k, multiple ? [...(e.target.files ?? [])].slice(0, 3) : e.target.files?.[0] ?? null)} />{note(k, multiple ? 'Up to 3 files, 5 MB each' : 'PDF, Word or photo, up to 5 MB')}</label>
  const locate = () => { setPlace('Finding your location…'); navigator.geolocation.getCurrentPosition(p => { setV(o => ({ ...o, latitude: p.coords.latitude.toFixed(6), longitude: p.coords.longitude.toFixed(6) })); setPlace('Location added') }, () => setPlace('Your location could not be read. You can leave this out.'), { enableHighAccuracy: true, timeout: 15000 }) }
  const group = (title: string, body: ReactNode) => <section className="panel p-5 sm:p-6"><h2 className="mb-4 text-lg">{title}</h2><div className="grid gap-x-4 gap-y-5 sm:grid-cols-2">{body}</div></section>
  return <form onSubmit={submit} className="space-y-5"><div><h1>{kind === 'business' ? 'Register your business' : 'Apply as a consultant or trainer'}</h1><p className="mt-1 text-soft">{kind === 'business' ? 'It takes about three minutes.' : 'Have your CV ready to upload.'}</p></div>
    {kind === 'business' ? <>
      {group('Your business', <>{input('business_name', 'Business name', { req: true })}{select('category', 'Type of business', LISTS.clientCategory)}{select('county', 'County', LISTS.county)}{input('town', 'Town', { req: true, half: true })}{input('subcounty', 'Subcounty', { half: true })}{input('employees', 'Number of staff', { type: 'number', min: 0, half: true })}{input('branches', 'Number of branches', { type: 'number', min: 0, half: true })}{input('instagram', 'Instagram name', {})}
        <div className="sm:col-span-2">{head('Map location')}<Button onClick={locate}><LocateFixed size={16} />Use where I am now</Button><span className="mt-1 block text-[13px] text-soft" aria-live="polite">{place || 'Only press this if you are at the business.'}</span></div></>)}
      {group('How we can help', <>{checks('service_ids', 'Services you are interested in', byId(d.services))}{area('challenges', 'What is your biggest challenge right now?')}{tick('wants_contact', 'Please contact me about this')}</>)}
      {group('Your details', <>{input('contact_name', 'Your name', { req: true, autoComplete: 'name' })}{input('phone', 'Phone', { req: true, type: 'tel', half: true, autoComplete: 'tel' })}{input('email', 'Email', { type: 'email', half: true, autoComplete: 'email' })}{select('source', 'How did you hear about us?', LISTS.source)}</>)}
    </> : <>
      {group('About you', <>{input('name', 'Full name', { req: true, autoComplete: 'name' })}{input('phone', 'Phone', { req: true, type: 'tel', half: true, autoComplete: 'tel' })}{input('email', 'Email', { req: true, type: 'email', half: true, autoComplete: 'email' })}{select('county', 'County you live in', LISTS.county)}{select('source', 'How did you hear about us?', LISTS.source)}{checks('counties_served', 'Counties you can work in', LISTS.county, true)}</>)}
      {group('Your work', <>{input('title', 'Professional title', { req: true, half: true, hint: 'For example, hair colour trainer' })}{input('years_experience', 'Years of experience', { req: true, type: 'number', min: 0, max: 60, half: true })}{checks('specialisation_ids', 'What you specialise in', byId(d.specialisations), true)}{area('experience', 'Your work experience', true)}{area('qualifications', 'Qualifications')}{input('portfolio_url', 'Link to your work', { type: 'url', placeholder: 'https://' })}{input('expected_fee', 'Expected fee (KES)', { type: 'number', min: 0, half: true })}{select('fee_unit', 'Fee is for each', LISTS.feeUnit, false)}</>)}
      {group('Documents', <>{file('cv', 'Your CV', true)}{file('certificates', 'Certificates', false, true)}</>)}
    </>}
    {group('Your privacy', <>{notice.draft && <p className="rounded-md bg-[#fdf0d5] px-3 py-2 text-[#77500a] sm:col-span-2">Test system: this notice is a draft and has not been approved.</p>}<details className="sm:col-span-2"><summary className="link cursor-pointer">Read how we use your details</summary><div className="mt-3 max-h-72 overflow-y-auto rounded-md border border-line p-4 whitespace-pre-line">{notice.body}</div></details>
      {tick('notice_read', 'I have read how my details will be used', true)}{kind === 'consultant' ? tick('future_roles', 'Keep my details for future roles (optional)') : <>{tick('marketing_phone', 'Send me news and offers by phone or WhatsApp (optional)')}{v.email && tick('marketing_email', 'Send me news and offers by email (optional)')}</>}</>)}
    <div className="hidden" aria-hidden><label>Company fax<input tabIndex={-1} autoComplete="off" value={v.company_fax ?? ''} onChange={e => set('company_fax', e.target.value)} /></label></div>
    {message && <p role="alert" className="rounded-md bg-[#fbe6e6] px-3 py-2 font-medium text-[#8f2329]">{message}</p>}
    <Button type="submit" kind="primary" disabled={busy} className="h-12 w-full">{busy ? 'Sending…' : kind === 'business' ? 'Register my business' : 'Send my application'}</Button></form>
}