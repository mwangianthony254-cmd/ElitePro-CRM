import type { ReactNode } from 'react'
import { Link } from 'react-router-dom'
import type { Row } from './api'
import { kes } from './format'
import { Avatar, Panel } from './ui'

const STAGES: Record<string, [string, string]> = { enquiry: ['New enquiries', '#0f2041'], consultation: ['Consultation', '#2f4574'], proposal: ['Proposal', '#5f4a76'], negotiation: ['Negotiation', '#874768'], won: ['Won', '#9c465b'] }
export const daysAgo = (n: number) => (n < 1 ? 'Active today' : n === 1 ? 'Active yesterday' : `Active ${n} days ago`)

export function Pipeline({ stages, action }: { stages: Row[]; action?: ReactNode }) {
  return <Panel title="Leads pipeline" action={action}><div className="-mx-5 overflow-x-auto px-5"><ol className="grid min-w-[980px] grid-cols-5 gap-1">{stages.map((s, i) => { const [name, color] = STAGES[s.key], rest = s.count - s.leads.length; return <li key={s.key} className="flex min-w-0 flex-col">
    <div className={`py-2.5 text-white ${i ? 'pl-7' : 'rounded-l-md pl-4'}`} style={{ background: color, clipPath: `polygon(0 0, calc(100% - 13px) 0, 100% 50%, calc(100% - 13px) 100%, 0 100%${i ? ', 13px 50%' : ''})` }}><div className="font-semibold">{i + 1}. {name}</div><div className="text-xs font-medium">{s.count} {s.count === 1 ? 'lead' : 'leads'}<span className="mx-2 opacity-60" aria-hidden>|</span>{kes(s.value)}</div></div>
    <div className="mt-1.5 mr-2 flex-1 rounded-lg border border-line p-2"><ul>{s.leads.map((l: Row) => <li key={l.id}><Link to={`/leads?open=${l.id}`} className="flex items-start gap-2.5 rounded-md p-2 hover:bg-rose-pale"><Avatar name={l.business_name} /><span className="min-w-0"><span className="block truncate font-medium" title={l.business_name}>{l.business_name}</span><span className="block text-[13px]">{l.estimated_value != null ? kes(l.estimated_value) : 'No value yet'}</span>{s.key !== 'won' && <span className={`block text-xs ${l.idle_days >= 7 ? 'font-medium text-[#8f2329]' : 'text-soft'}`}>{daysAgo(l.idle_days)}</span>}</span></Link></li>)}</ul>
      {rest > 0 && <div className="px-2 py-1 text-[13px] text-soft">{rest} more</div>}{!s.count && <div className="p-2 text-[13px] text-soft">No leads here</div>}</div></li> })}</ol></div></Panel>
}