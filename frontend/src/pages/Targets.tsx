import { useQuery } from '@tanstack/react-query'
import { Plus } from 'lucide-react'
import { api, type Row } from '../lib/api'
import { Columns } from '../lib/charts'
import { byId, kes, kesShort } from '../lib/format'
import { useLookups, useSession } from '../lib/session'
import { Pace, TargetPanel } from '../lib/targets'
import { Avatar, Bar, Button, Confirm, DataTable, FormDialog, Loaded, NewButton, Page, Panel, useDialog, useFilters } from '../lib/ui'

export default function Targets() {
  const { can } = useSession(), look = useLookups(), { values, update } = useFilters(), { open, dialog } = useDialog(), manage = can('targets.manage')
  const q = useQuery({ queryKey: ['targets', values.year ?? ''], queryFn: () => api.get('targets' + (values.year ? `?year=${values.year}` : '')), placeholderData: (p: any) => p }), year = q.data?.year
  const add = () => open(c => <FormDialog title="Set a sales target" done="Target saved" onClose={c} initial={{ year, user_id: 'company' }} intro="This replaces any target already set for the same year and person."
    fields={[{ name: 'user_id', label: 'Target for', type: 'select', required: true, half: true, options: [{ value: 'company', label: 'Whole company' }, ...byId(look.staff)] }, { name: 'year', label: 'Year', type: 'number', step: '1', required: true, half: true }, { name: 'amount', label: 'Amount for the year (KES)', type: 'number', step: '0.01', required: true, hint: 'Compared with payments received, including VAT.' }]}
    submit={async v => { await api.put('targets', { ...v, user_id: v.user_id === 'company' ? null : v.user_id }); update({ year: v.year }) }} />)
  const edit = (t: Row, name: string) => open(c => <FormDialog title={`${name}: ${year} target`} done="Target saved" onClose={c} initial={{ amount: t.target }} fields={[{ name: 'amount', label: 'Amount for the year (KES)', type: 'number', step: '0.01', required: true, hint: 'Compared with payments received, including VAT.' }]} submit={v => api.put('targets', { ...v, year, user_id: t.user_id ?? null })} />)
  const remove = (t: Row, name: string) => open(c => <Confirm title={`Remove the ${year} target for ${name}?`} action="Remove target" onClose={c} run={() => api.del('targets/' + t.id)}>Payments are not affected. You can set a new target at any time.</Confirm>)
  const buttons = (t: Row, name: string) => manage && <span className="inline-flex gap-1"><Button small onClick={() => edit(t, name)}>{t.target ? 'Edit' : 'Set target'}</Button>{t.target && <Button small kind="quiet" onClick={() => remove(t, name)}>Remove</Button>}</span>
  return <Page title="Sales targets" intro="Yearly targets compared with the payments you have received." actions={<>{q.data && <select aria-label="Year" className="input h-10 w-auto" value={year} onChange={e => update({ year: e.target.value })}>{q.data.years.map((y: number) => <option key={y} value={y}>{y}</option>)}</select>}{manage && <NewButton onClick={add}><Plus size={16} />Set target</NewButton>}</>}>
    <Loaded q={q}>{d => { const c = d.company, shared = d.staff.reduce((n: number, s: Row) => n + (s.target ?? 0), 0); return <div className="space-y-5">
      <div className="grid gap-5 xl:grid-cols-2">
        <TargetPanel target={c} title={`Company target ${year}`} note="All payments received in the year, including VAT." action={buttons(c, 'the company')} />
        <Panel title="Received by month"><Columns data={c.months} series={[['value', 'Received', 'var(--color-series-1)']]} format={kesShort} line={c.target ? { value: c.target / 12, name: 'Even monthly share' } : undefined} /></Panel>
      </div>
      <Panel title="By account manager" flush>
        <p className="px-5 pb-2 text-soft">A payment counts for the client's current account manager. Changing the manager moves that client's past payments too.{shared > 0 && ` Staff targets add up to ${kes(shared)}${c.target ? ` against a company target of ${kes(c.target)}` : ''}.`}</p>
        <DataTable rows={d.staff.map((s: Row) => ({ ...s, target_id: s.id, id: s.user_id ?? 0 }))} empty="No staff targets or payments for this year." cols={[
          { head: 'Name', cell: s => <span className="flex items-center gap-2.5 font-medium">{s.user_id && <Avatar name={s.name} className="size-7 text-[10px]" />}{s.name}</span> }, { head: 'Received', right: true, cell: s => kes(s.achieved) },
          { head: 'Target', right: true, cell: s => (s.target ? kes(s.target) : <span className="text-soft">Not set</span>) }, { head: 'Progress', cell: s => s.target && <div className="w-40"><Bar value={s.percent} /></div> }, { head: 'Pace', cell: s => s.target && <Pace t={s} /> },
          { head: 'Actions', right: true, hide: !manage, cell: s => s.user_id && buttons({ ...s, id: s.target_id }, s.name) }]} /></Panel>
    </div> }}</Loaded>{dialog}</Page>
}