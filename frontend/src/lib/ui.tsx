import { createContext, Fragment, useCallback, useContext, useEffect, useId, useRef, useState, type ButtonHTMLAttributes, type ReactNode } from 'react'
import { useIsFetching, useQuery, useQueryClient, type UseQueryResult } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight, Search, X } from 'lucide-react'
import { Link, useSearchParams } from 'react-router-dom'
import { api, ApiError, query, type Row } from './api'
import { label } from './format'

// ---- Buttons, badges and layout ---------------------------------------------
const styles = {
  primary: 'bg-rose-deep text-white hover:bg-rose-dark border-rose-deep',
  plain: 'bg-white text-ink border-[#b8c3d0] hover:bg-page',
  danger: 'bg-white text-[#a3262f] border-[#d9a0a4] hover:bg-[#fdf3f3]',
  quiet: 'border-transparent text-ink hover:bg-[#e9eef3]',
}
export function Button({ kind = 'plain', className = '', small, ...p }: ButtonHTMLAttributes<HTMLButtonElement> & { kind?: keyof typeof styles; small?: boolean }) {
  return <button type="button" {...p} className={`inline-flex items-center justify-center gap-2 rounded-md border font-semibold whitespace-nowrap transition-colors disabled:opacity-50 ${small ? 'min-h-8 px-2.5 text-[13px]' : 'min-h-10 px-4'} ${styles[kind]} ${className}`} />
}

/** The page's create button. A link ending in ?new=1 opens the same form once the page's data has loaded. */
export function NewButton({ onClick, children }: { onClick: () => void; children: ReactNode }) {
  const [params, set] = useSearchParams(), wanted = params.has('new'), fetching = useIsFetching(), latest = useRef(onClick)
  latest.current = onClick
  useEffect(() => {
    if (!wanted || fetching) return
    const t = setTimeout(() => { set(p => { p.delete('new'); return p }, { replace: true }); latest.current() }, 80)
    return () => clearTimeout(t)
  }, [wanted, fetching])
  return <Button kind="primary" onClick={onClick}>{children}</Button>
}

const avatarTones = ['bg-rose-deep', 'bg-navy', 'bg-[#2f5597]', 'bg-[#6b4a7d]', 'bg-[#b0566e]', 'bg-[#46557a]']
export function Avatar({ name, className = 'size-8 text-[11px]' }: { name: string; className?: string }) {
  const words = name.split(/\s+/).filter(w => /^[\p{L}\d]/u.test(w)), tone = [...name].reduce((n, c) => n + c.charCodeAt(0), 0) % avatarTones.length
  return <span aria-hidden className={`grid shrink-0 place-items-center rounded-full font-bold text-white ${avatarTones[tone]} ${className}`}>{(words.length > 1 ? words[0][0] + words[1][0] : name.slice(0, 2)).toUpperCase()}</span>
}

const tones: Record<string, string> = {
  good: 'bg-[#e3f3ea] text-[#17603a]', busy: 'bg-[#e4edf8] text-[#1f4c86]', wait: 'bg-[#fdf0d5] text-[#77500a]', bad: 'bg-[#fbe6e6] text-[#8f2329]', flat: 'bg-[#e9edf2] text-[#42526a]',
}
const toneOf: Record<string, string> = Object.fromEntries(Object.entries({
  good: 'published accepted confirmed validated reconciled resolved active approved completed done won available paid', busy: 'sent verified in_progress onboarding assigned partially_available converted contacted consultation_scheduled consultation_completed proposal_prepared proposal_sent negotiation not_started',
  wait: 'waiting changes changes_requested expired awaiting_client reschedule_requested report_due returned pending_approval under_review submitted review revision_requested on_hold applicant assessment_required medium scheduled part_paid', bad: 'declined missed disputed refused rejected cancelled suspended lost overdue high urgent',
}).flatMap(([t, ks]) => ks.split(' ').map(k => [k, t])))
export const Badge = ({ value, text }: { value?: string | null; text?: string }) =>
  <span className={`inline-block rounded px-2 py-0.5 text-xs font-semibold whitespace-nowrap ${tones[toneOf[value ?? ''] ?? 'flat']}`}>{text ?? label(value)}</span>

export function Page({ title, intro, actions, children, back }: { title: ReactNode; intro?: ReactNode; actions?: ReactNode; children: ReactNode; back?: ReactNode }) {
  return <div className="mx-auto max-w-[1400px] px-4 py-6 sm:px-8">
    {back && <div className="mb-3">{back}</div>}
    <div className="mb-6 flex flex-wrap items-end justify-between gap-4">
      <div className="min-w-0"><h1>{title}</h1>{intro && <div className="mt-1 max-w-[70ch] text-soft">{intro}</div>}</div>
      {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
    </div>
    {children}
  </div>
}
export function Panel({ title, action, children, className = '', flush }: { title?: ReactNode; action?: ReactNode; children: ReactNode; className?: string; flush?: boolean }) {
  return <section className={`panel min-w-0 ${className}`}>
    {title && <div className="flex min-h-14 flex-wrap items-center justify-between gap-2 px-5 pt-2.5 pb-1"><h2>{title}</h2>{action}</div>}
    <div className={flush ? '' : title ? 'px-5 pt-1 pb-5' : 'p-5'}>{children}</div>
  </section>
}
const statTones = { rose: 'bg-rose-deep', navy: 'bg-navy', pale: 'bg-rose-pale text-rose-deep!', blue: 'bg-[#2f5597]' }
export function StatCard({ name, value, note, to, icon: Icon, tone, aside }: { name: string; value: ReactNode; note?: ReactNode; to?: string; icon: any; tone: keyof typeof statTones; aside?: ReactNode }) {
  const body = <><span className={`grid size-13 shrink-0 place-items-center rounded-full text-white ${statTones[tone]}`}><Icon size={23} aria-hidden /></span><div className="min-w-0 flex-1"><div className="text-soft">{name}</div><div className="text-[1.4rem] leading-snug font-extrabold tracking-tight whitespace-nowrap">{value}</div>{note && <div className="text-[13px] text-soft">{note}</div>}</div>{aside}</>
  const box = 'panel flex min-h-28 items-center gap-4 p-4'
  return to ? <Link to={to} className={`${box} hover:border-rose`}>{body}</Link> : <div className={box}>{body}</div>
}
export const Empty = ({ children }: { children: ReactNode }) => <div className="px-5 py-8 text-center text-soft">{children}</div>
export function Facts({ items }: { items: [string, ReactNode][] }) {
  return <dl className="grid gap-x-8 gap-y-4 sm:grid-cols-2">{items.map(([k, v]) => <div key={k} className="min-w-0"><dt className="text-[13px] text-soft">{k}</dt><dd className="mt-0.5 font-medium break-words whitespace-pre-line">{v || <span className="font-normal text-soft">Not set</span>}</dd></div>)}</dl>
}
export const Bar = ({ value, tone = 'bg-series-1' }: { value: number; tone?: string }) =>
  <div className="flex items-center gap-2"><div className="h-1.5 w-full min-w-16 overflow-hidden rounded-full bg-[#e3e8ee]"><div className={`h-full rounded-full ${tone}`} style={{ width: `${Math.min(100, value)}%` }} /></div><span className="w-9 text-right text-[13px] tabular-nums">{value}%</span></div>

export function Loaded({ q, children }: { q: UseQueryResult<any>; children: (data: any) => ReactNode }) {
  if (q.data !== undefined) return <>{children(q.data)}</>
  if (q.error) return <div className="p-8"><div className="panel mx-auto max-w-md p-6 text-center"><p className="mb-4">{(q.error as ApiError).status === 404 ? 'This record does not exist, or you do not have access to it.' : q.error.message}</p><Button onClick={() => q.refetch()}>Try again</Button></div></div>
  return <div className="p-8 text-center text-soft" role="status">Loading…</div>
}

// ---- Tables with search, filters and paging held in the address bar -----------
export type Col = { head: string; cell: (r: Row) => ReactNode; right?: boolean; hide?: boolean }
export function DataTable({ rows, cols, empty = 'Nothing here yet.' }: { rows: Row[]; cols: Col[]; empty?: ReactNode }) {
  const shown = cols.filter(c => !c.hide)
  if (!rows.length) return <Empty>{empty}</Empty>
  return <div className="overflow-x-auto"><table className="w-full text-left max-sm:block">
    <thead className="max-sm:sr-only"><tr className="border-b border-line text-[13px] text-soft">{shown.map(c => <th key={c.head} className={`px-5 py-2.5 font-semibold whitespace-nowrap ${c.right ? 'text-right' : ''}`}>{c.head}</th>)}</tr></thead>
    <tbody className="max-sm:block">{rows.map(r => <tr key={r.id} className="border-b border-line last:border-0 hover:bg-[#fafbfc] max-sm:block max-sm:px-4 max-sm:py-3">{shown.map((c, i) => <td key={c.head} data-head={c.head} className={`px-5 py-3 align-top max-sm:px-0 max-sm:py-1 ${i ? "max-sm:flex max-sm:justify-between max-sm:gap-4 max-sm:text-right max-sm:before:text-left max-sm:before:text-soft max-sm:before:content-[attr(data-head)] max-sm:empty:hidden" : "max-sm:block"} ${c.right ? 'text-right tabular-nums' : ''}`}>{c.cell(r)}</td>)}</tr>)}</tbody>
  </table></div>
}
export type Filter = { name: string; label: string; options: { value: string; label: string }[] }
export function useFilters() {
  const [params, set] = useSearchParams()
  const values = Object.fromEntries(params) as Row
  // Read the address itself: a dialog may hold an update function from before the address last changed.
  const update = (changes: Row) => set(() => {
    const next = new URLSearchParams(window.location.search)
    if (!('page' in changes)) next.delete('page')
    for (const [k, v] of Object.entries(changes)) v ? next.set(k, String(v)) : next.delete(k)
    return next
  }, { replace: true })
  return { values, update }
}
export function FilterBar({ filters = [], search = 'Search' }: { filters?: Filter[]; search?: string | null }) {
  const { values, update } = useFilters()
  const [term, setTerm] = useState(values.search ?? '')
  const latest = useRef(update); latest.current = update
  useEffect(() => { if (term === (values.search ?? '')) return; const t = setTimeout(() => latest.current({ search: term }), 300); return () => clearTimeout(t) }, [term])
  return <div className="mb-4 flex flex-wrap gap-2">
    {search && <label className="relative w-full sm:w-72"><span className="sr-only">{search}</span><Search size={16} className="absolute top-3 left-3 text-soft" aria-hidden /><input type="search" className="input h-10 pl-9" placeholder={search} value={term} onChange={e => setTerm(e.target.value)} /></label>}
    {filters.map(f => <select key={f.name} aria-label={f.label} className="input h-10 w-auto max-w-56" value={values[f.name] ?? ''} onChange={e => update({ [f.name]: e.target.value })}><option value="">{f.label}: all</option>{f.options.map(o => <option key={o.value} value={o.value}>{o.label}</option>)}</select>)}
  </div>
}
export function ListPanel({ path, cols, empty, extra = {} }: { path: string; cols: Col[]; empty?: ReactNode; extra?: Row }) {
  const { values, update } = useFilters()
  const { view: _view, tab: _tab, new: _new, ...rest } = values
  const qs = query({ ...rest, ...extra })
  const q = useQuery({ queryKey: [path, qs], queryFn: () => api.get(`${path}?${qs}`), placeholderData: (p: any) => p })
  const filtered = Object.keys(rest).some(k => k !== 'page')
  return <div className="panel"><Loaded q={q}>{d => <>
    <DataTable rows={d.data} cols={cols} empty={filtered ? 'Nothing matches these filters.' : empty} />
    {d.last_page > 1 && <div className="flex items-center justify-between border-t border-line px-5 py-3"><span className="text-soft">{d.from} to {d.to} of {d.total}</span><div className="flex gap-2">
      <Button small aria-label="Previous page" disabled={d.current_page === 1} onClick={() => update({ page: d.current_page - 1 })}><ChevronLeft size={16} /></Button>
      <Button small aria-label="Next page" disabled={d.current_page === d.last_page} onClick={() => update({ page: d.current_page + 1 })}><ChevronRight size={16} /></Button></div></div>}
  </>}</Loaded></div>
}
export function Tabs({ tabs, value, onChange }: { tabs: { key: string; label: string; count?: number }[]; value: string; onChange: (k: string) => void }) {
  return <div className="mb-5 flex gap-1 overflow-x-auto overflow-y-hidden [scrollbar-width:none] border-b border-line" role="tablist">{tabs.map(t => <button key={t.key} role="tab" aria-selected={value === t.key} onClick={() => onChange(t.key)}
    className={`border-b-2 px-3 py-2.5 font-semibold whitespace-nowrap ${value === t.key ? 'border-rose-deep text-ink' : 'border-transparent text-soft hover:text-ink'}`}>{t.label}{t.count != null && <span className="ml-1.5 font-normal text-soft tabular-nums">{t.count}</span>}</button>)}</div>
}
export function Segments({ items, value, onChange, label: name }: { items: [string, string][]; value: string; onChange: (v: string) => void; label: string }) {
  return <div role="group" aria-label={name} className="inline-flex rounded-md border border-[#b8c3d0] bg-white p-0.5">{items.map(([k, l]) => <button key={k} aria-pressed={value === k} onClick={() => onChange(k)} className={`min-h-8 rounded px-3 text-[13px] font-semibold ${value === k ? 'bg-rose-deep text-white' : 'text-soft hover:text-ink'}`}>{l}</button>)}</div>
}

// ---- Toasts and actions -----------------------------------------------------
const ToastCtx = createContext<(m: string, bad?: boolean) => void>(() => {})
export function ToastProvider({ children }: { children: ReactNode }) {
  const [toast, setToast] = useState<{ m: string; bad?: boolean; n: number } | null>(null)
  const show = useCallback((m: string, bad?: boolean) => setToast({ m, bad, n: Date.now() }), [])
  useEffect(() => { if (!toast) return; const t = setTimeout(() => setToast(null), toast.bad ? 8000 : 4000); return () => clearTimeout(t) }, [toast])
  return <ToastCtx.Provider value={show}>{children}<div aria-live="polite" className="pointer-events-none fixed inset-x-0 bottom-5 z-50 flex justify-center px-4">
    {toast && <div className={`pointer-events-auto flex max-w-lg items-center gap-3 rounded-md px-4 py-3 font-medium text-white shadow-lg ${toast.bad ? 'bg-[#8f2329]' : 'bg-navy'}`}>{toast.m}<button aria-label="Dismiss" onClick={() => setToast(null)}><X size={16} /></button></div>}
  </div></ToastCtx.Provider>
}
export const useToast = () => useContext(ToastCtx)

/** Runs a change, reports the outcome and refreshes what is on screen. */
export function useAct() {
  const qc = useQueryClient(), toast = useToast()
  const [busy, setBusy] = useState(false)
  const act = async (work: () => Promise<any>, done?: string) => {
    setBusy(true)
    try { const r = await work(); if (done) toast(done); await qc.invalidateQueries({ predicate: q => q.queryKey[0] !== 'me' }); return r ?? true }
    catch (e) { toast((e as Error).message, true); return null }
    finally { setBusy(false) }
  }
  return { act, busy }
}

// ---- Dialogs and forms --------------------------------------------------------
export function Dialog({ title, onClose, children, wide }: { title: string; onClose: () => void; children: ReactNode; wide?: boolean }) {
  const ref = useRef<HTMLDialogElement>(null), id = useId()
  useEffect(() => { const d = ref.current!; if (!d.open) d.showModal(); return () => d.close() }, [])
  return <dialog ref={ref} aria-labelledby={id} onCancel={e => { e.preventDefault(); onClose() }} className={`max-h-[90dvh] w-[calc(100vw-2rem)] overflow-y-auto rounded-lg bg-white text-ink ${wide ? 'max-w-3xl' : 'max-w-xl'}`}>
    <div className="sticky top-0 z-10 flex items-center justify-between border-b border-line bg-white px-6 py-4"><h2 id={id} className="text-lg">{title}</h2><Button kind="quiet" small aria-label="Close" onClick={onClose}><X size={18} /></Button></div>
    <div className="p-6">{children}</div>
  </dialog>
}

type Choice = { value: string; label: string }
export type Field = {
  name: string; label: string; type?: 'text' | 'email' | 'tel' | 'url' | 'number' | 'date' | 'month' | 'datetime-local' | 'textarea' | 'select' | 'checks' | 'checkbox' | 'file'
  options?: Choice[] | ((v: Row) => Choice[]); multiple?: boolean; required?: boolean; half?: boolean; hint?: string; show?: (v: Row) => boolean; step?: string; rows?: number; heading?: string
}
const choices = (f: Field, v: Row) => (typeof f.options === 'function' ? f.options(v) : f.options) ?? []
const dig = (o: Row, path: string) => path.split('.').reduce<any>((v, k) => v?.[k], o)
export function FormDialog({ title, fields, initial = {}, submit, onClose, action = 'Save', done, intro, wide }: {
  title: string; fields: Field[]; initial?: Row; submit: (v: Row) => Promise<any>; onClose: () => void; action?: string; done?: string; intro?: ReactNode; wide?: boolean
}) {
  const qc = useQueryClient(), toast = useToast(), base = useId()
  const [v, setV] = useState<Row>(() => Object.fromEntries(fields.map(f => {
    const raw = dig(initial, f.name)
    return [f.name, f.type === 'checks' ? (raw ?? []).map(String) : f.type === 'checkbox' ? raw ?? false : f.type === 'file' ? null : raw == null ? '' : String(raw)]
  })))
  const [errors, setErrors] = useState<Record<string, string[]>>({}), [message, setMessage] = useState(''), [busy, setBusy] = useState(false)
  const visible = fields.filter(f => !f.show || f.show(v))
  const set = (k: string, x: any) => { setV(o => ({ ...o, [k]: x })); setErrors(({ [k]: _, ...e }) => e) }
  const save = async (e: React.FormEvent) => {
    e.preventDefault(); setBusy(true); setMessage(''); setErrors({})
    const out: Row = {}
    for (const f of visible) {
      let x = v[f.name]
      if (x === '' || (f.type === 'select' && typeof f.options === 'function' && !choices(f, v).some(o => o.value === x))) x = null
      else if (f.type === 'number') x = Number(x)
      const keys = f.name.split('.'); let t = out
      while (keys.length > 1) t = t[keys.shift()!] ??= {}
      t[keys[0]] = x
    }
    try { await submit(out); if (done) toast(done); await qc.invalidateQueries({ predicate: q => q.queryKey[0] !== 'me' }); onClose() }
    catch (err) {
      const x = err as ApiError
      setErrors(x.errors ?? {})
      if (!Object.keys(x.errors ?? {}).some(k => visible.some(f => f.name === k))) setMessage(x.message)
      setBusy(false)
    }
  }
  return <Dialog title={title} onClose={onClose} wide={wide}><form onSubmit={save}>
    {intro && <div className="mb-5 text-soft">{intro}</div>}
    <div className="grid gap-4 sm:grid-cols-2">{visible.map(f => {
      const id = base + f.name, err = errors[f.name]?.[0], common = { id, className: 'input', required: f.required, 'aria-invalid': !!err, 'aria-describedby': err || f.hint ? id + 'h' : undefined }
      const change = (e: any) => set(f.name, e.target.value)
      return <Fragment key={f.name}>{f.heading && <h3 className="col-span-full mt-3 border-b border-line pb-2 font-bold">{f.heading}</h3>}<div className={f.half ? 'col-span-full sm:col-span-1' : 'col-span-full'}>
        {f.type === 'checkbox' ? <label className="flex items-center gap-2 font-medium"><input type="checkbox" className="size-4 accent-rose-deep" checked={v[f.name]} onChange={e => set(f.name, e.target.checked)} />{f.label}</label>
          : f.type === 'checks' ? <fieldset><legend className="mb-1.5 font-semibold">{f.label}</legend><div className={`grid gap-1.5 sm:grid-cols-2 ${choices(f, v).length > 24 ? "max-h-52 overflow-y-auto rounded-md border border-line p-3" : ""}`}>{choices(f, v).map(o => <label key={o.value} className="flex items-center gap-2"><input type="checkbox" className="size-4 accent-rose-deep" checked={v[f.name].includes(o.value)} onChange={e => set(f.name, e.target.checked ? [...v[f.name], o.value] : v[f.name].filter((y: string) => y !== o.value))} />{o.label}</label>)}</div></fieldset>
          : <><label htmlFor={id} className="mb-1.5 block font-semibold">{f.label}{!f.required && <span className="font-normal text-soft"> (optional)</span>}</label>
            {f.type === 'textarea' ? <textarea {...common} rows={f.rows ?? 3} value={v[f.name]} onChange={change} />
              : f.type === 'select' ? <select {...common} value={v[f.name]} onChange={change}><option value="">Choose…</option>{choices(f, v).map(o => <option key={o.value} value={o.value}>{o.label}</option>)}</select>
              : f.type === 'file' ? <input {...common} type="file" multiple={f.multiple} onChange={e => set(f.name, f.multiple ? [...(e.target.files ?? [])] : e.target.files?.[0] ?? null)} />
              : <input {...common} type={f.type ?? 'text'} step={f.step ?? (f.type === 'number' ? 'any' : undefined)} value={v[f.name]} onChange={change} />}</>}
        {(err || f.hint) && <p id={id + 'h'} className={`mt-1 text-[13px] ${err ? 'font-semibold text-[#a3262f]' : 'text-soft'}`}>{err ?? f.hint}</p>}
      </div></Fragment>
    })}</div>
    {message && <p role="alert" className="mt-4 rounded-md bg-[#fbe6e6] px-3 py-2 font-medium text-[#8f2329]">{message}</p>}
    <div className="mt-6 flex justify-end gap-2"><Button onClick={onClose}>Cancel</Button><Button kind="primary" type="submit" disabled={busy}>{busy ? 'Saving…' : action}</Button></div>
  </form></Dialog>
}

export function Confirm({ title, children, action, run, onClose }: { title: string; children: ReactNode; action: string; run: () => Promise<any>; onClose: () => void }) {
  const { act, busy } = useAct()
  return <Dialog title={title} onClose={onClose}><div className="text-soft">{children}</div><div className="mt-6 flex justify-end gap-2"><Button onClick={onClose}>Cancel</Button><Button kind="danger" disabled={busy} onClick={async () => { await act(run); onClose() }}>{action}</Button></div></Dialog>
}

/** Keeps one open dialog per page: open(<Dialog/>) and it closes itself. */
export function useDialog() {
  const [node, setNode] = useState<((close: () => void) => ReactNode) | null>(null)
  const close = useCallback(() => setNode(null), [])
  return { open: (f: (close: () => void) => ReactNode) => setNode(() => f), dialog: node?.(close) ?? null }
}

export function Steps({ steps, automatic, canEdit, onComplete, action }: { steps: Row[]; automatic: string[]; canEdit: boolean; onComplete: (key: string) => void; action?: (s: Row) => ReactNode }) {
  const next = steps.find(s => !s.completed_at)?.key
  return <ol className="space-y-0">{steps.map(s => <li key={s.key} className="flex gap-3 border-b border-line py-3 last:border-0">
    <span className={`mt-0.5 grid size-6 shrink-0 place-items-center rounded-full text-xs font-bold ${s.completed_at ? 'bg-rose-deep text-white' : s.key === next ? 'bg-rose-light text-ink' : 'border border-[#b8c3d0] text-soft'}`}>{s.completed_at ? '✓' : s.position}</span>
    <div className="min-w-0 flex-1"><div className={s.completed_at ? 'font-medium' : s.key === next ? 'font-bold' : 'text-soft'}>{s.label}</div>
      {s.completed_at && <div className="text-[13px] text-soft">{new Date(s.completed_at).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })}{s.completed_by ? ` by ${typeof s.completed_by === 'object' ? s.completed_by.name : 'staff'}` : ''}{s.note && `. ${s.note}`}</div>}</div>
    {!s.completed_at && canEdit && (action?.(s) ?? (!automatic.includes(s.key) && <Button small onClick={() => onComplete(s.key)}>Mark done</Button>))}
  </li>)}</ol>
}
export function Timeline({ items }: { items: { id: number | string; title: ReactNode; meta: ReactNode; body?: ReactNode }[] }) {
  if (!items.length) return <Empty>No activity yet.</Empty>
  return <ul className="divide-y divide-line">{items.map(i => <li key={i.id} className="py-3 first:pt-0 last:pb-0"><div className="font-medium">{i.title}</div>{i.body && <div className="mt-1 whitespace-pre-line">{i.body}</div>}<div className="mt-0.5 text-[13px] text-soft">{i.meta}</div></li>)}</ul>
}
