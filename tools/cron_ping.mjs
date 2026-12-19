#!/usr/bin/env node
/**
 * Calls the GoalSpace cron endpoint from GitHub Actions.
 *
 * InfinityFree fronts the site with a JS challenge that sets a "__test" cookie.
 * That challenge is plain AES-128-CBC over three hex blobs embedded in the
 * page, so we can reproduce it here without a browser.
 *
 * Env: CRON_URL = https://<host>/cron.php?token=<token>&task=all
 */
import crypto from 'node:crypto';

const url = process.env.CRON_URL;
if (!url) {
  console.error('CRON_URL is not set');
  process.exit(1);
}

const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

function solveChallenge(html) {
  const m = [...html.matchAll(/toNumbers\("([0-9a-f]{32})"\)/g)].map((x) => x[1]);
  if (m.length < 3) return null;
  const key = Buffer.from(m[0], 'hex');
  const iv = Buffer.from(m[1], 'hex');
  const ct = Buffer.from(m[2], 'hex');
  const d = crypto.createDecipheriv('aes-128-cbc', key, iv);
  d.setAutoPadding(false);
  const plain = Buffer.concat([d.update(ct), d.final()]);
  return '__test=' + plain.toString('hex');
}

async function hit(cookie) {
  const res = await fetch(url, {
    headers: {
      'User-Agent': UA,
      Accept: 'text/html,application/json;q=0.9,*/*;q=0.8',
      ...(cookie ? { Cookie: cookie } : {}),
    },
    redirect: 'follow',
  });
  const body = await res.text();
  return { status: res.status, body };
}

let r = await hit('');
if (r.body.includes('slowAES.decrypt')) {
  const cookie = solveChallenge(r.body);
  if (!cookie) {
    console.error('challenge found but could not be solved');
    process.exit(1);
  }
  r = await hit(cookie);
}

console.log(`HTTP ${r.status}`);
console.log(r.body.slice(0, 1000));

if (r.status < 200 || r.status >= 300) process.exit(1);
try {
  const j = JSON.parse(r.body);
  if (!j.ok) process.exit(1);
} catch {
  console.error('response was not JSON');
  process.exit(1);
}
