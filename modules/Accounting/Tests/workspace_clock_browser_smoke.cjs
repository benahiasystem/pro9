// The clock changes apply only inside Chrome. The private SAB server keeps real time.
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

const actorsFile = root + '/clone-access.json';
const actors = JSON.parse(fs.readFileSync(actorsFile)), actor = actors.revisor;
const fixture = JSON.parse(fs.readFileSync(root + '/sources-ui-fixture.json'));
assert(actor.email.endsWith('.invalid'));
assert(fixture.company_name.startsWith('Origen ficticio UI '));
const origin = 'http://contabilidad.localhost:9080';
const book = '/api/accounting/v1/companies/' + fixture.company_id;
const phrase = 'Equipo ficticio para comprobar la vigencia local';
const concept = 'Borrador ficticio con control horario ' + Date.now();
const checks = [], pageErrors = [], writes = [];
let browser, page;
const report = message => { checks.push(message); console.log(message); };

function observe(tab) {
  tab.on('pageerror', error => pageErrors.push(error.message));
  tab.on('request', req => {
    const url = new URL(req.url());
    if (url.pathname.startsWith(book) && !url.pathname.endsWith('/offline/prepare') && req.method() !== 'GET') writes.push(req.method());
  });
  return tab;
}
async function login(tab) {
  await tab.getByLabel('Correo electrónico de SAB', { exact: true }).fill(actor.email);
  await tab.getByLabel('Contraseña', { exact: true }).fill(actor.password);
  const logged = tab.waitForResponse(r => r.url().endsWith('/api/login') && r.request().method() === 'POST');
  await tab.getByRole('button', { name: 'Entrar', exact: true }).click();
  const loginResponse = await logged;
  assert.equal(loginResponse.status(), 200);
  const challenge = tab.getByLabel('Código de verificación', { exact: true });
  await challenge.waitFor();
  const code = actor.recovery_codes.shift();
  assert(code, 'El usuario ficticio necesita un código MFA.');
  fs.writeFileSync(actorsFile, JSON.stringify(actors, null, 2), { mode: 0o600 });
  await challenge.fill(code);
  const verified = tab.waitForResponse(r => r.url().endsWith('/auth/mfa/verify') && r.request().method() === 'POST');
  await tab.getByRole('button', { name: 'Verificar y continuar', exact: true }).click();
  const verification = await verified;
  assert.equal(verification.status(), 200);
  actor.token = (await loginResponse.json()).token;
  actor.verification = (await verification.json()).verification_token;
  fs.writeFileSync(actorsFile, JSON.stringify(actors, null, 2), { mode: 0o600 });
  await tab.getByLabel('Empresa activa', { exact: true }).selectOption(fixture.company_id);
}
async function prepare(tab) {
  await tab.getByRole('link', { name: 'Preparar trabajo local', exact: true }).click();
  await tab.getByLabel('Frase local de cifrado', { exact: true }).fill(phrase);
  await tab.getByLabel('Repetir frase local', { exact: true }).fill(phrase);
  const request = tab.waitForResponse(r => new URL(r.url()).pathname === book + '/offline/prepare' && r.request().method() === 'POST');
  await tab.getByRole('button', { name: 'Preparar copia cifrada', exact: true }).click();
  const response = await request;
  assert.equal(response.status(), 200);
  assert.equal(response.headers()['x-accounting-isolated-test'], '1');
  await expect(tab.getByRole('heading', { name: 'Copia desbloqueada', exact: true })).toBeVisible();
  return (await response.json()).data;
}
async function readStored(tab, id) {
  return tab.evaluate(async id => {
    const database = await new Promise((resolve, reject) => {
      const opening = indexedDB.open('benahia-accounting-local-v1');
      opening.onsuccess = () => resolve(opening.result);
      opening.onerror = () => reject(opening.error);
    });
    try {
      const read = (store, key) => new Promise((resolve, reject) => {
        const table = database.transaction(store).objectStore(store);
        const request = key === undefined ? table.getAll() : table.get(key);
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
      });
      const [copy, checkpoint, all] = await Promise.all([read('workspaces', id), read('workspaceClocks', id), read('drafts')]);
      return {
        expiresAt: copy?.expiresAt,
        copyIv: [...new Uint8Array(copy?.cipher.iv)],
        checkpoint,
        drafts: all.filter(row => row.workspaceId === id).map(row => ({
          id: row.id,
          bytes: [...new Uint8Array(row.cipher.data)],
        })),
      };
    } finally { database.close(); }
  }, id);
}
async function moveForward(tab, value, id) {
  await tab.clock.setSystemTime(new Date(value));
  await tab.clock.fastForward(6000);
  await expect.poll(async () => (await readStored(tab, id)).checkpoint.wall).toBeGreaterThanOrEqual(value);
}

(async () => {
  browser = await chromium.launch({ executablePath: '/opt/google/chrome/chrome', headless: true, args: ['--no-sandbox', '--host-resolver-rules=MAP contabilidad.localhost 127.0.0.1'] });
  const context = await browser.newContext({ viewport: { width: 1500, height: 1050 } });
  const health = await context.request.get('http://127.0.0.1:9080/api/accounting/v1/health', { headers: { Host: 'contabilidad.localhost:9080' } });
  assert.equal(health.headers()['x-accounting-isolated-test'], '1');
  page = observe(await context.newPage());
  await page.goto(origin + '/contabilidad/');
  await login(page);
  const pkg = await prepare(page);
  const id = pkg.user.id + ':' + pkg.company.id;
  const first = await readStored(page, id);
  assert.equal(Date.parse(first.expiresAt), Date.parse(pkg.expires_at));
  assert(first.checkpoint.effective >= Date.parse(pkg.issued_at));
  await page.waitForFunction(() => !!navigator.serviceWorker.controller);
  await page.getByRole('link', { name: 'Comprobantes', exact: true }).click();
  await page.getByRole('link', { name: 'Nuevo comprobante', exact: true }).click();
  await page.getByLabel('Concepto *', { exact: true }).waitFor();
  await context.setOffline(true);
  await page.getByLabel('Concepto *', { exact: true }).fill(concept);
  await page.getByLabel('Cuenta de línea 1', { exact: true }).selectOption({ label: '1.1.02 · Bancos' });
  await page.getByLabel('Cuenta de línea 2', { exact: true }).selectOption({ label: '3.1 · Capital social' });
  await page.getByLabel('Debe de línea 1', { exact: true }).fill('75,20');
  await page.getByLabel('Haber de línea 2', { exact: true }).fill('75,20');
  await page.getByRole('button', { name: 'Guardar borrador', exact: true }).first().click();
  await page.waitForURL('**/comprobantes/local-*');
  const draft = await readStored(page, id);
  assert.equal(draft.drafts.length, 1);
  report('La copia recién autorizada permite guardar un borrador cifrado sin red.');

  const forward = Date.now() + 180000;
  await page.clock.install();
  await moveForward(page, forward, id);
  await page.close();
  page = observe(await context.newPage());
  await page.clock.setSystemTime(new Date());
  await page.goto(origin + '/contabilidad/');
  assert((await page.evaluate(() => Date.now())) < forward - 60000);
  await page.getByRole('link', { name: 'Abrir copia local', exact: true }).click();
  await page.getByLabel('Frase local', { exact: true }).fill(phrase);
  await page.getByRole('button', { name: 'Desbloquear copia', exact: true }).click();
  await expect(page.getByRole('alert').filter({ hasText: /el reloj del equipo retrocedió/i })).toBeVisible();
  const blocked = await readStored(page, id);
  assert.equal(blocked.checkpoint.problem, 'WORKSPACE_CLOCK_ROLLBACK');
  assert.deepEqual(blocked.copyIv, draft.copyIv);
  assert.deepEqual(blocked.drafts, draft.drafts);
  report('Al reabrir sin red, el reloj anterior al registrado bloquea la copia sin alterar el borrador.');

  const download = page.waitForEvent('download');
  await page.getByRole('button', { name: /^Descargar copia .*Borradores/ }).click();
  const encrypted = JSON.parse(fs.readFileSync(await (await download).path(), 'utf8'));
  assert.equal(encrypted.version, 5);
  assert.equal(encrypted.drafts.length, 1);
  assert(!JSON.stringify(encrypted).includes(concept));
  assert(!('checkpoint' in encrypted.workspace));
  report('La copia bloqueada aún permite descargar el borrador cifrado.');

  await context.setOffline(false);
  await page.getByRole('link', { name: 'Volver al acceso de SAB', exact: true }).click();
  await login(page);
  await prepare(page);
  const renewed = await readStored(page, id);
  assert.notEqual(renewed.checkpoint.grant, first.checkpoint.grant);
  assert.equal(renewed.checkpoint.problem, undefined);
  assert.deepEqual(renewed.drafts, draft.drafts);
  await expect(page.getByRole('link', { name: concept, exact: true })).toBeVisible();
  report('La autorización nueva de SAB abre el mismo borrador y establece un control temporal nuevo.');

  await context.setOffline(true);
  await moveForward(page, Date.now() + 210000, id);
  await page.clock.setSystemTime(new Date(Date.now()));
  await page.clock.fastForward(6000);
  const locked = page.getByRole('heading', { name: 'Sesión bloqueada', exact: true });
  await expect(locked).toBeVisible();
  await expect(page.getByText(/la vigencia de esta copia requiere verificación/i)).toBeVisible();
  assert.equal((await readStored(page, id)).checkpoint.problem, 'WORKSPACE_CLOCK_ROLLBACK');
  assert.deepEqual(writes, []);
  assert.deepEqual(pageErrors, []);
  report('El retroceso durante una sesión bloquea la pantalla sin generar envíos de negocio.');

  fs.writeFileSync(root + '/workspace-clock-browser-tests.json', JSON.stringify({ checks, writes: writes.length, pageErrors, privateClone: true, checkedAt: new Date().toISOString() }, null, 2));
})().catch(async error => {
  if (page && !page.isClosed()) {
    await page.screenshot({ path: root + '/workspace-clock-failure.png', fullPage: true });
    console.error(JSON.stringify({ route: new URL(page.url()).pathname, alerts: await page.getByRole('alert').allTextContents() }));
  }
  console.error(error.stack);
  process.exitCode = 1;
}).finally(async () => { await browser?.close(); });
