// Builds the screens for Vercel and tells Vercel to pass data requests to the Laravel server.
// Needs two settings in the Vercel project: BACKEND_URL and PROXY_KEY. See docs/DEPLOYMENT.md.
import { spawnSync } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const stop = text => { console.error('\n' + text + '\n'); process.exit(1) }
const { BACKEND_URL = '', PROXY_KEY = '' } = process.env
let backend
try { backend = new URL(BACKEND_URL.trim()) } catch { stop('Set BACKEND_URL in the Vercel project settings to the address of your Laravel server, for example https://api.example.com') }
if (backend.protocol !== 'https:' || backend.pathname !== '/' || backend.search) stop('BACKEND_URL must start with https:// and have nothing after the server name.')
if (backend.host === process.env.VERCEL_PROJECT_PRODUCTION_URL) stop('BACKEND_URL is the address of this Vercel site. It must be the address of your Laravel server.')
if (PROXY_KEY.length < 32) stop('Set PROXY_KEY in the Vercel project settings to at least 32 random characters. SAK_PROXY_KEY on the server must be the same.')

const here = dirname(fileURLToPath(import.meta.url)), out = join(here, '..', '.vercel', 'output')
rmSync(out, { recursive: true, force: true })
const run = (file, ...args) => { if (spawnSync(process.execPath, [join(here, 'node_modules', file), ...args], { cwd: here, stdio: 'inherit' }).status !== 0) process.exit(1) }
run('typescript/bin/tsc', '--noEmit')
run('vite/bin/vite.js', 'build', '--base', '/', '--outDir', join(out, 'static'), '--emptyOutDir')

const forward = path => ({
  src: `^/${path}/(.*)$`,
  dest: `${backend.origin}/${path}/$1`,
  headers: { 'x-vercel-enable-rewrite-caching': '0' },
  transforms: [{ type: 'request.headers', op: 'set', target: { key: 'x-sak-proxy-key' }, args: '$PROXY_KEY', env: ['PROXY_KEY'] }],
})
mkdirSync(out, { recursive: true })
writeFileSync(join(out, 'config.json'), JSON.stringify({
  version: 3,
  routes: [
    { src: '^/.*$', headers: { 'X-Content-Type-Options': 'nosniff', 'X-Frame-Options': 'DENY', 'Referrer-Policy': 'same-origin' }, continue: true },
    { src: '^/assets/.*$', headers: { 'Cache-Control': 'public, max-age=31536000, immutable' }, continue: true },
    forward('api'),
    forward('sanctum'),
    { handle: 'filesystem' },
    { src: '^/assets/.*$', status: 404, headers: { 'Cache-Control': 'no-store' } },
    { src: '^/.*$', dest: '/index.html' },
  ],
}, null, 2))
console.log(`Data requests go to ${backend.origin}`)
