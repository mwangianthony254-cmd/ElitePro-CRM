import { useState } from 'react'
import { Bar as RBar, BarChart, CartesianGrid, ReferenceLine, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import type { Row } from './api'
import { month } from './format'

/** Monthly columns with a table view. `line` draws a dashed level, such as a target. */
export function Columns({ data, series, format, line }: { data: Row[]; series: [string, string, string][]; format: (n: number) => string; line?: { value: number; name: string } }) {
  const [table, setTable] = useState(false)
  return <div>
    <div className="mb-3 flex items-center justify-between gap-3">{series.length > 1 ? <div className="flex gap-4">{series.map(([k, n, c]) => <span key={k} className="flex items-center gap-1.5 text-[13px]"><i className="size-2.5 rounded-sm" style={{ background: c }} />{n}</span>)}</div> : line ? <span className="flex items-center gap-2 text-[13px]"><i className="w-5 border-t-2 border-dashed border-navy" />{line.name}: {format(line.value)}</span> : <span />}
      <button className="text-[13px] font-semibold underline" onClick={() => setTable(!table)}>{table ? 'Show chart' : 'Show table'}</button></div>
    {table ? <div className="max-h-60 overflow-y-auto"><table className="w-full"><thead><tr className="border-b border-line text-left text-[13px] text-soft"><th className="py-1">Month</th>{series.map(s => <th key={s[0]} className="text-right">{s[1]}</th>)}</tr></thead><tbody>{data.map(d => <tr key={d.month} className="border-b border-line"><td className="py-1.5">{month(d.month)} {d.month.slice(0, 4)}</td>{series.map(s => <td key={s[0]} className="text-right tabular-nums">{format(d[s[0]])}</td>)}</tr>)}</tbody></table></div>
      : <ResponsiveContainer width="100%" height={240}><BarChart data={data} margin={{ left: 0, right: 4, top: 4 }} barGap={2}><CartesianGrid vertical={false} stroke="#ebeaf0" /><XAxis dataKey="month" tickFormatter={month} tickLine={false} axisLine={{ stroke: '#c9cad6' }} tick={{ fontSize: 12, fill: '#586178' }} />
        <YAxis allowDecimals={false} width={64} tickLine={false} axisLine={false} tick={{ fontSize: 12, fill: '#586178' }} tickFormatter={v => format(v).replace('KES\u00a0', '')} domain={[0, (max: number) => Math.max(max, line ? line.value * 1.15 : 0)]} />
        <Tooltip cursor={{ fill: '#faeef0' }} content={({ active, payload, label: m }) => active && payload?.length ? <div className="rounded-md border border-line bg-white px-3 py-2 shadow-md"><div className="font-semibold">{month(String(m))} {String(m).slice(0, 4)}</div>{payload.map(p => <div key={String(p.dataKey)}>{p.name}: <b className="tabular-nums">{format(Number(p.value))}</b></div>)}</div> : null} />
        {series.map(([k, n, c]) => <RBar key={k} dataKey={k} name={n} fill={c} radius={[4, 4, 0, 0]} maxBarSize={22} isAnimationActive={false} />)}{line && <ReferenceLine y={line.value} stroke="#0f2041" strokeDasharray="5 4" />}</BarChart></ResponsiveContainer>}
  </div>
}
