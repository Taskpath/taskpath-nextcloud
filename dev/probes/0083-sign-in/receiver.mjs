// Probe for design 0083. A tiny stand-in for Taskpath plus the plumbing to give every
// party its own site over HTTPS on one laptop:
//
//   forward proxy  127.0.0.1:18480  browsers use it; CONNECT *.test -> the TLS front
//   TLS front      127.0.0.1:18443  self-signed cert for nc33.test, nc35.test, taskpath.test;
//                                   routes by Host: ncNN.test -> Nextcloud container, taskpath.test -> receiver
//   receiver API   0.0.0.0:18490    plain HTTP, what the Nextcloud server calls (host.docker.internal)
//
// The receiver records every request it cares about in out/requests.jsonl and out/events.jsonl.
import http from 'node:http'
import http2 from 'node:http2'
import net from 'node:net'
import fs from 'node:fs'
import crypto from 'node:crypto'
import path from 'node:path'
import { execFileSync } from 'node:child_process'

const OUT = process.env.PROBE_OUT || path.resolve('out')
const CERT = process.env.PROBE_CERT || path.join(OUT, 'cert')
fs.mkdirSync(OUT, { recursive: true })
const NEXTCLOUDS = { 'nc33.test': 18433, 'nc35.test': 18435 }
const tickets = new Map()
// Browsers drop connections mid-request (closed tabs, aborted fetches); log it and keep serving.
process.on('uncaughtException', (e) => console.error('ignored:', e.code || e.message))

const record = (file, obj) => fs.appendFileSync(path.join(OUT, file), JSON.stringify({ at: new Date().toISOString(), ...obj }) + '\n')
const body = (req) => new Promise((resolve) => { let b = ''; req.on('data', (c) => (b += c)); req.on('end', () => resolve(b)) })
const cookies = (req) => Object.fromEntries((req.headers.cookie || '').split(/;\s*/).filter(Boolean).map((c) => c.split('=')))
const pick = (h) => ({ origin: h.origin ?? null, referer: h.referer ?? null, 'sec-fetch-site': h['sec-fetch-site'] ?? null, 'sec-fetch-mode': h['sec-fetch-mode'] ?? null, 'sec-fetch-dest': h['sec-fetch-dest'] ?? null, 'user-agent': h['user-agent'] })

// Server to server, from the Nextcloud app.
async function api(req, res) {
  const raw = await body(req)
  if (req.method === 'POST' && req.url === '/api/v1/sign_in_tickets') {
    const claims = JSON.parse(raw)
    // A slow Taskpath: does the new tab still open when the click is seconds old?
    if (claims.variant?.delay) await new Promise((r) => setTimeout(r, claims.variant.delay * 1000))
    const ticket = crypto.randomBytes(32).toString('base64url')
    tickets.set(ticket, { claims, minted: Date.now() })
    record('requests.jsonl', { kind: 'mint', authorization: req.headers.authorization ? 'present' : 'missing', claims })
    res.writeHead(201, { 'content-type': 'application/json' })
    return res.end(JSON.stringify({ ticket }))
  }
  if (req.method === 'POST' && req.url === '/api/v1/probe/events') {
    record('events.jsonl', JSON.parse(raw))
    res.writeHead(204)
    return res.end()
  }
  res.writeHead(404)
  res.end()
}

// The browser side of "Taskpath".
async function taskpath(req, res) {
  const url = new URL(req.url, 'https://taskpath.test')
  if (req.method === 'POST' && url.pathname === '/nextcloud/sign_in') {
    const form = new URLSearchParams(await body(req))
    const t = tickets.get(form.get('ticket'))
    const run = crypto.randomBytes(6).toString('hex')
    record('requests.jsonl', { kind: 'redeem', run, known_ticket: !!t, claims: t?.claims ?? null, headers: pick(req.headers), cookies_sent: cookies(req) })
    tickets.delete(form.get('ticket'))
    // One cookie per SameSite variant, so one redeem answers all of them.
    res.writeHead(303, {
      location: `/landing?run=${run}`,
      'set-cookie': [
        `s_lax=${run}; Path=/; HttpOnly; Secure; SameSite=Lax`,
        `s_strict=${run}; Path=/; HttpOnly; Secure; SameSite=Strict`,
        `s_none=${run}; Path=/; HttpOnly; Secure; SameSite=None`,
        `s_unset=${run}; Path=/; HttpOnly; Secure`,
      ],
      'referrer-policy': 'no-referrer',
      'cache-control': 'no-store',
    })
    return res.end()
  }
  if (req.method === 'GET' && (url.pathname === '/landing' || url.pathname === '/again')) {
    const run = url.searchParams.get('run')
    record('requests.jsonl', { kind: url.pathname.slice(1), run, headers: pick(req.headers), cookies_sent: cookies(req) })
    res.writeHead(200, { 'content-type': 'text/html' })
    return res.end(`<!doctype html><title>Taskpath probe</title><h1 id="landed">landed ${run}</h1><pre id="cookies">${JSON.stringify(cookies(req))}</pre>`)
  }
  if (req.method === 'GET' && url.pathname === '/') {
    res.writeHead(200, { 'content-type': 'text/html' })
    return res.end('<!doctype html><title>Taskpath probe</title><h1>Taskpath probe receiver</h1>')
  }
  res.writeHead(404)
  res.end()
}

http.createServer(api).listen(18490, '0.0.0.0')

function ensureCert() {
  if (fs.existsSync(path.join(CERT, 'key.pem'))) return
  fs.mkdirSync(CERT, { recursive: true })
  execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '2', '-subj', '/CN=probe.test',
    '-addext', 'subjectAltName=DNS:nc33.test,DNS:nc35.test,DNS:taskpath.test',
    '-keyout', path.join(CERT, 'key.pem'), '-out', path.join(CERT, 'cert.pem')], { stdio: 'ignore' })
}
ensureCert()

// HTTP/2 (with HTTP/1.1 fallback), so a browser multiplexes on one connection per host: with
// HTTP/1.1 through the tunnel, Chromium's per-host pool jammed during long runs.
const HOP = ['connection', 'keep-alive', 'transfer-encoding', 'upgrade', 'proxy-connection', 'http2-settings']
const tls = http2.createSecureServer({ allowHTTP1: true, key: fs.readFileSync(path.join(CERT, 'key.pem')), cert: fs.readFileSync(path.join(CERT, 'cert.pem')) }, (req, res) => {
  const host = (req.headers[':authority'] || req.headers.host || '').split(':')[0]
  if (host === 'taskpath.test') return taskpath(req, res)
  const port = NEXTCLOUDS[host]
  if (!port) { res.writeHead(502); return res.end('unknown host') }
  const headers = Object.fromEntries(Object.entries(req.headers).filter(([k]) => !k.startsWith(':') && !HOP.includes(k)))
  headers.host = host
  headers['x-forwarded-proto'] = 'https'
  const up = http.request({ agent: false, host: '127.0.0.1', port, method: req.method, path: req.url, headers }, (r) => {
    const out = Object.fromEntries(Object.entries(r.headers).filter(([k]) => !HOP.includes(k)))
    res.writeHead(r.statusCode, out)
    r.pipe(res)
  })
  up.on('error', (e) => { res.writeHead(502); res.end(String(e)) })
  req.pipe(up)
})
tls.keepAliveTimeout = 120000
tls.headersTimeout = 125000
tls.listen(18443, '127.0.0.1')

const proxy = http.createServer((req, res) => { res.writeHead(400); res.end('https only') })
proxy.on('connect', (req, socket, head) => {
  const [host] = req.url.split(':')
  if (!(host in NEXTCLOUDS) && host !== 'taskpath.test') { socket.end('HTTP/1.1 403 Forbidden\r\n\r\n'); return }
  const up = net.connect(18443, '127.0.0.1', () => {
    socket.write('HTTP/1.1 200 Connection Established\r\n\r\n')
    up.write(head)
    up.pipe(socket)
    socket.pipe(up)
  })
  up.on('error', () => socket.destroy())
  socket.on('error', () => up.destroy())
})
proxy.listen(18480, '127.0.0.1')
console.log('receiver up: proxy :18480, tls :18443, api :18490, out', OUT)
