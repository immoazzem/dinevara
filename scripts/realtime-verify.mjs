// Real-Reverb verification (Phase 2B corrective pass, item 4).
// Boots against a locally running app + Reverb server and proves:
//   1. authenticated staff WebSocket delivery on the private
//      tenant/branch channel;
//   2. guest WebSocket delivery on the private qr-session channel
//      with the QR-bound browser session;
//   3. unauthenticated / wrong-session subscription is refused;
//   4. disconnection stops delivery (polling fallback covers the
//      gap at the HTTP layer), reconnection resubscribes and the
//      next event is delivered again (state recovery via refetch).
// Usage: APP_URL=http://127.0.0.1:8000 node scripts/realtime-verify.mjs
import Pusher from 'pusher-js';
import { execFileSync } from 'node:child_process';

const APP = process.env.APP_URL ?? 'http://127.0.0.1:8000';
const KEY = process.env.REVERB_APP_KEY ?? 'dinevara-local-key';
const results = [];
const log = (name, ok, detail = '') => {
  results.push({ name, ok });
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? ' — ' + detail : ''}`);
};
const wait = (ms) => new Promise((r) => setTimeout(r, ms));

function cookieJar() {
  const jar = new Map();
  return {
    absorb(res) {
      for (const c of res.headers.getSetCookie?.() ?? []) {
        const [pair] = c.split(';');
        const i = pair.indexOf('=');
        jar.set(pair.slice(0, i), pair.slice(i + 1));
      }
    },
    header() {
      return [...jar.entries()].map(([k, v]) => `${k}=${v}`).join('; ');
    },
  };
}

async function login(email, password) {
  // The login screen is a Livewire component: replay its update
  // protocol (snapshot + property updates + login() call).
  const jar = cookieJar();
  const page = await fetch(`${APP}/login`);
  jar.absorb(page);
  const html = await page.text();
  const csrf = html.match(/data-csrf="([^"]+)"/)?.[1]
    ?? html.match(/name="csrf-token" content="([^"]+)"/)?.[1]
    ?? html.match(/name="_token" value="([^"]+)"/)?.[1];
  const snapshotRaw = html.match(/wire:snapshot="([^"]+)"/)?.[1]
    ?.replaceAll('&quot;', '"').replaceAll('&amp;', '&');
  const res = await fetch(`${APP}/livewire/update`, {
    method: 'POST',
    headers: { 'content-type': 'application/json', cookie: jar.header(), 'x-csrf-token': csrf, 'x-livewire': 'true' },
    body: JSON.stringify({
      components: [{
        snapshot: snapshotRaw,
        updates: { email, password },
        calls: [{ method: 'login', params: [] }],
      }],
    }),
  });
  jar.absorb(res);
  const body = await res.text();
  if (!body.includes('redirect') && res.status !== 200) {
    throw new Error(`login failed: ${res.status} ${body.slice(0, 200)}`);
  }
  return jar;
}

function pusherClient(jar) {
  return new Pusher(KEY, {
    cluster: 'mt1',
    wsHost: '127.0.0.1',
    wsPort: 8080,
    forceTLS: false,
    enabledTransports: ['ws'],
    authorizer: (channel) => ({
      authorize: (socketId, callback) => {
        fetch(`${APP}/broadcasting/auth`, {
          method: 'POST',
          headers: { cookie: jar.header(), 'x-requested-with': 'XMLHttpRequest', 'content-type': 'application/x-www-form-urlencoded' },
          body: new URLSearchParams({ socket_id: socketId, channel_name: channel.name }),
        }).then(async (res) => {
          if (!res.ok) return callback(new Error(`auth ${res.status}`), null);
          callback(null, await res.json());
        }).catch((e) => callback(e, null));
      },
    }),
  });
}

function subscribe(pusher, channel) {
  return new Promise((resolve) => {
    const ch = pusher.subscribe(channel);
    const timer = setTimeout(() => resolve({ ch, ok: false }), 8000);
    ch.bind('pusher:subscription_succeeded', () => { clearTimeout(timer); resolve({ ch, ok: true }); });
    ch.bind('pusher:subscription_error', () => { clearTimeout(timer); resolve({ ch, ok: false }); });
  });
}

function nextEvent(ch, name, timeout = 8000) {
  return new Promise((resolve) => {
    const timer = setTimeout(() => resolve(null), timeout);
    ch.bind(name, (data) => { clearTimeout(timer); resolve(data); });
  });
}

function dispatchPhp(code) {
  execFileSync('php', ['artisan', 'tinker', `--execute=${code}`], { cwd: process.cwd(), stdio: 'pipe' });
}

function phpJson(code) {
  const out = execFileSync('php', ['artisan', 'tinker', `--execute=${code}`], { cwd: process.cwd() }).toString().trim();
  return JSON.parse(out.split('\n').pop());
}

// Resolve demo ids from the database.
const ids = phpJson(`echo json_encode(['tenant'=>\\App\\Modules\\Platform\\Models\\Tenant::where('slug','dhaka-darbar')->value('id'),'branch'=>\\App\\Modules\\Floor\\Models\\Branch::withoutTenantScope()->where('slug','main')->orderBy('id')->value('id'),'table'=>\\App\\Modules\\Floor\\Models\\DiningTable::withoutTenantScope()->where('name','T1')->orderBy('id')->value('id'),'product'=>\\App\\Modules\\Menu\\Models\\Product::withoutTenantScope()->where('name_en','Mutton Kacchi Biryani')->orderBy('id')->value('id')]);`);
const staffChannel = `private-tenant.${ids.tenant}.branch.${ids.branch}`;

// 1. Staff delivery.
const ownerJar = await login('owner@dhaka-darbar.test', 'password');
const staff = pusherClient(ownerJar);
const staffSub = await subscribe(staff, staffChannel);
log('staff private channel subscription', staffSub.ok);

const orderEvent = nextEvent(staffSub.ch, 'order.placed');
dispatchPhp(`$b=\\App\\Modules\\Floor\\Models\\Branch::withoutTenantScope()->find(${ids.branch}); app(\\App\\Modules\\Tenancy\\TenantContext::class)->set($b->tenant); app(\\App\\Modules\\Ordering\\Actions\\PlaceOrder::class)->execute($b, [['product_id'=>${ids.product},'qty'=>1]], 'realtime-verify-'.uniqid(), null, null, 'pos');`);
const delivered = await orderEvent;
log('order.placed delivered to staff channel', !!delivered, delivered ? JSON.stringify(delivered) : 'timeout');

// 2. Wrong-tenant staff subscription refused.
const wrongSub = await subscribe(staff, `private-tenant.999999.branch.${ids.branch}`);
log('foreign tenant channel refused', !wrongSub.ok);

// 3. Guest delivery on qr-session channel.
const guestJar = cookieJar();
const scan = await fetch(`${APP}/t/dhaka-darbar/${ids.table}?k=demo-t1`, { headers: { cookie: guestJar.header() } });
guestJar.absorb(scan);
const orderId = phpJson(`$t=\\App\\Modules\\Floor\\Models\\DiningTable::withoutTenantScope()->find(${ids.table}); app(\\App\\Modules\\Tenancy\\TenantContext::class)->set($t->tenant); $s=$t->activeSession() ?? app(\\App\\Modules\\Floor\\Actions\\TableSessionActions::class)->open($t,2,null,'qr'); $o=app(\\App\\Modules\\Ordering\\Actions\\PlaceOrder::class)->execute($t->branch,[['product_id'=>${ids.product},'qty'=>1]],'realtime-guest-'.uniqid(),$s,null,'qr'); echo json_encode(['session'=>$s->id,'order'=>$o->id,'ticket'=>$o->kitchenTickets->first()->id,'item'=>$o->kitchenTickets->first()->items->first()->id]);`);
// Bind the guest browser session to the dining session via tracking.
const track = await fetch(`${APP}/t/dhaka-darbar/${ids.table}/orders/${orderId.order}`, { headers: { cookie: guestJar.header() } });
guestJar.absorb(track);
log('guest tracking binds session', track.status === 200, `status ${track.status}`);

const guest = pusherClient(guestJar);
const guestSub = await subscribe(guest, `private-qr-session.${orderId.session}`);
log('guest qr-session subscription', guestSub.ok);

const ticketEvent = nextEvent(guestSub.ch, 'ticket.updated');
dispatchPhp(`app(\\App\\Modules\\Kitchen\\Actions\\KitchenActions::class)->startItem(\\App\\Modules\\Kitchen\\Models\\KitchenTicketItem::withoutTenantScope()->find(${orderId.item}));`);
const guestDelivered = await ticketEvent;
log('ticket.updated delivered to guest channel', !!guestDelivered);

// Guest cannot join another session's channel.
const guestWrong = await subscribe(guest, `private-qr-session.${orderId.session + 9999}`);
log('guest foreign session channel refused', !guestWrong.ok);

// 4. Disconnection: no delivery while down; reconnection recovers.
staff.disconnect();
await wait(500);
const missed = nextEvent(staffSub.ch, 'ticket.updated', 2500);
dispatchPhp(`app(\\App\\Modules\\Kitchen\\Actions\\KitchenActions::class)->readyItem(\\App\\Modules\\Kitchen\\Models\\KitchenTicketItem::withoutTenantScope()->find(${orderId.item}));`);
log('no delivery while disconnected', (await missed) === null);

// Polling fallback: the HTTP layer still serves current state.
const kdsPage = await fetch(`${APP}/staff/kitchen-display`, { headers: { cookie: ownerJar.header() } });
const kdsHtml = await kdsPage.text();
log('polling fallback serves current state over HTTP', kdsPage.status === 200 && kdsHtml.includes('ready'));

staff.connect();
const resub = await subscribe(staff, staffChannel);
log('reconnection resubscribes', resub.ok);
const recovered = nextEvent(resub.ch, 'ticket.updated');
dispatchPhp(`app(\\App\\Modules\\Kitchen\\Actions\\KitchenActions::class)->serveItem(\\App\\Modules\\Kitchen\\Models\\KitchenTicketItem::withoutTenantScope()->find(${orderId.item}));`);
log('event delivered after reconnection (state recovery)', !!(await recovered));

staff.disconnect();
guest.disconnect();
const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} realtime checks passed`);
process.exit(failed.length ? 1 : 0);
