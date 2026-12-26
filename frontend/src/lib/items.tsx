import { Trash2 } from 'lucide-react'
import type { Row } from './api'
import { Button } from './ui'

export const blankItem = { description: '', quantity: '1', unit_price: '' }
const cents = (n: number) => Math.round(n * 100) / 100
export const itemTotal = (items: Row[]) => cents(items.reduce((s, i) => s + cents(Number(i.quantity || 0) * Number(i.unit_price || 0)), 0))

/** The priced lines of an invoice or a quotation. */
export function Items({ items, onChange }: { items: Row[]; onChange: (rows: Row[]) => void }) {
  const set = (n: number, k: string, x: string) => onChange(items.map((i, j) => (j === n ? { ...i, [k]: x } : i)))
  return <fieldset><legend className="mb-2 font-bold">Items</legend><div className="space-y-2">{items.map((i, n) => <div key={n} className="grid grid-cols-[1fr_5rem_8rem_2.5rem] gap-2 max-sm:grid-cols-[1fr_1fr_2.5rem]"><input required maxLength={255} aria-label="Item description" placeholder="Description" className="input max-sm:col-span-3" value={i.description} onChange={e => set(n, 'description', e.target.value)} /><input required aria-label="Quantity" type="number" min="0.01" step="0.01" className="input" value={i.quantity} onChange={e => set(n, 'quantity', e.target.value)} /><input required aria-label="Unit price in KES" placeholder="Unit price" type="number" min="0" step="0.01" className="input" value={i.unit_price} onChange={e => set(n, 'unit_price', e.target.value)} /><Button kind="quiet" className="px-0" aria-label="Remove item" disabled={items.length === 1} onClick={() => onChange(items.filter((_, j) => j !== n))}><Trash2 size={16} /></Button></div>)}</div><Button small className="mt-2" onClick={() => onChange([...items, blankItem])}>Add item</Button></fieldset>
}
