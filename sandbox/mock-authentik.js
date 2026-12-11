// A stand-in for authentik's API, for the sandbox and the automated test: the
// calls the access-request provisioner (class/provisioner/authentik.class.php)
// makes, answered the way authentik 2026.x answers them. No real accounts.
//
//   GET  /api/v3/core/users/?email=|search=|username=|groups_by_name=|page=|page_size=
//        email is exact (case matters, as in authentik); search ignores case
//   GET  /api/v3/core/users/{pk}/      GET /api/v3/core/users/me/
//   GET  /api/v3/core/groups/?name=
//   POST /api/v3/core/groups/{pk}/add_user/ and remove_user/ {pk}
//   GET  /api/v3/flows/instances/?slug=
//   GET  /api/v3/stages/invitation/invitations/?search=
//   POST /api/v3/stages/invitation/invitations/
//
// The token is the service account svc-dolibarr-access, and like its role in
// authentik it may only add and remove members of cgw-dolibarr, cgw-vaultwarden
// and cgw-litellm: other groups answer 403.
//
// Control (for tests):
//   GET  /control       users, groups with their members, invitations, every API call
//   POST /control       {reset, users: [{username, email, name, is_active, type, groups}],
//                        edit: {username, email|is_active}, fail: {status, times},
//                        enroll: {invitation, username}  (signs up with an invitation),
//                        clearCalls}
//
// Environment: PORT (default 9000), TOKEN (default sandbox-authentik-token).
const http = require('node:http');
const crypto = require('node:crypto');

const PORT = Number(process.env.PORT || 9000);
const TOKEN = process.env.TOKEN || 'sandbox-authentik-token';
const PERMITTED = ['cgw-dolibarr', 'cgw-vaultwarden', 'cgw-litellm'];
const GROUPS = ['cgw-admin', 'cgw-board', 'cgw-staff', 'cgw-member', 'cgw-trainer', ...PERMITTED];

let state;
function reset() {
  state = {
    seq: 100,
    users: [{ pk: 22, username: 'svc-dolibarr-access', name: 'svc-dolibarr-access', email: '', is_active: true, is_superuser: false, type: 'service_account', groups: [] }],
    groups: GROUPS.map((name) => ({ pk: crypto.randomUUID(), name })),
    flows: [{ pk: crypto.randomUUID(), slug: 'cgw-invite', name: 'CGW sign-up (invitation)' }],
    invitations: [],
    calls: [],
    fail: { status: 0, times: 0 },
  };
}
reset();

const groupByName = (n) => state.groups.find((g) => g.name === n);
const userOut = (u) => ({ ...u, groups_obj: u.groups.map((pk) => state.groups.find((g) => g.pk === pk)) });
function addUser(b) {
  const u = {
    pk: ++state.seq,
    username: b.username,
    name: b.name || b.username,
    email: b.email || '',
    is_active: b.is_active !== false,
    is_superuser: false,
    type: b.type || 'internal',
    groups: (b.groups || []).map((n) => groupByName(n)?.pk).filter(Boolean),
  };
  state.users.push(u);
  return u;
}
function page(list, q) {
  const size = Math.max(1, Math.min(1000, Number(q.get('page_size') || 20)));
  const p = Math.max(1, Number(q.get('page') || 1));
  const pages = Math.max(1, Math.ceil(list.length / size));
  return {
    pagination: { next: p < pages ? p + 1 : 0, previous: p > 1 ? p - 1 : 0, count: list.length, current: p, total_pages: pages, start_index: (p - 1) * size + 1, end_index: Math.min(list.length, p * size) },
    results: list.slice((p - 1) * size, p * size),
  };
}
const invitationOut = (i) => ({ ...i, flow_obj: state.flows.find((f) => f.pk === i.flow) || null });

const send = (res, code, obj) => {
  res.writeHead(code, { 'content-type': 'application/json' });
  res.end(obj === undefined ? '' : JSON.stringify(obj));
};
function readBody(req) {
  return new Promise((resolve) => {
    let d = '';
    req.on('data', (c) => (d += c));
    req.on('end', () => {
      try { resolve(d ? JSON.parse(d) : {}); } catch { resolve({ __bad: d }); }
    });
  });
}

async function api(req, res, path, q) {
  const b = req.method === 'POST' ? await readBody(req) : {};
  state.calls.push({ method: req.method, path: path + (q.toString() ? `?${q}` : ''), body: b });
  const auth = req.headers.authorization || '';
  if (!auth.startsWith('Bearer ')) return send(res, 403, { detail: 'Authentication credentials were not provided.' });
  if (auth !== `Bearer ${TOKEN}`) return send(res, 401, { detail: 'Token invalid/expired' });
  if (state.fail.times > 0) {
    state.fail.times--;
    return send(res, state.fail.status, { detail: 'Simulated failure' });
  }
  let m;
  if (path === '/core/users/me/' && req.method === 'GET') return send(res, 200, { user: userOut(state.users[0]) });
  if ((m = path.match(/^\/core\/users\/(\d+)\/$/)) && req.method === 'GET') {
    const u = state.users.find((x) => x.pk === Number(m[1]));
    return u ? send(res, 200, userOut(u)) : send(res, 404, { detail: 'No User matches the given query.' });
  }
  if (path === '/core/users/' && req.method === 'GET') {
    let list = state.users;
    if (q.has('email')) list = list.filter((u) => u.email === q.get('email'));
    if (q.has('username')) list = list.filter((u) => u.username === q.get('username'));
    if (q.has('search')) {
      const s = q.get('search').toLowerCase();
      list = list.filter((u) => [u.username, u.name, u.email].some((v) => String(v).toLowerCase().includes(s)));
    }
    if (q.has('groups_by_name')) {
      const g = groupByName(q.get('groups_by_name'));
      list = g ? list.filter((u) => u.groups.includes(g.pk)) : [];
    }
    return send(res, 200, page(list.map(userOut), q));
  }
  if (path === '/core/groups/' && req.method === 'GET') {
    const list = q.has('name') ? state.groups.filter((g) => g.name === q.get('name')) : state.groups;
    return send(res, 200, page(list.map((g) => ({ pk: g.pk, name: g.name, is_superuser: g.name === 'cgw-admin' })), q));
  }
  if ((m = path.match(/^\/core\/groups\/([0-9a-f-]+)\/(add_user|remove_user)\/$/)) && req.method === 'POST') {
    const g = state.groups.find((x) => x.pk === m[1]);
    if (!g) return send(res, 404, { detail: 'No Group matches the given query.' });
    if (!PERMITTED.includes(g.name)) return send(res, 403, { detail: 'You do not have permission to perform this action.' });
    const u = state.users.find((x) => x.pk === Number(b.pk));
    if (!u) return send(res, 404, { detail: 'No User matches the given query.' });
    if (m[2] === 'add_user' && !u.groups.includes(g.pk)) u.groups.push(g.pk);
    if (m[2] === 'remove_user') u.groups = u.groups.filter((x) => x !== g.pk);
    return send(res, 204);
  }
  if (path === '/flows/instances/' && req.method === 'GET') {
    const list = q.has('slug') ? state.flows.filter((f) => f.slug === q.get('slug')) : state.flows;
    return send(res, 200, page(list, q));
  }
  if (path === '/stages/invitation/invitations/' && req.method === 'GET') {
    let list = state.invitations;
    if (q.has('search')) list = list.filter((i) => i.name.toLowerCase().includes(q.get('search').toLowerCase()));
    return send(res, 200, page(list.map(invitationOut), q));
  }
  if (path === '/stages/invitation/invitations/' && req.method === 'POST') {
    if (!/^[-a-zA-Z0-9_]+$/.test(b.name || '')) return send(res, 400, { name: ['Enter a valid “slug” consisting of letters, numbers, underscores or hyphens.'] });
    if (!state.flows.some((f) => f.pk === b.flow)) return send(res, 400, { flow: ['Invalid pk - object does not exist.'] });
    const i = { pk: crypto.randomUUID(), name: b.name, expires: b.expires || null, fixed_data: b.fixed_data || {}, single_use: !!b.single_use, flow: b.flow, created_by: { pk: 22, username: 'svc-dolibarr-access' } };
    state.invitations.push(i);
    return send(res, 201, invitationOut(i));
  }
  return send(res, 404, { detail: 'Not found.' });
}

async function control(req, res) {
  if (req.method === 'POST') {
    const b = await readBody(req);
    if (b.reset) reset();
    if (b.clearCalls) state.calls = [];
    for (const u of b.users || []) addUser(u);
    if (b.edit) {
      const u = state.users.find((x) => x.username === b.edit.username);
      if (u) for (const k of ['email', 'is_active']) if (b.edit[k] !== undefined) u[k] = b.edit[k];
    }
    if (b.fail) state.fail = { status: Number(b.fail.status) || 503, times: Number(b.fail.times) || 1 };
    if (b.enroll) {
      // Signing up with an invitation: the account gets the email and the groups it carries.
      const i = state.invitations.find((x) => x.pk === b.enroll.invitation);
      if (!i) return send(res, 404, { detail: 'no such invitation' });
      const groups = String(i.fixed_data.cgw_group || '').split(',').map((s) => s.trim()).filter(Boolean);
      addUser({ username: b.enroll.username, email: i.fixed_data.email, name: i.fixed_data.name, groups });
      if (i.single_use) state.invitations = state.invitations.filter((x) => x !== i);
    }
  }
  return send(res, 200, {
    users: state.users.map((u) => ({ ...u, groupNames: u.groups.map((pk) => state.groups.find((g) => g.pk === pk)?.name) })),
    groups: Object.fromEntries(state.groups.map((g) => [g.name, state.users.filter((u) => u.groups.includes(g.pk)).map((u) => u.username)])),
    flows: state.flows,
    invitations: state.invitations,
    calls: state.calls,
  });
}

http.createServer(async (req, res) => {
  const url = new URL(req.url, `http://${req.headers.host || 'localhost'}`);
  try {
    if (url.pathname.startsWith('/api/v3/')) return await api(req, res, url.pathname.slice('/api/v3'.length), url.searchParams);
    if (url.pathname === '/control') return await control(req, res);
    if (url.pathname === '/health') return send(res, 200, { ok: true });
    return send(res, 404, { detail: 'Not found.' });
  } catch (e) {
    return send(res, 500, { detail: String(e && e.message) });
  }
}).listen(PORT, () => console.log(`fake authentik on :${PORT}`));
