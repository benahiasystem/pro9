// Run only against the isolated SAB clone with the AWS PWA build installed.
const { chromium, expect: baseExpect } = require(process.env.ACCOUNTING_PLAYWRIGHT_MODULE || '@playwright/test');
const expect = baseExpect.configure({ timeout: 25000 });
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { randomUUID } = require('node:crypto');
const assert = require('node:assert/strict');
const root = path.resolve('.accounting-isolated');
if (process.env.ACCOUNTING_FIXTURE_LOCKED !== '1') {
  const locked = spawnSync('flock', [root + '/fixture.lock', process.execPath, __filename], {
    env: { ...process.env, ACCOUNTING_FIXTURE_LOCKED: '1' }, stdio: 'inherit',
  });
  process.exit(locked.status ?? 1);
}
const auth = root + '/clone-access.json';
const actors = JSON.parse(fs.readFileSync(auth));
const actor = actors.revisor;
const fixture = JSON.parse(fs.readFileSync(root + '/sources-ui-fixture.json'));
assert(actor.email.endsWith('.invalid'));
assert(fixture.company_name.startsWith('Origen ficticio UI '));
const origin = 'http://contabilidad.localhost:9080';
const apiBase = '/api/accounting/v1';
const cutPath = apiBase + '/companies/' + fixture.company_id + '/sab/reconciliations';
const phrase = 'Prueba ficticia para respaldar operaciones cifradas';
const checks = [], pageErrors = [];
const report = message => { checks.push(message); console.log(message); };
const localDb = 'benahia-accounting-local-v1';
const definitions = [
  ['benahia-accounting-origin-journal-v1', 'identities', ['company', 'user', 'incident']],
  ['benahia-accounting-reconciliation-intents-v1', 'captures', ['company', 'user']],
  ['benahia-accounting-reconciliation-task-journal-v1', 'attempts', ['company', 'user', 'task']],
  ['benahia-accounting-payment-match-journal-v1', 'attempts', ['company', 'user', 'source', 'purpose']],
  ['benahia-accounting-reconciliation-schedule-journal-v1', 'attempts', ['company', 'user']],
];
let browser, page, posts = 0, captureReceipt, captureKey;
const wait = (page, url, method) => page.waitForResponse(r => r.url().includes(url) && r.request().method() === method);
async function travel(page, segment) {
  await page.evaluate(segment => {
    history.pushState({}, '', '/contabilidad/' + segment);
    window.dispatchEvent(new PopStateEvent('popstate'));
  }, segment);
}
async function login(dropCapture = false) {
  const context = await browser.newContext({ viewport: { width: 1500, height: 1050 }, serviceWorkers: 'block' });
  const health = await context.request.get('http://127.0.0.1:9080' + apiBase + '/health', { headers: { Host: 'contabilidad.localhost:9080' } });
  assert.equal(health.headers()['x-accounting-isolated-test'], '1');
  const tab = await context.newPage();
  tab.on('pageerror', error => pageErrors.push(error.message));
  let next = 0;
  await tab.route('**/*', async route => {
    const request = route.request(), url = new URL(request.url());
    if (url.origin !== origin) return route.abort('blockedbyclient');
    if (url.pathname.startsWith('/api/')) {
      const now = Date.now(), start = Math.max(next, now);
      next = start + 1100;
      if (start > now) await new Promise(resolve => setTimeout(resolve, start - now));
    }
    if (url.pathname === cutPath && request.method() === 'POST') {
      posts++;
      if (!dropCapture || posts !== 1) return route.abort('blockedbyclient');
      captureKey = request.headers()['idempotency-key'];
      const sent = await route.fetch({ maxRetries: 0, maxRedirects: 0 });
      const body = await sent.json();
      captureReceipt = { status: sent.status(), isolated: sent.headers()['x-accounting-isolated-test'], data: body.data, code: body.code };
      return route.abort('failed');
    }
    return route.continue();
  });
  await tab.goto(origin + '/contabilidad/');
  await tab.getByLabel('Correo electrónico de SAB', { exact: true }).fill(actor.email);
  await tab.getByLabel('Contraseña', { exact: true }).fill(actor.password);
  const initial = wait(tab, '/api/login', 'POST');
  await tab.getByRole('button', { name: 'Entrar', exact: true }).click();
  const loginResponse = await initial;
  assert.equal(loginResponse.status(), 200);
  const challenge = tab.getByLabel('Código de verificación', { exact: true });
  await challenge.waitFor();
  const recovery = actor.recovery_codes.shift();
  assert(recovery, 'El actor de prueba necesita un código MFA ficticio.');
  fs.writeFileSync(auth, JSON.stringify(actors, null, 2), { mode: 0o600 });
  await challenge.fill(recovery);
  const verified = wait(tab, '/auth/mfa/verify', 'POST');
  await tab.getByRole('button', { name: 'Verificar y continuar', exact: true }).click();
  const verification = await verified;
  assert.equal(verification.status(), 200);
  const identity = await verification.json();
  assert.match(identity.backup_tenant, /^[a-f0-9]{64}$/);
  actor.token = (await loginResponse.json()).token;
  actor.verification = identity.verification_token;
  fs.writeFileSync(auth, JSON.stringify(actors, null, 2), { mode: 0o600 });
  await tab.getByLabel('Empresa activa', { exact: true }).selectOption(fixture.company_id);
  await tab.getByRole('heading', { name: 'Tu contabilidad, en orden' }).waitFor();
  return { tab, context, identity };
}
async function records(tab, [name, store, primary], action = 'getAll', value) {
  return tab.evaluate(async ({ name, store, primary, action, value }) => {
    const reading = action === 'getAll' || action === 'cipherSummary';
    function open(version) {
      return new Promise((resolve, reject) => {
        const request = version === undefined ? indexedDB.open(name) : indexedDB.open(name, version);
        request.onupgradeneeded = () => {
          if (version === undefined) return request.transaction.abort();
          const table = request.result.createObjectStore(store, { keyPath: primary });
          if (primary.length > 2) table.createIndex('[company+user]', ['company', 'user']);
        };
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => {
          if (request.error.name === 'AbortError') resolve(null);
          else reject(request.error);
        };
      });
    }
    let database = await open();
    if (!database && reading) return [];
    database ||= await open(10);
    try {
      return await new Promise((resolve, reject) => {
        const tx = database.transaction(store, reading ? 'readonly' : 'readwrite');
        const table = tx.objectStore(store);
        const request = reading ? table.getAll() : table[action](value);
        tx.oncomplete = () => resolve(action === 'cipherSummary' ? request.result.map(row => ({
          fields: Object.keys(row).sort(), encryptedBytes: row.cipher?.data.byteLength, ivBytes: row.cipher?.iv.byteLength,
        })) : request.result);
        tx.onerror = () => reject(tx.error);
      });
    } finally { database.close(); }
  }, { name, store, primary, action, value });
}
async function upload(tab, bytes) {
  const field = tab.getByLabel('Archivo de respaldo cifrado', { exact: true });
  await field.setInputFiles({ name: 'respaldo-ficticio.json', mimeType: 'application/json', buffer: Buffer.from(bytes) });
  await tab.getByLabel('Frase del respaldo', { exact: true }).fill(phrase);
  const sent = wait(tab, '/offline/prepare', 'POST');
  await tab.getByRole('button', { name: 'Recuperar y conservar borradores', exact: true }).click();
  assert.equal((await sent).status(), 200);
  await expect(field).toBeEnabled();
}
(async () => {
  browser = await chromium.launch({ executablePath: '/opt/google/chrome/chrome', headless: true, args: ['--no-sandbox', '--host-resolver-rules=MAP contabilidad.localhost 127.0.0.1'] });
  const source = await login(true);
  page = source.tab;
  await travel(page, 'trabajo-local');
  await page.getByLabel('Frase local de cifrado', { exact: true }).fill(phrase);
  await page.getByLabel('Repetir frase local', { exact: true }).fill(phrase);
  const prepared = wait(page, '/offline/prepare', 'POST');
  await page.getByRole('button', { name: 'Preparar copia cifrada', exact: true }).click();
  const packageResponse = await prepared;
  assert.equal(packageResponse.status(), 200);
  const pkg = (await packageResponse.json()).data;
  assert.equal(pkg.backup_tenant, source.identity.backup_tenant);
  assert.equal(pkg.company.id, fixture.company_id);
  assert.equal(pkg.user.id, source.identity.user.id);
  await expect(page.getByRole('heading', { name: 'Copia desbloqueada', exact: true })).toBeVisible();
  await travel(page, 'conciliacion-sab');
  await page.getByLabel('Desde', { exact: true }).fill(fixture.date);
  await page.getByLabel('Hasta', { exact: true }).fill(fixture.date);
  await page.getByRole('button', { name: 'Capturar conciliación', exact: true }).click();
  const pending = page.getByRole('region', { name: 'Captura pendiente de confirmar' });
  await expect(pending.getByRole('button', { name: 'Consultar resultado' })).toBeEnabled();
  assert.equal(captureReceipt?.status, 200, captureReceipt?.code);
  assert.equal(captureReceipt.isolated, '1');
  assert.equal(captureReceipt.data.company_id, fixture.company_id);
  assert.equal(posts, 1);
  const rows = [];
  const scope = { company: fixture.company_id, user: pkg.user.id, schema: 1 };
  const hash = 'a'.repeat(64);
  rows[0] = { ...scope, incident: randomUUID(), incidentVersion: 1, document: randomUUID(), documentVersion: 1, observedVersion: hash, revision: 1, key: randomUUID(), action: 'acknowledge_metadata' };
  rows[1] = { ...scope, key: captureKey, from: fixture.date, to: fixture.date, sourceCompany: String(fixture.source_company_id) };
  rows[2] = { ...scope, task: randomUUID(), taskVersion: 1, run: captureReceipt.data.run_id, manifestHash: hash, evidenceHash: hash, action: 'review', key: randomUUID(), confirmationRun: null, confirmationHash: null };
  rows[3] = { ...scope, source: 'document_payments:11', purpose: 'application', sourceVersion: 1, sourceHash: hash, ledger: 'allocation:' + randomUUID(), ledgerVersion: 1, ledgerHash: hash, link: null, action: 'link', key: randomUUID() };
  rows[4] = { ...scope, version: 1, action: 'configure', key: randomUUID(), requestHash: hash, bindingHash: hash, authorizationId: null, authorizationHash: null };
  await records(page, definitions[0], 'put', { ...rows[0], user: scope.user + 1, key: randomUUID() });
  await records(page, definitions[0], 'put', { ...rows[0], company: randomUUID(), key: randomUUID() });
  for (const index of [0, 2, 3, 4]) await records(page, definitions[index], 'put', rows[index]);
  assert.equal((await records(page, definitions[1]))[0].key, captureKey);
  await travel(page, 'trabajo-local');
  const download = page.waitForEvent('download');
  await page.getByRole('button', { name: /^Descargar copia .*Con identidades/ }).click();
  const file = root + '/operation-backup-v6-fictitious.json';
  await (await download).saveAs(file);
  fs.chmodSync(file, 0o600);
  const text = fs.readFileSync(file, 'utf8');
  const payload = JSON.parse(text);
  assert.equal(payload.version, 6);
  assert(!text.includes(phrase) && !text.includes(pkg.backup_tenant) && rows.every(row => !text.includes(row.key)));
  report('El navegador cifra las cinco identidades y SAB conserva una única captura aunque se pierda la respuesta.');
  await source.context.close();

  const fresh = await login();
  page = fresh.tab;
  await travel(page, 'trabajo-local');
  const stageStorage = [localDb, 'operationRestores', ['id']];
  const workspaceStorage = [localDb, 'workspaces', ['id']];
  await upload(page, JSON.stringify({ ...payload, version: 5 }));
  await expect(page.getByRole('alert').filter({ hasText: /integridad/ })).toBeVisible();
  assert.equal((await records(page, workspaceStorage)).length, 0);
  report('Cambiar la cabecera del archivo a v5 falla sin alterar el almacenamiento.');
  const collision = { ...rows[3], key: randomUUID() };
  await records(page, definitions[3], 'put', collision);
  await upload(page, text);
  await expect(page.getByRole('alert').filter({ hasText: /coincide con otro envío local/ })).toBeVisible();
  assert.equal((await records(page, workspaceStorage)).length, 0);
  assert.equal((await records(page, stageStorage)).length, 0);
  assert.deepEqual(await records(page, definitions[3]), [collision]);
  await records(page, definitions[3], 'delete', definitions[3][2].map(field => collision[field]));
  report('La prevalidación conserva el registro existente si hay una identidad en conflicto.');

  await page.evaluate(() => {
    const add = IDBObjectStore.prototype.add;
    window.restoreOriginalAdd = () => { IDBObjectStore.prototype.add = add; };
    IDBObjectStore.prototype.add = function (...args) {
      if (this.name === 'attempts' && this.transaction.db.name === 'benahia-accounting-reconciliation-task-journal-v1') {
        throw new DOMException('Capacidad simulada en la prueba aislada.', 'QuotaExceededError');
      }
      return add.apply(this, args);
    };
  });
  await upload(page, text);
  await expect(page.getByRole('heading', { name: 'Recuperación pendiente de operaciones', exact: true })).toBeVisible();
  const stage = await records(page, stageStorage, 'cipherSummary');
  assert.equal(stage.length, 1);
  assert.deepEqual(stage[0].fields, ['cipher', 'id']);
  assert(stage[0].encryptedBytes > 16);
  assert.equal(stage[0].ivBytes, 12);
  assert.deepEqual(await records(page, definitions[0]), [rows[0]]);
  assert.deepEqual(await records(page, definitions[1]), [rows[1]]);
  assert.equal((await records(page, definitions[2])).length, 0);
  await travel(page, 'conciliacion-sab');
  await expect(page.getByRole('alert').filter({ hasText: /recuperación de operaciones en curso/i })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Capturar conciliación', exact: true })).toBeDisabled();
  assert.equal(posts, 1);
  report('Un fallo de escritura deja avance cifrado y bloquea nuevos envíos de esa empresa.');
  await travel(page, 'trabajo-local');
  await page.getByRole('button', { name: 'Bloquear copia', exact: true }).click();
  await page.evaluate(() => window.restoreOriginalAdd());
  await page.getByLabel('Frase de la copia local', { exact: true }).fill(phrase);
  await page.getByRole('button', { name: 'Reanudar operaciones', exact: true }).click();
  await expect(page.getByText('Identidades recuperadas para consultar en SAB: 5.', { exact: true })).toBeVisible();
  for (const [index, definition] of definitions.entries()) assert.deepEqual(await records(page, definition), [rows[index]]);
  assert.equal((await records(page, stageStorage)).length, 0);
  report('La recuperación reanuda con la frase y conserva las cinco claves del propietario sin necesitar el archivo.');

  await travel(page, 'conciliacion-sab');
  const restored = page.getByRole('region', { name: 'Captura pendiente de confirmar' });
  await expect(restored.getByText(captureKey, { exact: true })).toBeVisible();
  const confirmed = wait(page, '/operations/source.reconcile/' + captureKey, 'GET');
  await restored.getByRole('button', { name: 'Consultar resultado' }).click();
  const confirmedResponse = await confirmed;
  assert.equal(confirmedResponse.status(), 200);
  assert.equal(confirmedResponse.headers()['x-accounting-isolated-test'], '1');
  const receipt = (await confirmedResponse.json()).data;
  assert.equal(receipt.status, 'confirmed');
  assert.equal(receipt.result.run_id, captureReceipt.data.run_id);
  assert.equal(receipt.result.manifest_hash, captureReceipt.data.manifest_hash);
  await expect(restored).toHaveCount(0);
  assert.equal((await records(page, definitions[1])).length, 0);
  assert.equal(posts, 1);
  assert.deepEqual(pageErrors, []);
  report('Consultar en SAB recupera el mismo corte y retira la identidad confirmada sin otro POST de negocio.');
  fs.writeFileSync(root + '/operation-backup-v6-browser-tests.json', JSON.stringify({ checks, postCount: posts, pageErrors, privateClone: true, checkedAt: new Date().toISOString() }, null, 2));
})().catch(async error => {
  if (page && !page.isClosed()) {
    await page.screenshot({ path: root + '/operation-backup-v6-failure.png', fullPage: true });
    console.error(JSON.stringify({ route: new URL(page.url()).pathname, alerts: await page.getByRole('alert').allTextContents() }));
  }
  console.error(error.stack);
  process.exitCode = 1;
}).finally(async () => { await browser?.close(); });
