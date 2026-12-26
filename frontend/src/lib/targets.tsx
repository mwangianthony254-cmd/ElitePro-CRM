import type { ReactNode } from 'react'
import type { Row } from './api'
import { kes } from './format'
import { Empty, Panel } from './ui'

const R = 92, HALF = Math.PI * R
export function Gauge({ percent }: { percent: number }) {
  const arc = `M ${110 - R} 108 A ${R} ${R} 0 0 1 ${110 + R} 108`, part = Math.min(100, percent) / 100
  return <div className="relative w-full max-w-60"><svg viewBox="0 0 220 120" role="img" aria-label={`${percent}% of target reached`} className="block w-full"><path d={arc} fill="none" stroke="#ebeaf0" strokeWidth="20" strokeLinecap="round" />
    {part > 0 && <path d={arc} fill="none" stroke="var(--color-series-1)" strokeWidth="20" strokeLinecap="round" strokeDasharray={`${HALF * part} ${HALF * 2}`} />}</svg>
    <div className="absolute inset-x-0 bottom-0 text-center"><div className="text-3xl leading-none font-extrabold tracking-tight">{percent}%</div><div className="mt-1 text-[13px] text-soft">of target</div></div></div>
}
export function Pace({ t }: { t: Row }) {
  if (t.achieved >= t.target) return <span className="font-semibold text-[#17603a]">Target reached</span>
  if (t.per_month == null) return <span className="font-semibold text-[#8f2329]">Year ended below target</span>
  if (!t.expected) return <span className="text-soft">Year not started</span>
  return <span className={`font-semibold ${t.on_pace ? 'text-[#17603a]' : 'text-[#8f2329]'}`}>{kes(Math.round(Math.abs(t.achieved - t.expected)))} {t.on_pace ? 'ahead of' : 'behind'} an even pace</span>
}
export function TargetPanel({ target: t, title, note, action }: { target: Row; title: string; note: string; action?: ReactNode }) {
  return <Panel title={title} action={action}><p className="mb-4 text-[13px] text-soft">{note}</p>
    {!t.target ? <Empty>No target set for {t.year}. {kes(t.achieved)} received so far.</Empty> : <><div className="flex flex-wrap items-center justify-around gap-6">
      <dl className="space-y-2.5"><div><dt className="text-[13px] text-soft">Target</dt><dd className="text-xl font-extrabold tracking-tight">{kes(t.target)}</dd></div><div><dt className="text-[13px] text-soft">Received</dt><dd className="text-xl font-extrabold tracking-tight text-rose-deep">{kes(t.achieved)}</dd></div><div><dt className="text-[13px] text-soft">Still to go</dt><dd className="text-xl font-extrabold tracking-tight">{kes(t.remaining)}</dd></div></dl>
      <Gauge percent={t.percent} /></div>
      <p className="mt-4 border-t border-line pt-3"><Pace t={t} />{t.remaining > 0 && t.per_month != null && <span className="text-soft">. {kes(Math.round(t.per_month))} a month would reach it.</span>}</p></>}
  </Panel>
}