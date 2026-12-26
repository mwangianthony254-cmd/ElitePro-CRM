import type { Row } from './api'
import { label } from './format'
import { Bar } from './ui'

const MANY: Record<string, string> = { post: 'posts', story: 'stories', reel: 'reels', video: 'videos', article: 'articles', advert: 'adverts', profile_update: 'profile updates', engagement: 'rounds of replies' }
const ONE: Record<string, string> = { story: 'story', profile_update: 'profile update', engagement: 'round of replies' }
export const pieces = (n: number, kind: string) => `${n} ${n === 1 ? ONE[kind] ?? kind : MANY[kind] ?? kind}`

/** What was promised on each channel and what is online so far. */
export function Delivery({ rows }: { rows: Row[] }) {
  if (!rows.length) return <p className="text-soft">Nothing was promised for these dates.</p>
  return <ul className="divide-y divide-line">{rows.map(d => <li key={d.id} className="grid items-center gap-x-6 gap-y-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[1.4fr_1fr_1fr]">
    <div><div className="font-semibold">{label(d.channel)}</div><div className="text-[13px] text-soft">{pieces(d.quantity, d.kind)} each {d.per}</div></div>
    <div>{d.promised ? <Bar value={Math.min(100, Math.floor((100 * d.counted) / d.promised))} /> : null}<div className="text-[13px] text-soft">{d.promised != null ? `${d.published} published, ${d.planned} planned, ${d.promised} promised` : `${d.published} published`}</div></div>
    <div className={`sm:text-right ${d.behind ? 'font-semibold text-[#8f2329]' : 'text-soft'}`}>{d.behind ? `${d.behind} missing up to yesterday` : d.due ? 'Nothing missing' : 'Nothing due yet'}</div></li>)}</ul>
}

/** Results in the order people read them: seen, reacted, came, bought. */
export const RESULTS: [string, string][] = [['reach', 'Reach'], ['engagement', 'Engagement'], ['followers', 'Followers'], ['website_visits', 'Website visits'], ['leads', 'Enquiries'], ['bookings', 'Bookings'], ['sales', 'Sales'], ['reviews', 'New Google reviews']]
export const number = (v?: number | null) => (v == null ? '' : new Intl.NumberFormat('en-KE').format(v))
