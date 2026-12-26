import { useEffect } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Bell } from 'lucide-react'
import { api, type Row } from './api'
import { dateTime } from './format'
import { useAct } from './ui'

const MINUTE = 60_000
/** Checks once a minute, but only while someone is using the page, so an unattended screen still signs out. */
export function useLatest() {
  const q = useQuery({ queryKey: ['alerts', 'latest'], queryFn: () => api.get('alerts?per_page=6') }), { refetch } = q
  useEffect(() => {
    let active = Date.now()
    const touch = () => { active = Date.now() }
    const timer = setInterval(() => { if (!document.hidden && Date.now() - active < 5 * MINUTE) refetch() }, MINUTE)
    document.addEventListener('pointermove', touch); document.addEventListener('keydown', touch)
    return () => { clearInterval(timer); document.removeEventListener('pointermove', touch); document.removeEventListener('keydown', touch) }
  }, [refetch])
  return q
}

export function AlertRow({ a, onGo }: { a: Row; onGo?: () => void }) {
  const { act } = useAct()
  return <Link to={a.link} onClick={() => { onGo?.(); if (!a.read_at) act(() => api.post('alerts/read', { ids: [a.id] })) }} className="flex gap-3 rounded-md px-3 py-2.5 hover:bg-rose-pale">
    <span className={`mt-1.5 size-2 shrink-0 rounded-full ${a.read_at ? 'bg-transparent' : 'bg-rose-deep'}`}>{!a.read_at && <span className="sr-only">Unread</span>}</span>
    <span className="min-w-0"><span className={`block break-words ${a.read_at ? '' : 'font-semibold'}`}>{a.text}</span><span className="block text-[13px] text-soft">{a.about}</span><span className="block text-[13px] text-soft">{a.by ?? 'Automatic'}, {dateTime(a.created_at)}</span></span></Link>
}

export const BellIcon = ({ unread }: { unread: number }) => <span className="relative"><Bell size={21} aria-hidden />{unread > 0 && <span className="absolute -top-2 left-2.5 grid h-[18px] min-w-[18px] place-items-center rounded-full bg-rose-deep px-1 text-[11px] font-bold text-white">{unread > 99 ? '99+' : unread}</span>}</span>