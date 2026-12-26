import { useEffect, useRef, useState, type ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link, NavLink, useLocation, useNavigate } from 'react-router-dom'
import { ChevronDown, FileUp, LogOut, Menu, FileSignature, Plus, Receipt, Search, Store, UserPlus, UserRoundCheck, UserRoundCog, X } from 'lucide-react'
import { api, query, type Row } from './api'
import { AlertRow, BellIcon, useLatest } from './alerts'
import { useSession } from './session'
import { Avatar, useToast } from './ui'

const QUICK: [string, string, any, string][] = [
  ['/leads?new=1', 'Add lead', UserPlus, 'leads.manage'], ['/clients?new=1', 'Add client', Store, 'clients.manage'], ['/quotations?new=1', 'New quotation', FileSignature, 'quotations.manage'], ['/finance?new=1', 'New invoice', Receipt, 'finance.manage'],
  ['/documents?new=1', 'Upload document', FileUp, 'documents.manage'], ['/consultants?new=1', 'Register consultant', UserRoundCheck, 'consultants.manage'],
]
const SOURCES: [string, string, string, (r: Row) => [string, string]][] = [
  ['clients', 'Clients', 'clients.view', r => [r.name, '/clients/' + r.id]], ['leads', 'Leads', 'leads.view', r => [r.business_name, '/leads?open=' + r.id]],
  ['projects', 'Projects', 'projects.view', r => [r.name, '/projects/' + r.id]], ['consultants', 'Consultants', 'consultants.view', r => [r.name, '/consultants/' + r.id]],
]

/** The company mark. Its navy half is drawn in white because it always sits on navy here. */
const Mark = () => <svg viewBox="9 10 46 46" className="size-9 shrink-0" aria-hidden><path fill="#fff" d="M18 11h8l6 7.5 6-7.5h8v2.5l-13 18h-2l-13-18zM54 20 34.5 33 54 46v-8.5l-7-5 7-5z" /><path fill="var(--color-rose)" d="M10 20 29.5 33 10 46v-8.5l7-5-7-5zM18 55h8l6-7.5 6 7.5h8v-2.5l-13-18h-2l-13 18z" /></svg>
/** Pages inside a section: the address-bar setting they use, then value, name and who may see it. The first is the default. */
const SUB: Record<string, [string, [string, string, string?][]]> = {
  '/leads': ['view', [['pipeline', 'Pipeline'], ['board', 'Board'], ['list', 'All leads'], ['calendar', 'Consultations']]],
  '/businesses': ['view', [['coverage', 'By county'], ['list', 'All businesses']]],
  '/visits': ['view', [['week', 'Weekly plan'], ['attention', 'Needs attention'], ['list', 'All visits'], ['packages', 'Support packages', 'projects.view_all']]],
  '/training': ['tab', [['classes', 'Classes'], ['courses', 'Courses'], ['consultants', 'Consultant standards', 'training.manage']]],
  '/retention': ['tab', [['attention', 'Needs attention'], ['followups', 'Follow-ups'], ['referrals', 'Referrals'], ['referrers', 'Referrers'], ['points', 'Points']]],
  '/quality': ['tab', [['complaints', 'Complaints'], ['consultants', 'Consultants']]],
  '/projects': ['view', [['list', 'All projects'], ['board', 'Board'], ['calendar', 'Calendar'], ['timeline', 'Timeline']]],
  '/quotations': ['status', [['', 'All quotations'], ['pending_approval', 'To approve'], ['sent', 'Waiting for answer'], ['accepted', 'Accepted']]],
  '/finance': ['status', [['', 'All invoices'], ['open', 'Open'], ['overdue', 'Overdue'], ['paid', 'Paid']]],
  '/pay': ['tab', [['people', 'Consultants'], ['earnings', 'Earnings'], ['payments', 'Payments'], ['agreements', 'Agreements']]],
  '/payroll': ['tab', [['runs', 'Monthly payroll'], ['staff', 'Employees'], ['rates', 'Rates']]],
  '/privacy': ['tab', [['requests', 'Requests'], ['consent', 'Consent'], ['retention', 'Retention'], ['notices', 'Privacy notices']]],
  '/settings': ['tab', [['users', 'Users', 'users.manage'], ['roles', 'Roles and permissions', 'users.manage'], ['lists', 'Lists', 'settings.manage'], ['tiers', 'Business tiers', 'settings.manage'], ['questions', 'Assessment form', 'settings.manage'], ['audit', 'Audit log', 'audit.view']]],
}
function SubMenu({ section, onGo }: { section: string; onGo: () => void }) {
  const { can } = useSession(), { pathname, search } = useLocation(), [param, all] = SUB[section], items = all.filter(i => !i[2] || can(i[2]))
  const current = pathname === section ? new URLSearchParams(search).get(param) ?? items[0]?.[0] : null
  return <ul className="my-1 ml-5 border-l border-white/15 pl-2">{items.map(([value, text]) => <li key={value}><Link to={value ? `${section}?${param}=${value}` : section} onClick={onGo} aria-current={current === value ? 'page' : undefined} className={`flex min-h-8 items-center rounded-md px-3 text-[13px] ${current === value ? 'bg-white/10 font-semibold text-white' : 'text-[#b3bdd2] hover:text-white'}`}>{text}</Link></li>)}</ul>
}

export const Brand = ({ tagline = 'Operations' }: { tagline?: string }) => <div className="flex items-center gap-3"><Mark />
  <div><div className="text-[17px] leading-tight font-bold tracking-tight whitespace-nowrap text-white">Salons Assured</div><div className="text-xs text-rose-light">{tagline}</div></div></div>

/** Closes a popup when the person clicks elsewhere, tabs away or presses Escape. */
function usePopup() {
  const [open, setOpen] = useState(false), box = useRef<HTMLDivElement>(null)
  useEffect(() => {
    if (!open) return
    const away = (e: Event) => { if (!box.current?.contains(e.target as Node)) setOpen(false) }
    const key = (e: KeyboardEvent) => { if (e.key === 'Escape') setOpen(false) }
    document.addEventListener('pointerdown', away); document.addEventListener('focusin', away); document.addEventListener('keydown', key)
    return () => { document.removeEventListener('pointerdown', away); document.removeEventListener('focusin', away); document.removeEventListener('keydown', key) }
  }, [open])
  return { open, setOpen, box }
}
const POPUP = 'absolute z-40 mt-2 rounded-lg border border-line bg-white p-1.5 text-ink shadow-lg'
const ITEM = 'flex min-h-10 w-full items-center gap-3 rounded-md px-3 font-medium hover:bg-rose-pale'

function GlobalSearch({ shortcut, onGo }: { shortcut?: boolean; onGo?: () => void }) {
  const { can } = useSession(), nav = useNavigate(), { open, setOpen, box } = usePopup(), input = useRef<HTMLInputElement>(null)
  const [text, setText] = useState(''), [term, setTerm] = useState('')
  useEffect(() => { const t = setTimeout(() => setTerm(text.trim()), 250); return () => clearTimeout(t) }, [text])
  useEffect(() => {
    if (!shortcut) return
    const key = (e: KeyboardEvent) => { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k' && !document.querySelector('dialog[open]')) { e.preventDefault(); input.current?.focus() } }
    document.addEventListener('keydown', key); return () => document.removeEventListener('keydown', key)
  }, [shortcut])
  const sources = SOURCES.filter(s => can(s[2]))
  const q = useQuery({ queryKey: ['search', term], enabled: term.length > 1, queryFn: () => Promise.all(sources.map(async ([path, title, , read]) => ({ title, rows: (await api.get(`${path}?${query({ search: term, per_page: 4 })}`)).data.map(read) as [string, string][] }))) })
  const groups = (q.data ?? []).filter(g => g.rows.length), ready = term === text.trim() && !!q.data
  const go = () => { setOpen(false); setText(''); onGo?.() }
  if (!sources.length) return null
  return <div ref={box} className="relative w-full max-w-md">
    <form role="search" onSubmit={e => { e.preventDefault(); if (ready && groups.length) { nav(groups[0].rows[0][1]); go() } }}>
      <Search size={17} className="absolute top-3 left-3 text-soft" aria-hidden />
      <input ref={input} type="search" aria-label="Search all records" className="input h-10 border-line pl-10 lg:pr-16" placeholder={`Search ${sources.map(s => s[0]).join(', ')}`} value={text} onFocus={() => setOpen(true)} onChange={e => { setText(e.target.value); setOpen(true) }} />
      {shortcut && !text && <kbd className="pointer-events-none absolute top-2 right-2 rounded bg-page px-2 py-1 font-sans text-xs text-soft">Ctrl K</kbd>}
    </form>
    {open && text.trim().length > 1 && <div className={`${POPUP} inset-x-0 max-h-[70dvh] overflow-y-auto`} aria-live="polite">
      {q.error ? <p className="p-3">{q.error.message}</p> : !ready ? <p className="p-3 text-soft">Searching…</p> : !groups.length ? <p className="p-3 text-soft">Nothing matches “{term}”.</p>
        : groups.map(g => <div key={g.title}><div className="px-3 pt-2 pb-1 text-xs font-semibold text-soft">{g.title}</div>{g.rows.map(([name, to]) => <Link key={to} to={to} onClick={go} className={ITEM}><Avatar name={name} className="size-7 text-[10px]" /><span className="truncate">{name}</span></Link>)}</div>)}</div>}
  </div>
}

function Alerts() {
  const q = useLatest(), { open, setOpen, box } = usePopup(), unread = q.data?.unread ?? 0, name = unread ? `Notifications, ${unread} unread` : 'Notifications'
  return <><Link to="/notifications" aria-label={name} className="grid size-10 place-items-center lg:hidden"><BellIcon unread={unread} /></Link>
    <div ref={box} className="relative hidden lg:block"><button aria-label={name} aria-expanded={open} onClick={() => { setOpen(!open); if (!open) q.refetch() }} className="grid size-10 place-items-center rounded-full hover:bg-page"><BellIcon unread={unread} /></button>
      {open && <div className={`${POPUP} right-0 max-h-[75dvh] w-96 overflow-y-auto`}><div className="px-3 py-2 font-bold">Notifications</div>{q.data?.data.length ? q.data.data.map((a: Row) => <AlertRow key={a.id} a={a} onGo={() => setOpen(false)} />) : <p className="px-3 pb-3 text-soft">{q.error?.message ?? (q.data ? 'No notifications yet.' : 'Loading…')}</p>}<Link to="/notifications" onClick={() => setOpen(false)} className="link block border-t border-line px-3 pt-3 pb-2">See all notifications</Link></div>}</div></>
}

export function Shell({ nav: items, children }: { nav: [string, string, any, string[]][]; children: ReactNode }) {
  const { me, can, setMe } = useSession(), toast = useToast(), { pathname } = useLocation(), nav = useNavigate()
  const [open, setOpen] = useState(false), add = usePopup(), user = usePopup(), quick = QUICK.filter(a => can(a[3]))
  useEffect(() => { setOpen(false); window.scrollTo(0, 0) }, [pathname])
  const out = async () => { try { await api.post('logout'); nav('/login'); setMe(null) } catch (e) { toast((e as Error).message, true) } }
  return <div className="lg:pl-60">
    <a href="#main" className="sr-only focus:not-sr-only focus:fixed focus:z-50 focus:bg-white focus:p-3">Skip to content</a>
    <header className="sticky top-0 z-30 flex h-14 items-center justify-between gap-4 bg-navy px-4 text-white lg:h-[72px] lg:border-b lg:border-line lg:bg-white lg:px-8 lg:text-ink">
      <div className="lg:hidden"><Brand /></div>
      <div className="hidden flex-1 lg:block"><GlobalSearch shortcut /></div>
      <div className="flex items-center gap-1 lg:order-last lg:contents">{['projects.view_all', 'leads.view', 'consultants.view', 'visits.view', 'marketing.view', 'reports.view'].some(can) && <Alerts />}<button className="grid size-10 place-items-center lg:hidden" aria-label={open ? 'Close menu' : 'Open menu'} aria-expanded={open} onClick={() => setOpen(!open)}>{open ? <X /> : <Menu />}</button></div>
      <div className="hidden items-center gap-5 lg:flex">
        {quick.length > 0 && <div ref={add.box} className="relative"><button aria-label="Add a record" aria-expanded={add.open} onClick={() => add.setOpen(!add.open)} className="grid size-10 place-items-center rounded-full bg-rose-deep text-white shadow-md hover:bg-rose-dark"><Plus size={21} /></button>
          {add.open && <div className={`${POPUP} right-0 w-56`}>{quick.map(([to, text, Icon]) => <Link key={to} to={to} onClick={() => add.setOpen(false)} className={ITEM}><Icon size={17} className="text-rose-deep" aria-hidden />{text}</Link>)}</div>}</div>}
        <div ref={user.box} className="relative border-l border-line pl-5"><button aria-expanded={user.open} aria-label={`Account menu for ${me!.name}`} onClick={() => user.setOpen(!user.open)} className="flex items-center gap-3 text-left"><Avatar name={me!.name} className="size-9 text-xs" /><span><span className="block max-w-44 truncate font-semibold">{me!.name}</span><span className="block max-w-44 truncate text-[13px] text-soft">{me!.role?.name}</span></span><ChevronDown size={16} className="text-soft" aria-hidden /></button>
          {user.open && <div className={`${POPUP} right-0 w-52`}><Link to="/account" onClick={() => user.setOpen(false)} className={ITEM}><UserRoundCog size={17} className="text-rose-deep" aria-hidden />Your account</Link><button onClick={out} className={ITEM}><LogOut size={17} className="text-rose-deep" aria-hidden />Sign out</button></div>}</div>
      </div>
    </header>
    <aside className={`sidebar fixed inset-y-0 left-0 z-20 w-60 flex-col pt-14 text-white lg:z-30 lg:flex lg:pt-0 ${open ? 'flex' : 'hidden'}`}>
      <div className="hidden h-[72px] shrink-0 items-center border-b border-white/10 px-5 lg:flex"><Brand /></div>
      <div className="px-4 pt-4 lg:hidden"><GlobalSearch onGo={() => setOpen(false)} /></div>
      <div className="flex-1 overflow-y-auto px-4 py-3 [scrollbar-color:#3b4f7a_transparent] [scrollbar-width:thin]">
        <nav aria-label="Main" className="space-y-0.5">{items.map(([to, text, Icon]) => <div key={to}><NavLink to={to} className={({ isActive }) => `flex min-h-10 items-center gap-3 rounded-md px-3 font-medium ${isActive ? 'bg-linear-to-r from-rose-deep to-[#7d3a56] text-white' : 'text-[#d9deea] hover:bg-white/8 hover:text-white'}`}><Icon size={18} aria-hidden />{text}</NavLink>{SUB[to] && (pathname === to || pathname.startsWith(to + "/")) && <SubMenu section={to} onGo={() => setOpen(false)} />}</div>)}</nav>
        {quick.length > 0 && <section aria-label="Quick actions" className="mt-5 rounded-lg border border-white/10 bg-white/5 p-2 pb-1.5"><h2 className="px-2 pt-1 pb-1.5 text-[13px]">Quick actions</h2>{quick.map(([to, text, Icon]) => <Link key={to} to={to} onClick={() => setOpen(false)} className="flex min-h-9 items-center gap-3 rounded-md px-2 text-[13px] text-[#d9deea] hover:bg-white/8 hover:text-white"><Icon size={16} aria-hidden />{text}</Link>)}</section>}
      </div>
      <div className="flex items-center gap-2 border-t border-white/10 p-4 lg:hidden"><Link to="/account" className="min-w-0 flex-1 hover:underline"><div className="truncate font-semibold">{me!.name}</div><div className="truncate text-[13px] text-[#b3bdd2]">{me!.role?.name}</div></Link><button aria-label="Sign out" title="Sign out" onClick={out} className="grid size-9 place-items-center rounded-md hover:bg-white/10"><LogOut size={18} /></button></div>
    </aside>
    {open && <button aria-label="Close menu" className="fixed inset-0 z-10 bg-navy/40 lg:hidden" onClick={() => setOpen(false)} />}
    <main id="main">{children}</main>
  </div>
}