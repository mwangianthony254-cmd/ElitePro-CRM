import { DndContext, MouseSensor, TouchSensor, useDraggable, useDroppable, useSensor, useSensors } from '@dnd-kit/core'
import { useState, type ReactNode } from 'react'
import { ChevronLeft, ChevronRight } from 'lucide-react'
import type { Row } from './api'
import { Button } from './ui'
import { today } from './format'

type Column = { value: string; label: string }
function Card({ row, columns, field, onMove, children, locked }: { row: Row; columns: Column[]; field: string; onMove: (r: Row, to: string) => void; children: ReactNode; locked: boolean }) {
  const { setNodeRef, listeners, transform, isDragging } = useDraggable({ id: row.id, disabled: locked, data: { row } })
  return <div ref={setNodeRef} {...listeners} style={transform ? { transform: `translate(${transform.x}px, ${transform.y}px)` } : undefined}
    className={`relative rounded-md border border-line bg-white p-3 ${locked ? '' : 'cursor-grab'} ${isDragging ? 'z-20 shadow-lg' : ''}`}>
    {children}
    {!locked && <label className="mt-2 block border-t border-line pt-2 text-xs text-soft">Move to <select className="max-w-36 rounded border border-line bg-white py-0.5 text-ink" value={row[field]} onMouseDown={e => e.stopPropagation()} onTouchStart={e => e.stopPropagation()} onChange={e => onMove(row, e.target.value)}>{columns.map(c => <option key={c.value} value={c.value}>{c.label}</option>)}</select></label>}
  </div>
}
function Lane({ column, count, children }: { column: Column; count: number; children: ReactNode }) {
  const { setNodeRef, isOver } = useDroppable({ id: column.value })
  return <section ref={setNodeRef} aria-label={column.label} className={`flex w-64 shrink-0 flex-col rounded-lg p-2 ${isOver ? 'bg-rose-pale' : 'bg-[#e9edf2]'}`}>
    <h3 className="flex justify-between px-1 pt-1 pb-2.5 text-[13px] font-bold">{column.label}<span className="font-medium text-soft tabular-nums">{count}</span></h3>
    <div className="min-h-20 flex-1 space-y-2">{children}</div>
  </section>
}
/** Drag a card between lanes, or use its "Move to" menu with a keyboard or screen reader. */
export function Board({ rows, columns, field, onMove, card, locked = () => false }: { rows: Row[]; columns: Column[]; field: string; onMove: (r: Row, to: string) => void; card: (r: Row) => ReactNode; locked?: (r: Row) => boolean }) {
  const sensors = useSensors(useSensor(MouseSensor, { activationConstraint: { distance: 6 } }), useSensor(TouchSensor, { activationConstraint: { delay: 220, tolerance: 6 } }))
  return <DndContext sensors={sensors} onDragEnd={e => { const row = e.active.data.current?.row; if (e.over && row && row[field] !== e.over.id) onMove(row, String(e.over.id)) }}>
    <div className="flex gap-3 overflow-x-auto pb-4">{columns.map(c => { const mine = rows.filter(r => r[field] === c.value); return <Lane key={c.value} column={c} count={mine.length}>{mine.map(r => <Card key={r.id} row={r} columns={columns} field={field} onMove={onMove} locked={locked(r)}>{card(r)}</Card>)}</Lane> })}</div>
  </DndContext>
}

export function Calendar({ events, onMonth }: { events: { date: string; key: string; node: ReactNode }[]; onMonth?: (from: string, to: string) => void }) {
  const [ym, setYm] = useState(today().slice(0, 7))
  const [y, m] = ym.split('-').map(Number)
  const lead = (new Date(Date.UTC(y, m - 1, 1)).getUTCDay() + 6) % 7, days = new Date(Date.UTC(y, m, 0)).getUTCDate()
  const go = (n: number) => { const d = new Date(Date.UTC(y, m - 1 + n, 1)), k = d.toISOString().slice(0, 7); setYm(k); onMonth?.(k + '-01', k + '-' + new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + 1, 0)).getUTCDate()) }
  return <div className="panel"><div className="flex items-center justify-between border-b border-line px-5 py-3"><h2>{new Date(Date.UTC(y, m - 1, 15)).toLocaleDateString('en-GB', { month: 'long', year: 'numeric' })}</h2>
    <div className="flex gap-2"><Button small aria-label="Previous month" onClick={() => go(-1)}><ChevronLeft size={16} /></Button><Button small aria-label="Next month" onClick={() => go(1)}><ChevronRight size={16} /></Button></div></div>
    <div className="overflow-x-auto"><div className="grid min-w-[760px] grid-cols-7">{['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].map(d => <div key={d} className="border-b border-line px-2 py-2 text-[13px] font-semibold text-soft">{d}</div>)}
      {Array.from({ length: Math.ceil((lead + days) / 7) * 7 }, (_, i) => { const n = i - lead + 1, ok = n > 0 && n <= days, key = `${ym}-${String(n).padStart(2, '0')}`
        return <div key={i} className={`min-h-24 border-r border-b border-line p-1.5 ${ok ? '' : 'bg-page'}`}>{ok && <><div className={`mb-1 grid size-6 place-items-center text-[13px] ${key === today() ? 'rounded-full bg-rose-deep font-bold text-white' : 'text-soft'}`}>{n}</div><div className="space-y-1">{events.filter(e => e.date === key).map(e => <div key={e.key} className="rounded bg-rose-pale px-1.5 py-1 text-xs leading-snug">{e.node}</div>)}</div></>}</div> })}
    </div></div></div>
}

const ms = (d: string) => Date.parse(d + 'T00:00:00Z')
export function Gantt({ rows }: { rows: { id: string | number; label: ReactNode; start?: string | null; end?: string | null; progress: number; late?: boolean }[] }) {
  const dated = rows.filter(r => r.start && r.end)
  if (!dated.length) return <div className="p-8 text-center text-soft">Add start and due dates to see a timeline.</div>
  const DAY = 86400000, min = Math.min(...dated.map(r => ms(r.start!))) - 3 * DAY, max = Math.max(...dated.map(r => ms(r.end!))) + 6 * DAY
  const at = (t: number) => (100 * (t - min)) / (max - min), now = ms(today())
  const marks: number[] = []; const d = new Date(min); d.setUTCDate(1); d.setUTCMonth(d.getUTCMonth() + 1)
  while (+d < max) { marks.push(+d); d.setUTCMonth(d.getUTCMonth() + 1) }
  const step = Math.ceil(marks.length / 10)
  return <div className="overflow-x-auto"><div className="min-w-[760px] p-5">
    <div className="ml-60 flex h-6"><div className="relative w-full">{marks.filter((_, i) => i % step === 0).map(t => <span key={t} className="absolute text-xs text-soft" style={{ left: `${at(t)}%` }}>{new Date(t).toLocaleDateString('en-GB', { month: 'short', year: '2-digit', timeZone: 'UTC' })}</span>)}</div></div>
    {dated.map(r => <div key={r.id} className="flex items-center border-t border-line"><div className="w-60 shrink-0 truncate py-2.5 pr-4">{r.label}</div>
      <div className="relative h-10 flex-1">{marks.map(t => <i key={t} className="absolute inset-y-0 w-px bg-[#edf0f4]" style={{ left: `${at(t)}%` }} />)}
        {now > min && now < max && <i title="Today" className="absolute inset-y-0 z-10 w-0.5 bg-rose-deep" style={{ left: `${at(now)}%` }} />}
        <div title={`${r.start} to ${r.end}, ${r.progress}% done${r.late ? ', overdue' : ''}`} className={`absolute top-3 h-4 overflow-hidden rounded ${r.late ? 'bg-[#f0c4c6]' : 'bg-[#c8d7ea]'}`} style={{ left: `${at(ms(r.start!))}%`, width: `${Math.max(0.6, at(ms(r.end!)) - at(ms(r.start!)))}%` }}><div className={`h-full ${r.late ? 'bg-[#a3262f]' : 'bg-series-1'}`} style={{ width: `${r.progress}%` }} /></div></div></div>)}
    <p className="mt-3 text-[13px] text-soft">The solid part of each bar is work completed. Red bars are past their due date. The vertical line is today.</p>
  </div></div>
}
