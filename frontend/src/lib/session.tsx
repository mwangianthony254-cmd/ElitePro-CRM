import { createContext, useContext, useEffect, type ReactNode } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api, ApiError, type Row } from './api'

const Ctx = createContext<{ me: Row | null; loading: boolean; error: Error | null; can: (p: string) => boolean; setMe: (m: Row | null) => void }>(null!)

export function SessionProvider({ children }: { children: ReactNode }) {
  const qc = useQueryClient()
  const { data, isLoading, error } = useQuery<Row | null>({
    queryKey: ['me'], staleTime: Infinity, retry: false,
    queryFn: () => api.get('me').catch(e => { if (e instanceof ApiError && e.status === 401) return null; throw e }),
  })
  const setMe = (m: Row | null) => { qc.removeQueries({ predicate: q => q.queryKey[0] !== 'me' }); qc.setQueryData(['me'], m) }
  useEffect(() => {
    const out = () => setMe(null)
    window.addEventListener('signed-out', out)
    return () => window.removeEventListener('signed-out', out)
  })
  return <Ctx.Provider value={{ me: data ?? null, loading: isLoading, error, setMe, can: p => !!data?.permissions.includes(p) }}>{children}</Ctx.Provider>
}

export const useSession = () => useContext(Ctx)
export const useLookups = () => useQuery<Row>({ queryKey: ['lookups'], queryFn: () => api.get('lookups'), staleTime: 60_000 }).data ?? {}
