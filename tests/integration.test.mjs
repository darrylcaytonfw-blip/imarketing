import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, mkdirSync, readFileSync, readdirSync } from 'node:fs';
import { resolve, sep } from 'node:path';
import { randomBytes } from 'node:crypto';
import { createServer } from 'node:net';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../', import.meta.url));
const tempRoot = resolve(root, '.test-data');
mkdirSync(tempRoot, { recursive: true });
const temp = mkdtempSync(resolve(tempRoot, 'run-'));
const database = resolve(temp, 'test.sqlite');
const username = 'integration_admin';
const password = randomBytes(20).toString('base64url');
const newPassword = randomBytes(20).toString('base64url');
let child, origin, cookie = '', csrf = '', data, second, brand;
const env = { ...process.env, DATABASE_PATH: database, ADMIN_USERNAME: username, ADMIN_INITIAL_PASSWORD: password, APP_BASE_PATH: '', APP_ENV: 'development' };
function cli(file, extra = {}) { const r = spawnSync('php', [file], { cwd: root, env: { ...env, ...extra }, encoding: 'utf8' }); assert.equal(r.status, 0, r.stderr || r.stdout); return r.stdout; }
async function freePort() { const server = createServer(); await new Promise(r => server.listen(0, '127.0.0.1', r)); const port = server.address().port; await new Promise(r => server.close(r)); return port; }
async function start(production = false) {
  const port = await freePort(); origin = `http://127.0.0.1:${port}`;
  let logs = '';
  child = spawn('php', ['-S', `127.0.0.1:${port}`, 'router.php'], { cwd: root, env: { ...env, APP_ORIGIN: production ? 'https://example.invalid' : origin, APP_ENV: production ? 'production' : 'development' }, stdio: ['ignore', 'pipe', 'pipe'] });
  child.stderr.on('data', x => { logs = (logs + x).slice(-12000); });
  for (let i = 0; i < 100; i++) { try { const r = await fetch(origin + '/api/public/brand'); if (r.status === 200) return; } catch {} await new Promise(r => setTimeout(r, 30)); }
  throw new Error('PHP server did not start: ' + logs);
}
async function stop() { if (!child || child.exitCode !== null) return; const current = child; await new Promise(resolve => { current.once('exit', resolve); current.kill(); }); child = null; }
async function request(path, { method = 'GET', body, auth = true, headers = {}, expected = 200, requestOrigin = origin } = {}) {
  const response = await fetch(origin + path, { method, redirect: 'manual', headers: { 'Content-Type': 'application/json', Origin: requestOrigin, ...(auth && cookie ? { Cookie: cookie } : {}), ...(csrf ? { 'X-CSRF-Token': csrf } : {}), ...headers }, body: body === undefined ? undefined : JSON.stringify(body) });
  const type = response.headers.get('content-type') || '';
  const result = type.includes('application/json') ? await response.json() : await response.text();
  assert.equal(response.status, expected, `${method} ${path}: ${JSON.stringify(result).slice(0, 500)}`);
  return { response, result };
}
async function login(pass = password, options = {}) { const r = await request('/api/login', { method: 'POST', body: { username, password: pass }, auth: false, ...options }); if (r.response.status === 200) { cookie = r.response.headers.get('set-cookie').split(';')[0]; csrf = r.result.csrf; } return r; }
const plan = { month: 1, year: 2027, title: 'A thoughtful January', theme: 'Connection and growth', objective: 'Build a stronger community.', currency: 'PHP', total_budget_cents: 100000 };
const fixtures = {
  goals: { metric_name: 'Qualified leads', baseline: 10, target: 30, actual: 20, measurement_source: 'CRM' },
  audiences: { segment: 'Founders', needs: 'Clarity', value_proposition: 'Useful plans', offer: 'A guide', key_message: 'Grow thoughtfully' },
  campaigns: { name: 'The community edit', objective: 'Build trust', audience: 'Founders', channels: 'Email, Social', deliverables: '3 stories', owner: 'Ivan', start_date: '2027-01-03', end_date: '2027-01-24', status: 'active', budget_cents: 60000, success_metrics: '30 qualified leads' },
  activities: { title: 'A useful newsletter', date: '2027-01-10', campaign_id: null, channel: 'Email', owner: 'Ivan', description: 'A story worth sharing.', status: 'planned' },
  budget_items: { campaign_id: null, channel: 'Email', category: 'Email production', planned_cents: 60001, actual_cents: 25001 },
  reviews: { review_date: '2027-01-28', dependencies: 'Analytics', risks: 'Timing', decisions: 'Focus on email', lessons: 'Clarity works', action_items: 'Review our next step' },
};
async function save(table, input, id) { const r = await request(`/api/admin/${table}${id ? '/' + id : ''}`, { method: id ? 'PUT' : 'POST', body: { ...input, plan_id: data.plan.id, expected_revision: data.plan.revision }, expected: id ? 200 : 201 }); data = r.result; return data[table]?.at(-1); }
async function previewPublish() { const preview = await request(`/api/admin/plans/${data.plan.id}/preview`, { method: 'POST', body: { expected_revision: data.plan.revision } }); data = (await request(`/api/admin/plans/${data.plan.id}/publish`, { method: 'POST', body: { expected_revision: data.plan.revision, preview_token: preview.result.preview_token } })).result; }

test('complete admin and public integration', async t => {
  try {
    await t.test('migrations, environment-only setup and password hashing', async () => {
      cli('scripts/migrate.php'); cli('scripts/setup.php');
      const duplicate = spawnSync('php', ['scripts/setup.php'], { cwd: root, env, encoding: 'utf8' }); assert.equal(duplicate.status, 1);
      const check = spawnSync('php', ['-r', "require 'server/core.php'; $u=one('SELECT * FROM users LIMIT 1'); echo json_encode(['hash'=>str_starts_with($u['password_hash'],'$2y$12$'),'matches'=>password_verify(getenv('ADMIN_INITIAL_PASSWORD'),$u['password_hash'])]);"], { cwd: root, env, encoding: 'utf8' });
      assert.deepEqual(JSON.parse(check.stdout), { hash: true, matches: true });
      await start();
    });
    await t.test('public rendering, route protection and private-file access', async () => {
      assert.match((await request('/', { auth: false })).result, /data-view="public"/);
      assert.match((await request('/admin/login', { auth: false })).result, /data-view="login"/);
      const redir = await request('/admin', { auth: false, expected: 302 }); assert.equal(redir.response.headers.get('location'), '/admin/login');
      for (const path of ['/api/admin/session', '/api/admin/plans', '/api/admin/schema', '/api/admin/brand', '/api/admin/campaigns', '/api/admin/anything']) await request(path, { auth: false, expected: 401 });
      for (const path of ['/api/admin/plans', '/api/admin/brand', '/api/admin/password', '/api/admin/logout']) await request(path, { auth: false, method: 'POST', body: {}, expected: 401 });
      for (const path of ['/.env', '/var/imarketing.sqlite', '/server/core.php', '/scripts/setup.php', '/migrations/001_initial.sql', '/tests/integration.test.mjs', '/package.json']) await request(path, { auth: false, expected: 404 });
      const pub = await request('/api/public/plans'); assert.deepEqual(pub.result, []);
    });
    await t.test('login, cookie attributes, origin validation and CSRF', async () => {
      await request('/api/login', { method: 'POST', auth: false, requestOrigin: 'https://other.invalid', body: { username, password }, expected: 403 });
      await login('incorrect password', { expected: 401 });
      const r = await login(); const setCookie = r.response.headers.get('set-cookie');
      assert.match(setCookie, /HttpOnly/i); assert.match(setCookie, /SameSite=Strict/i); assert.match(setCookie, /Max-Age=28800/i); assert.equal(r.result.username, username);
      await request('/admin/login', { expected: 302 });
      await request('/api/admin/plans', { method: 'POST', body: plan, headers: { 'X-CSRF-Token': '' }, expected: 403 });
      await request('/api/admin/plans', { method: 'POST', body: plan, requestOrigin: 'http://evil.invalid', expected: 403 });
      await request('/api/admin/plans', { method: 'POST', body: plan, headers: { 'Content-Type': 'text/plain' }, expected: 415 });
    });
    await t.test('monthly plan create, read, edit and validation', async () => {
      await request('/api/admin/plans', { method: 'POST', body: { ...plan, title: '' }, expected: 422 });
      await request('/api/admin/plans', { method: 'POST', body: { ...plan, month: 13 }, expected: 422 });
      await request('/api/admin/plans', { method: 'POST', body: { ...plan, currency: 'BAD' }, expected: 422 });
      data = (await request('/api/admin/plans', { method: 'POST', body: { ...plan, status: 'published' }, expected: 201 })).result;
      assert.equal(data.plan.status, 'draft'); assert.equal(data.plan.total_budget_cents, 100000);
      assert.equal((await request('/api/admin/plans')).result.length, 1);
      assert.equal((await request(`/api/admin/plans/${data.plan.id}`)).result.plan.title, plan.title);
      await request('/api/admin/plans', { method: 'POST', body: plan, expected: 422 });
      second = (await request('/api/admin/plans', { method: 'POST', body: { ...plan, month: 2 }, expected: 201 })).result;
      const r = await request(`/api/admin/plans/${data.plan.id}`, { method: 'PUT', body: { ...plan, title: 'A clearer January', expected_revision: data.plan.revision } }); data = r.result;
      assert.equal(data.plan.title, 'A clearer January');
    });
    await t.test('create, view, edit and list all six related content types', async () => {
      for (const table of ['goals', 'audiences', 'campaigns', 'activities', 'budget_items', 'reviews']) {
        if (['activities', 'budget_items'].includes(table)) fixtures[table].campaign_id = data.campaigns[0].id;
        const r = await save(table, fixtures[table]); assert.ok(r.id);
        assert.equal((await request(`/api/admin/${table}/${r.id}`)).result.id, r.id);
        assert.equal((await request(`/api/admin/${table}?plan_id=${data.plan.id}`)).result.length, 1);
        await save(table, fixtures[table], r.id); assert.equal(data[table].length, 1);
      }
    });
    await t.test('date, required-field, number, relation and concurrency validation', async () => {
      const post = (table, body) => request('/api/admin/' + table, { method: 'POST', expected: 422, body: { ...fixtures[table], ...body, plan_id: data.plan.id, expected_revision: data.plan.revision } });
      await post('activities', { date: '2027-01-32' }); await post('activities', { date: '2027-02-10' });
      await post('campaigns', { end_date: '2027-01-01' }); await post('goals', { metric_name: '' });
      await post('budget_items', { actual_cents: -1 }); await post('budget_items', { planned_cents: 2.5 }); await post('budget_items', { campaign_id: null, channel: '' });
      await post('activities', { campaign_id: 999999 });
      const otherCampaign = await request('/api/admin/campaigns', { method: 'POST', expected: 201, body: { ...fixtures.campaigns, start_date: '2027-02-01', end_date: '2027-02-25', plan_id: second.plan.id, expected_revision: second.plan.revision } }); second = otherCampaign.result;
      await post('activities', { campaign_id: second.campaigns[0].id });
      await request(`/api/admin/plans/${data.plan.id}`, { method: 'PUT', body: { ...plan, month: 3, expected_revision: data.plan.revision }, expected: 422 });
      await request(`/api/admin/goals/${data.goals[0].id}`, { method: 'PUT', body: { ...fixtures.goals, expected_revision: 1 }, expected: 409 });
    });
    await t.test('exact integer-cent budgets without double-counting campaign allocations', async () => {
      assert.deepEqual(data.budget, { total_cents: 100000, planned_cents: 60001, actual_cents: 25001, remaining_cents: 74999, unallocated_cents: 39999, campaign_cents: 60000, categories: [{ category: 'Email production', planned_cents: 60001, actual_cents: 25001 }] });
      await save('budget_items', { ...fixtures.budget_items, category: 'Overage', planned_cents: 50000, actual_cents: 100000 });
      assert.equal(data.budget.actual_cents, 125001); assert.equal(data.budget.remaining_cents, -25001); assert.equal(data.budget.unallocated_cents, -10001);
    });
    await t.test('draft privacy, mandatory preview, atomic publication and private pending edits', async () => {
      await request(`/api/public/plans/${data.plan.id}`, { auth: false, expected: 404 });
      await request(`/api/admin/plans/${data.plan.id}/publish`, { method: 'POST', body: { expected_revision: data.plan.revision }, expected: 409 });
      const oldPreview = (await request(`/api/admin/plans/${data.plan.id}/preview`, { method: 'POST', body: { expected_revision: data.plan.revision } })).result;
      await save('goals', { ...fixtures.goals, actual: 25 }, data.goals[0].id);
      await request(`/api/admin/plans/${data.plan.id}/publish`, { method: 'POST', body: { expected_revision: data.plan.revision, preview_token: oldPreview.preview_token }, expected: 409 });
      await previewPublish();
      let publicData = (await request(`/api/public/plans/${data.plan.id}`, { auth: false })).result;
      assert.equal(publicData.plan.status, 'published'); assert.equal(publicData.goals[0].actual, 25); assert.equal(publicData.activities.length, 1); assert.equal(publicData.budget.actual_cents, 125001);
      assert.equal((await request('/api/public/plans', { auth: false })).result.length, 1);
      await save('goals', { ...fixtures.goals, actual: 30 }, data.goals[0].id);
      assert.equal((await request(`/api/public/plans/${data.plan.id}`, { auth: false })).result.goals[0].actual, 25);
      await previewPublish(); assert.equal((await request(`/api/public/plans/${data.plan.id}`, { auth: false })).result.goals[0].actual, 30);
    });
    await t.test('GitHub Pages export contains published records and excludes drafts and private data', async () => {
      const output = resolve(temp, 'pages');
      cli('scripts/export-pages.php', { PAGES_OUTPUT_DIR: output });
      const snapshot = JSON.parse(readFileSync(resolve(output, 'data.json'), 'utf8'));
      assert.equal(snapshot.plans.length, 1);
      assert.equal(snapshot.bundles[data.plan.id].goals[0].actual, 30);
      assert.equal(snapshot.bundles[second.plan.id], undefined);
      assert.match(readFileSync(resolve(output, 'index.html'), 'utf8'), /data-view="snapshot"/);
      const json = JSON.stringify(snapshot);
      for (const secret of [password, newPassword, username, 'password_hash', 'token_hash', 'csrf']) assert.ok(!json.includes(secret));
      assert.deepEqual(readdirSync(output).sort(), ['.nojekyll','data.json','index.html','public']);
    });
    await t.test('brand edits, server validation and public updates', async () => {
      brand = (await request('/api/admin/brand')).result;
      await request('/api/admin/brand', { method: 'PUT', body: { ...brand, primary_color: 'red;anything', expected_revision: brand.revision }, expected: 422 });
      await request('/api/admin/brand', { method: 'PUT', body: { ...brand, logo: 'data:image/svg+xml;base64,PHN2Zz4=', expected_revision: brand.revision }, expected: 422 });
      brand = (await request('/api/admin/brand', { method: 'PUT', body: { ...brand, name: 'Test brand', primary_color: '#334455', expected_revision: brand.revision } })).result;
      assert.equal((await request('/api/public/brand', { auth: false })).result.name, 'Test brand');
      await request('/api/admin/brand', { method: 'PUT', body: { ...brand, expected_revision: brand.revision - 1 }, expected: 409 });
    });
    await t.test('content and authenticated sessions survive a PHP server restart', async () => {
      const id = data.plan.id; await stop(); await start();
      assert.equal((await request('/api/admin/session')).result.username, username);
      data = (await request(`/api/admin/plans/${id}`)).result; assert.equal(data.goals[0].actual, 30);
      assert.equal((await request(`/api/public/plans/${id}`, { auth: false })).result.goals[0].actual, 30);
    });
    await t.test('unpublish removes public access while preserving all draft content', async () => {
      data = (await request(`/api/admin/plans/${data.plan.id}/unpublish`, { method: 'POST', body: { expected_revision: data.plan.revision } })).result;
      assert.equal(data.plan.status, 'draft'); assert.equal(data.campaigns.length, 1);
      await request(`/api/public/plans/${data.plan.id}`, { auth: false, expected: 404 }); assert.equal((await request('/api/public/plans')).result.length, 0);
    });
    await t.test('deletion of all content types and campaign link cleanup', async () => {
      data = (await request(`/api/admin/campaigns/${data.campaigns[0].id}`, { method: 'DELETE', body: { expected_revision: data.plan.revision } })).result;
      assert.equal(data.activities[0].campaign_id, null); assert.equal(data.budget_items[0].campaign_id, null);
      for (const table of ['goals', 'audiences', 'activities', 'budget_items', 'reviews']) {
        for (const r of [...data[table]]) data = (await request(`/api/admin/${table}/${r.id}`, { method: 'DELETE', body: { expected_revision: data.plan.revision } })).result;
        assert.equal(data[table].length, 0);
      }
      await request(`/api/admin/plans/${second.plan.id}`, { method: 'DELETE', body: { expected_revision: second.plan.revision } });
      await request(`/api/admin/campaigns/${second.campaigns[0].id}`, { expected: 404 });
      await request(`/api/admin/plans/${data.plan.id}`, { method: 'DELETE', body: { expected_revision: data.plan.revision } });
      assert.equal((await request('/api/admin/plans')).result.length, 0);
    });
    await t.test('password change validation and session revocation, logout and old-password rejection', async () => {
      const oldCookie = cookie;
      await request('/api/admin/password', { method: 'POST', body: { current_password: password, new_password: 'short', confirm_password: 'short' }, expected: 422 });
      await request('/api/admin/password', { method: 'POST', body: { current_password: password, new_password: newPassword, confirm_password: newPassword } });
      await request('/api/admin/session', { headers: { Cookie: oldCookie }, expected: 401 });
      await login(password, { expected: 401 });
      await login(newPassword);
      const logout = await request('/api/admin/logout', { method: 'POST', body: {} }); assert.match(logout.response.headers.get('set-cookie'), /Max-Age=0/);
      await request('/api/admin/session', { expected: 401 });
    });
    await t.test('production issues Secure HttpOnly cookies', async () => {
      await stop(); await start(true);
      const result = await login(newPassword, { requestOrigin: 'https://example.invalid' });
      assert.match(result.response.headers.get('set-cookie'), /secure/i); assert.match(result.response.headers.get('strict-transport-security'), /max-age=31536000/);
    });
    await t.test('persistent login rate limiting', async () => {
      await stop(); await start();
      let limited = false;
      for (let i = 0; i < 11; i++) {
        const response = await fetch(origin + '/api/login', { method: 'POST', headers: { 'Content-Type': 'application/json', Origin: origin }, body: JSON.stringify({ username, password: 'wrong password' }) });
        if (response.status === 429) { limited = true; assert.equal(response.headers.get('retry-after'), '900'); break; }
        assert.equal(response.status, 401);
      }
      assert.ok(limited); await stop(); await start(); await login(newPassword, { expected: 429 });
    });
  } finally {
    await stop();
    const target = resolve(temp);
    if (!target.startsWith(tempRoot + sep)) throw new Error('Unsafe test cleanup target');
    rmSync(target, { recursive: true, force: true });
  }
});
