// Probe for design 0083: drive Chrome(ium), Firefox and WebKit through "Open in Taskpath"
// on Nextcloud 33 and 35, and join what each browser saw with what the receiver recorded.
// Usage: node run.mjs [chromium,firefox,webkit] [33,35]   (receiver.mjs must be running)
import { chromium, firefox, webkit } from 'playwright'
import fs from 'node:fs'
import path from 'node:path'

const OUT = process.env.PROBE_OUT || path.resolve('out')
const BROWSERS = { chromium, firefox, webkit }
const which = (process.argv[2] || 'chromium,firefox,webkit').split(',')
const versions = (process.argv[3] || '33,35').split(',')
const VARIANTS_A = ['default', 'meta-origin', 'meta-strict-origin', 'meta-no-referrer', 'header-strict-origin-when-cross-origin', 'no-form-action']

function launch(name) {
  const opts = { headless: true, proxy: { server: 'http://127.0.0.1:18480' } }
  // Playwright turns popup blocking off by default; turn it back on, as in a real browser.
  if (name === 'chromium') Object.assign(opts, { channel: 'chromium', ignoreDefaultArgs: ['--disable-popup-blocking'] })
  if (name === 'firefox') opts.firefoxUserPrefs = { 'dom.disable_open_during_load': true }
  return BROWSERS[name].launch(opts)
}

const requests = () => fs.readFileSync(path.join(OUT, 'requests.jsonl'), 'utf8').trim().split('\n').map((l) => JSON.parse(l))

async function attempt(context, page, label, click, popupWait = 8000) {
  const consoleLines = []
  await page.bringToFront()
  const popupP = context.waitForEvent('page', { timeout: popupWait }).catch(() => null)
  page.on('console', (m) => consoleLines.push(m.text()))
  await click()
  const popup = await popupP
  const result = { label, popup_opened: !!popup }
  if (popup) {
    popup.on('console', (m) => consoleLines.push('popup: ' + m.text()))
    try {
      await popup.waitForURL(/taskpath\.test\/landing/, { timeout: 10000 })
      const run = new URL(popup.url()).searchParams.get('run')
      result.landed = true
      result.run = run
      result.cookies_on_landing = JSON.parse(await popup.locator('#cookies').textContent())
      // A same-site navigation later: are the cookies stored, not just sent once?
      await popup.goto(`https://taskpath.test/again?run=${run}`)
      result.cookies_on_next_request = JSON.parse(await popup.locator('#cookies').textContent())
      const redeem = requests().find((r) => r.kind === 'redeem' && r.run === run)
      result.redeem = { origin: redeem.headers.origin, referer: redeem.headers.referer, sec_fetch_site: redeem.headers['sec-fetch-site'], cookies_sent_on_post: Object.keys(redeem.cookies_sent), known_ticket: redeem.known_ticket, claims: redeem.claims?.user }
    } catch (e) {
      result.landed = false
      result.final_url = popup.url()
      result.error = e.message.split('\n')[0]
    }
    await popup.close()
  }
  result.console = consoleLines.filter((l) => !/Notification|Polling interval|background fetcher|Failed to load resource/i.test(l))
  result.probe_log = await page.locator('#probe-log').textContent()
  page.removeAllListeners('console')
  return result
}

async function signedInPage(browser, base) {
  const context = await browser.newContext({ ignoreHTTPSErrors: true })
  const page = await context.newPage()
  await page.goto(`${base}/login`)
  await page.fill('#user', 'alice')
  await page.fill('#password', 'probe-pass-alice')
  await Promise.all([page.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 30000 }), page.press('#password', 'Enter')])
  await page.goto(`${base}/apps/taskpath/open?return_to=/landing`)
  return { context, page }
}

const file = path.join(OUT, `results-${which.join('-')}-${versions.join('-')}.json`)
const results = []
for (const name of which) {
  for (const v of versions) {
    const base = `https://nc${v}.test`
    // A fresh browser per run: in headless Chromium, a blocked popup could leave the whole
    // browser unable to load pages afterwards.
    let browser = await launch(name)
    let { context, page } = await signedInPage(browser, base)
    const row = { browser: name, browser_version: browser.version(), nextcloud: v, attempts: [] }
    row.attempts.push(await attempt(context, page, 'B fetch then submit to _blank', () => page.click('#probe-b')))
    row.attempts.push(await attempt(context, page, 'C open tab on click, fetch, submit into it', () => page.click('#probe-c')))
    for (const rp of VARIANTS_A) {
      await page.selectOption('#probe-rp', rp)
      row.attempts.push(await attempt(context, page, `A rp=${rp}`, () => page.click('#probe-a')))
    }
    await browser.close()
    browser = await launch(name);
    ({ context, page } = await signedInPage(browser, base))
    row.attempts.push(await attempt(context, page, 'B with a 6 s mint', () => page.click('#probe-b-slow'), 20000))
    row.probe_log = await page.locator('#probe-log').textContent()
    await browser.close()
    results.push(row)
    fs.writeFileSync(file, JSON.stringify(results, null, 2))
    console.log(JSON.stringify(row, null, 1))
  }
}
