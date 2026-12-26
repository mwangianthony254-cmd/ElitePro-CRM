import { useState, type FormEvent, type ReactNode } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { QRCodeSVG } from 'qrcode.react'
import { api, type Row } from '../lib/api'
import { Brand } from '../lib/shell'
import { useSession } from '../lib/session'
import { Button, Facts, Page, Panel } from '../lib/ui'

function Frame({ title, children }: { title: string; children: ReactNode }) {
  return <div className="grid min-h-dvh lg:grid-cols-[2fr_3fr]">
    <div className="flex flex-col sidebar justify-between p-8 text-white lg:p-12"><Brand />
      <p className="mt-6 hidden max-w-sm text-4xl leading-tight font-bold tracking-tight lg:block">Every client, project and consultant in one place.</p><div className="hidden lg:block" /></div>
    <main className="flex items-start justify-center p-6 pt-10 lg:items-center lg:p-12"><div className="w-full max-w-sm"><h1 className="mb-6">{title}</h1>{children}</div></main>
  </div>
}
function useForm(run: () => Promise<any>) {
  const [error, setError] = useState(''), [busy, setBusy] = useState(false)
  const submit = async (e: FormEvent) => { e.preventDefault(); setBusy(true); setError(''); try { await run() } catch (x) { setError((x as Error).message) } finally { setBusy(false) } }
  return { submit, busy, alert: error && <p role="alert" className="rounded-md bg-[#fbe6e6] px-3 py-2 font-medium text-[#8f2329]">{error}</p> }
}
function Input({ label, value, set, ...p }: { label: string; value: string; set: (v: string) => void } & Omit<React.InputHTMLAttributes<HTMLInputElement>, 'value'>) {
  return <label className="block font-semibold">{label}<input className="input mt-1.5 h-11 font-normal" required value={value} onChange={e => set(e.target.value)} {...p} /></label>
}

export function Login() {
  const { setMe } = useSession()
  const [mode, setMode] = useState<'login' | 'code' | 'forgot' | 'sent'>('login')
  const [email, setEmail] = useState(''), [password, setPassword] = useState(''), [code, setCode] = useState('')
  const f = useForm(async () => {
    if (mode === 'forgot') { await api.post('forgot-password', { email }); return setMode('sent') }
    const r: Row = mode === 'code' ? await api.post('login/challenge', { code }) : await api.post('login', { email, password })
    r.two_factor ? setMode('code') : setMe(r)
  })
  if (mode === 'sent') return <Frame title="Check your email"><p>If {email} has an account, a link to set a password is on its way.</p><Button className="mt-6" onClick={() => setMode('login')}>Back to sign in</Button></Frame>
  return <Frame title={mode === 'login' ? 'Sign in' : mode === 'code' ? 'Enter your code' : 'Reset your password'}><form onSubmit={f.submit} className="space-y-4" key={mode}>
    {mode === 'code' ? <><p className="text-soft">Open your authenticator app and enter the 6-digit code, or use a recovery code.</p><Input label="Code" value={code} set={setCode} autoComplete="one-time-code" autoFocus /></>
      : <><Input label="Email" type="email" value={email} set={setEmail} autoComplete="username" autoFocus />{mode === 'login' && <Input label="Password" type="password" value={password} set={setPassword} autoComplete="current-password" />}</>}
    {f.alert}
    <Button type="submit" kind="primary" disabled={f.busy} className="h-11 w-full">{f.busy ? 'Please wait…' : mode === 'login' ? 'Sign in' : mode === 'code' ? 'Continue' : 'Email me a link'}</Button>
    <button type="button" className="link" onClick={() => setMode(mode === 'login' ? 'forgot' : 'login')}>{mode === 'login' ? 'Forgot your password?' : 'Back to sign in'}</button>
  </form></Frame>
}

export function SetPassword() {
  const [q] = useSearchParams(), [a, setA] = useState(''), [b, setB] = useState(''), [done, setDone] = useState(false)
  const f = useForm(async () => {
    if (a !== b) throw new Error('The two passwords do not match.')
    await api.post('reset-password', { token: q.get('token'), email: q.get('email'), password: a, password_confirmation: b }); setDone(true)
  })
  if (done) return <Frame title="Password set"><p className="mb-6">You can now sign in with your new password.</p><Link className="link" to="/login">Go to sign in</Link></Frame>
  return <Frame title="Choose a password"><form onSubmit={f.submit} className="space-y-4"><p className="text-soft">Use at least 12 characters, with letters and numbers.</p>
    <Input label="New password" type="password" minLength={12} value={a} set={setA} autoComplete="new-password" /><Input label="Repeat password" type="password" value={b} set={setB} autoComplete="new-password" />{f.alert}
    <Button type="submit" kind="primary" disabled={f.busy} className="h-11 w-full">Set password</Button></form></Frame>
}

export function TwoFactorSetup({ inside }: { inside?: boolean }) {
  const { me, setMe } = useSession()
  const [setup, setSetup] = useState<Row | null>(null), [code, setCode] = useState(''), [codes, setCodes] = useState<string[] | null>(null)
  const start = useForm(async () => setSetup(await api.post('two-factor/setup')))
  const confirm = useForm(async () => setCodes((await api.post('two-factor/confirm', { code })).recovery_codes))
  const body = codes ? <div className="space-y-4"><p>Two-factor authentication is on. Save these recovery codes somewhere safe. Each one works once if you lose your phone, and they will not be shown again.</p>
      <ul className="grid grid-cols-2 gap-2 rounded-md bg-page p-4 font-mono">{codes.map(c => <li key={c}>{c}</li>)}</ul><Button kind="primary" onClick={async () => setMe(await api.get('me'))}>I have saved them</Button></div>
    : setup ? <form onSubmit={confirm.submit} className="space-y-4"><p>Scan this with an authenticator app such as Google Authenticator, then enter the code it shows.</p><div className="inline-block border border-line bg-white p-3"><QRCodeSVG value={setup.url} size={176} title="Two-factor setup code" /></div>
      <p className="text-soft">Cannot scan it? Enter this key: <span className="font-mono break-all text-ink">{setup.secret}</span></p><Input label="6-digit code" value={code} set={setCode} inputMode="numeric" autoComplete="one-time-code" maxLength={6} />{confirm.alert}<Button type="submit" kind="primary" disabled={confirm.busy}>Turn on</Button></form>
    : <form onSubmit={start.submit} className="space-y-4"><p>{me!.must_set_up_two_factor ? 'Your role handles sensitive information, so you need a second step when you sign in.' : 'Add a second step to your sign-in with an authenticator app.'}</p>{start.alert}<Button type="submit" kind="primary">Set up authenticator</Button></form>
  if (!inside) return <Frame title="Protect your account">{body}</Frame>
  return <Page title="Your account"><div className="grid gap-5 lg:grid-cols-2"><Panel title="Profile"><Facts items={[['Name', me!.name], ['Email', me!.email], ['Role', me!.role?.name], ['Department', me!.department]]} /></Panel>
    <Panel title="Two-factor authentication">{me!.two_factor_enabled && !codes ? <p>On. You enter a code from your authenticator app each time you sign in.</p> : body}</Panel></div></Page>
}
