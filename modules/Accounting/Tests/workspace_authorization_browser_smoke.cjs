// Device state is mutated only for the new fictitious browser in the private clone.
const { chromium, expect: baseExpect } = require(process.env.ACCOUNTING_PLAYWRIGHT_MODULE || '@playwright/test');
const expect = baseExpect.configure({ timeout: 22000 });
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const root = path.resolve('.accounting-isolated');
if (process.env.ACCOUNTING_FIXTURE_LOCKED !== '1') {
  const locked = spawnSync('flock', [root + '/fixture.lock', process.execPath, __filename], {
    env: { ...process.env, ACCOUNTING_FIXTURE_LOCKED: '1' }, stdio: 'inherit',
  });
  process.exit(locked.status ?? 1);
}
const authFile = root + '/clone-access.json';
const actors = JSON.parse(fs.readFileSync(authFile)), actor = actors.revisor;
assert(actor.email.endsWith('.invalid'));
const origin = 'http://contabilidad.localhost:9080';
const api = '/api/accounting/v1';
const fixture = JSON.parse(fs.readFileSync(root + '/sources-ui-fixture.json'));
assert(fixture.company_name.startsWith('Origen ficticio UI '));
const book = api + '/companies/' + fixture.company_id;
const phrase = 'Equipo ficticio para probar revocación local';
const lastEdit = 'Última captura ficticia ' + Date.now();
const checks = [], pageErrors = [];
let browser, page;
const report = message => { checks.push(message); console.log(message); };

async function readCapture(tab, workspaceId, passphrase, expectedConcept) {
  return tab.evaluate(async ({ workspaceId, passphrase, expectedConcept }) => {
    const database = await new Promise((resolve, reject) => {
      const opening = indexedDB.open('benahia-accounting-local-v1');
      opening.onsuccess = () => resolve(opening.result);
      opening.onerror = () => reject(opening.error);
    });
    try {
      const read = (store, id) => new Promise((resolve, reject) => {
        const table = database.transaction(store).objectStore(store);
        const request = id === undefined ? table.getAll() : table.get(id);
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
      });
      const [copy, records, marks] = await Promise.all([
        read('workspaces', workspaceId), read('recoveries'), read('workspaceDeviceDenials'),
      ]);
      const enc = new TextEncoder();
      const derivation = await crypto.subtle.importKey('raw', enc.encode(passphrase), 'PBKDF2', false, ['deriveKey']);
      const key = await crypto.subtle.deriveKey({ name: 'PBKDF2', salt: copy.salt, iterations: 600000, hash: 'SHA-256' }, derivation, { name: 'AES-GCM', length: 256 }, false, ['decrypt']);
      for (const record of records.filter(row => row.workspaceId === workspaceId)) {
        const aad = enc.encode(workspaceId + ':recovery:' + record.id);
        const payload = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: record.cipher.iv, additionalData: aad }, key, record.cipher.data);
        const original = JSON.parse(new TextDecoder().decode(payload));
        if (JSON.stringify(original.form).includes(expectedConcept)) {
          return { encryptedCapture: record.cipher.data.byteLength > 16, permanentDenial: marks.some(row => row.code === 'DEVICE_REVOKED') };
        }
      }
      return { encryptedCapture: false, permanentDenial: marks.some(row => row.code === 'DEVICE_REVOKED') };
    } finally { database.close(); }
  }, { workspaceId, passphrase, expectedConcept });
}

(async () => {
  browser = await chromium.launch({ executablePath: '/opt/google/chrome/chrome', headless: true, args: ['--no-sandbox', '--host-resolver-rules=MAP contabilidad.localhost 127.0.0.1'] });
  const context = await browser.newContext({ viewport: { width: 1500, height: 1050 } });
  const headers = { Host: 'contabilidad.localhost:9080', Accept: 'application/json' };
  const server = 'http://127.0.0.1:9080';
  const health = await context.request.get(server + api + '/health', { headers });
  assert.equal(health.headers()['x-accounting-isolated-test'], '1');
  page = await context.newPage();
  page.on('pageerror', error => pageErrors.push(error.message));
  const operationWrites = [];
  page.on('request', req => {
    const url = new URL(req.url());
    if (url.pathname.startsWith(book) && !url.pathname.endsWith('/offline/prepare') && req.method() !== 'GET') operationWrites.push(req.method());
  });
  await page.goto(origin + '/contabilidad/');
  await page.getByLabel('Correo electrónico de SAB', { exact: true }).fill(actor.email);
  await page.getByLabel('Contraseña', { exact: true }).fill(actor.password);
  const logged = page.waitForResponse(r => r.url().endsWith('/api/login') && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Entrar', exact: true }).click();
  const login = await logged;
  assert.equal(login.status(), 200);
  const check = page.getByLabel('Código de verificación', { exact: true });
  await check.waitFor();
  const code = actor.recovery_codes.shift();
  assert(code, 'El actor ficticio necesita un código MFA vigente.');
  fs.writeFileSync(authFile, JSON.stringify(actors, null, 2), { mode: 0o600 });
  await check.fill(code);
  const mfa = page.waitForResponse(r => r.url().endsWith('/auth/mfa/verify') && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Verificar y continuar', exact: true }).click();
  const verification = await mfa;
  assert.equal(verification.status(), 200);
  actor.token = (await login.json()).token;
  actor.verification = (await verification.json()).verification_token;
  fs.writeFileSync(authFile, JSON.stringify(actors, null, 2), { mode: 0o600 });
  headers.Authorization = 'Bearer ' + actor.token;
  headers['X-Accounting-Verification'] = actor.verification;
  await page.getByLabel('Empresa activa', { exact: true }).selectOption(fixture.company_id);
  await page.getByRole('link', { name: 'Preparar trabajo local', exact: true }).click();
  await page.getByLabel('Frase local de cifrado', { exact: true }).fill(phrase);
  await page.getByLabel('Repetir frase local', { exact: true }).fill(phrase);
  const prepared = page.waitForResponse(r => new URL(r.url()).pathname === book + '/offline/prepare' && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Preparar copia cifrada', exact: true }).click();
  const packageResponse = await prepared;
  assert.equal(packageResponse.status(), 200);
  const pkg = (await packageResponse.json()).data;
  await expect(page.getByRole('heading', { name: 'Copia desbloqueada', exact: true })).toBeVisible();
  await page.waitForFunction(() => !!navigator.serviceWorker.controller);

  const statusPath = book + '/offline/authorization/' + pkg.device_id;
  const listed = await context.request.get(server + book + '/offline/devices', { headers });
  assert.equal(listed.status(), 200);
  const device = (await listed.json()).data.find(row => row.device_id === pkg.device_id);
  assert(device && !device.revoked_at);
  const granted = await context.request.get(server + statusPath, { headers });
  assert.equal(granted.status(), 200);
  assert.match(granted.headers()['cache-control'], /\bno-store\b/);
  const scope = (await granted.json()).data;
  assert.equal(scope.device_id, pkg.device_id);
  assert.equal(Date.parse(scope.expires_at), Date.parse(pkg.expires_at));
  assert(Date.parse(scope.server_time) < Date.parse(scope.expires_at));
  const unchanged = await context.request.get(server + book + '/offline/devices', { headers });
  assert.equal(unchanged.status(), 200);
  const persistedDevice = (await unchanged.json()).data.find(row => row.device_id === pkg.device_id);
  assert.equal(persistedDevice.last_seen_at, device.last_seen_at);
  assert.equal(persistedDevice.authorized_until, device.authorized_until);
  report('La consulta de autorización responde para el dispositivo propio sin renovar su vigencia.');

  await page.getByRole('button', { name: 'Bloquear sesión', exact: true }).click();
  const lockHeading = page.getByRole('heading', { name: 'Sesión bloqueada', exact: true });
  await expect(lockHeading).toBeVisible();
  await page.getByLabel('Frase local de desbloqueo', { exact: true }).fill(phrase);
  const recheck = page.waitForResponse(r => new URL(r.url()).pathname === statusPath && r.status() === 200);
  await page.getByRole('button', { name: 'Desbloquear copia', exact: true }).click();
  const checked = await recheck;
  assert.equal(checked.request().method(), 'GET');
  await expect(lockHeading).toHaveCount(0);
  report('La frase abre una copia vigente en línea después de consultar el mismo dispositivo.');


  await page.getByRole('link', { name: 'Comprobantes', exact: true }).click();
  await page.getByRole('link', { name: 'Nuevo comprobante', exact: true }).click();
  const concept = page.getByLabel('Concepto *', { exact: true });
  await concept.fill('Captura ficticia anterior');
  await expect(page.getByText(/Captura cifrada conservada en este equipo/)).toBeVisible();

  await context.setOffline(true);
  const revoked = await context.request.post(server + book + '/offline/devices/' + device.id + '/revoke', { headers });
  assert.equal(revoked.status(), 200);
  assert.equal(revoked.headers()['x-accounting-isolated-test'], '1');
  await page.evaluate(() => {
    // Delay the editor's normal debounce. The existing lock's flush must save the latest edit.
    const normalTimeout = window.setTimeout;
    window.setTimeout = (work, delay, ...args) => normalTimeout(work, delay === 200 ? 60000 : delay, ...args);
  });
  await concept.fill(lastEdit);
  const result = page.waitForResponse(r => new URL(r.url()).pathname === statusPath && r.status() === 403);
  await context.setOffline(false);
  const denial = await result;
  assert.equal((await denial.json()).code, 'DEVICE_REVOKED');
  await expect(page.getByRole('heading', { name: 'Sesión bloqueada', exact: true })).toBeVisible();
  await expect(page.getByText(/SAB ya no autoriza esta copia local/)).toBeVisible();
  await expect.poll(() => readCapture(page, pkg.user.id + ':' + pkg.company.id, phrase, lastEdit)).toEqual({ encryptedCapture: true, permanentDenial: true });
  assert.deepEqual(operationWrites, []);
  report('Al reconectar, la revocación bloquea el editor y conserva su última captura cifrada sin enviar el comprobante.');

  await context.setOffline(true);
  await page.getByRole('button', { name: 'Usar mi frase local', exact: true }).click();
  await page.getByLabel('Frase local de desbloqueo', { exact: true }).fill(phrase);
  await page.getByRole('button', { name: 'Desbloquear copia', exact: true }).click();
  await expect(page.getByRole('alert').filter({ hasText: /revocó este equipo/ })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Sesión bloqueada', exact: true })).toBeVisible();
  report('La misma frase ya no abre la copia al desconectar otra vez.');

  await page.reload();
  await page.getByRole('link', { name: 'Abrir copia local', exact: true }).click();
  await page.getByLabel('Frase local', { exact: true }).fill(phrase);
  await page.getByRole('button', { name: 'Desbloquear copia', exact: true }).click();
  await expect(page.getByRole('alert').filter({ hasText: /revocó este equipo/ })).toBeVisible();
  assert.deepEqual(await readCapture(page, pkg.user.id + ':' + pkg.company.id, phrase, lastEdit), { encryptedCapture: true, permanentDenial: true });
  assert.deepEqual(pageErrors, []);
  report('La recarga sin conexión conserva la denegación y deja intacta la captura cifrada.');
  fs.writeFileSync(root + '/workspace-authorization-browser-tests.json', JSON.stringify({ checks, businessPosts: operationWrites.length, pageErrors, privateClone: true, checkedAt: new Date().toISOString() }, null, 2));
})().catch(async error => {
  if (page && !page.isClosed()) {
    await page.screenshot({ path: root + '/workspace-authorization-failure.png', fullPage: true });
    console.error(JSON.stringify({ route: new URL(page.url()).pathname, alerts: await page.getByRole('alert').allTextContents() }));
  }
  console.error(error.stack);
  process.exitCode = 1;
}).finally(async () => { await browser?.close(); });
