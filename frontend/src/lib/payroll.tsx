import { useQuery } from '@tanstack/react-query'
import { api, type Row } from './api'
import { date, kes } from './format'
import { Dialog, Facts, Loaded } from './ui'

export const monthName = (v: string) => new Date(v + '-15').toLocaleDateString('en-GB', { month: 'long', year: 'numeric' })
export const linkButton = 'inline-flex min-h-8 items-center rounded-md border border-[#b8c3d0] bg-white px-2.5 text-[13px] font-semibold hover:bg-page'

const Lines = ({ title, rows, total }: { title: string; rows: [string, number, string?][]; total: [string, number] }) => <section><h3 className="mb-1 font-bold">{title}</h3><dl className="tabular-nums">
  {rows.map(([name, value, note], i) => <div key={i} className="flex justify-between gap-6 border-b border-line py-1.5"><dt>{name}{note && <span className="block text-[13px] text-soft">{note}</span>}</dt><dd className="whitespace-nowrap">{value < 0 ? '−' : ''}{kes(Math.abs(value))}</dd></div>)}
  <div className="flex justify-between gap-6 py-1.5 font-bold"><dt>{total[0]}</dt><dd className="whitespace-nowrap">{kes(total[1])}</dd></div></dl></section>

/** One payslip with its working. People see their own; payroll staff see everyone's. */
export function SlipDialog({ id, onClose }: { id: string | number; onClose: () => void }) {
  const q = useQuery({ queryKey: ['payslips', String(id)], queryFn: () => api.get('payslips/' + id) })
  return <Dialog title={q.data ? `Payslip for ${monthName(q.data.month)}` : 'Payslip'} onClose={onClose}><Loaded q={q}>{(s: Row) => {
    const pay = s.lines.filter((l: Row) => !['pension', 'advance', 'third_party'].includes(l.kind)), off = s.lines.filter((l: Row) => ['pension', 'advance', 'third_party'].includes(l.kind)), total = s.gross + s.expenses_repaid
    return <div className="space-y-6">
      <div className="flex justify-end"><a className={linkButton} href={`/api/payslips/${s.id}/pdf`}>Download PDF</a></div>
      <Facts items={[['Name', s.name], ['Job title', s.job_title], ['Payslip', s.code], [s.paid_on ? 'Paid on' : 'Planned for', date(s.paid_on ?? s.pay_on)]]} />
      <Lines title="Pay" rows={pay.map((l: Row) => [l.name, l.kind === 'unpaid' ? -l.amount : l.amount, ['reimbursement', 'commission_untaxed'].includes(l.kind) ? 'Not taxed' : undefined])} total={['Total pay', total]} />
      <Lines title="Deductions" rows={[['PAYE', s.paye], ['NSSF', s.nssf], ['SHIF', s.shif], ['Affordable Housing Levy', s.housing], ...off.map((l: Row) => [l.name, l.amount] as [string, number])]} total={['Total deductions', total - s.net]} />
      <div className="flex justify-between gap-6 rounded-md bg-page px-4 py-3 text-lg font-bold tabular-nums"><span>Net pay</span><span>{kes(s.net)}</span></div>
      <Lines title="How PAYE was worked out" rows={[['Pay subject to tax', s.taxable, `After NSSF, pension, SHIF, Housing Levy${s.mortgage ? ' and mortgage interest' : ''}`], ['Tax on that amount', s.tax], ['Personal relief', -s.relief], ...(s.insurance_relief ? [['Insurance relief', -s.insurance_relief] as [string, number]] : [])]} total={['PAYE', s.paye]} />
      <p className="text-[13px] text-soft">The company also pays {kes(s.nssf_employer)} to NSSF and {kes(s.housing_employer)} in Housing Levy. These are not taken from pay.</p>
    </div> }}</Loaded></Dialog>
}
