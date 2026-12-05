const { chromium, expect: baseExpect } = require(process.env.ACCOUNTING_PLAYWRIGHT_MODULE || '@playwright/test');
const expect = baseExpect.configure({ timeout: 25000 });
const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const root = path.resolve(process.env.ACCOUNTING_RUNTIME_DIR || '.accounting-isolated');
assert.equal(path.basename(root), '.accounting-isolated');
if (!process.env.ACCOUNTING_FIXTURE_LOCKED) {
  const run = spawnSync('flock', [root + '/fixture.lock', process.execPath, __filename], { stdio: 'inherit', env: { ...process.env, ACCOUNTING_FIXTURE_LOCKED: '1' } });
  process.exit(run.status ?? 1);
}
function fixtureAction(mode = '') {
  const run = spawnSync('docker', ['exec', '-u', '1000:1000', '-e', 'ACCOUNTING_FIXTURE_LOCKED=1', 'contabilidad-api-v1-web', 'php', 'modules/Accounting/Tests/prepare_reconciliation_fixture.php', ...(mode ? [mode] : [])], { encoding: 'utf8' });
  assert.equal(run.status, 0, run.stdout + run.stderr);
}
fixtureAction();
const fixture = JSON.parse(fs.readFileSync(root + '/reconciliation-fixture.json'));
assert(fixture.company_name.startsWith('Conciliación ficticia '));
const actors = JSON.parse(fs.readFileSync(root + '/clone-access.json')), actor = actors.revisor;
const origin = 'http://contabilidad.localhost:9080', base = '/api/accounting/v1/companies/' + fixture.company_id;
const checks = [], pageErrors = []; let browser, context, page, capturePosts = 0;
const record = message => { checks.push(message); console.log('Check ' + checks.length + ': ' + message); };
const persist = () => fs.writeFileSync(root + '/clone-access.json', JSON.stringify(actors, null, 2));
async function login() {
  await page.getByLabel('Correo electrónico de SAB', { exact: true }).fill(actor.email); await page.getByLabel('Contraseña', { exact: true }).fill(actor.password);
  const logged = page.waitForResponse(r => r.url().endsWith('/api/login') && r.request().method() === 'POST'); await page.getByRole('button', { name: 'Entrar', exact: true }).click(); actor.token = (await (await logged).json()).token;
  await page.getByLabel('Código de verificación', { exact: true }).waitFor(); const code = actor.recovery_codes.shift(); assert(code); persist();
  await page.getByLabel('Código de verificación', { exact: true }).fill(code);
  const verified = page.waitForResponse(r => r.url().endsWith('/auth/mfa/verify') && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Verificar y continuar', exact: true }).click(); actor.verification = (await (await verified).json()).verification_token; persist();
  await page.getByLabel('Empresa activa', { exact: true }).waitFor();
}
async function navigate() {
  await page.evaluate(() => { history.pushState({}, '', '/contabilidad/conciliacion-sab'); window.dispatchEvent(new PopStateEvent('popstate')); });
  await page.getByRole('heading', { name: 'Conciliación de SAB', exact: true }).waitFor();
}
async function api(target, expected = 200, company = fixture.company_id) {
  const response = await context.request.get('http://127.0.0.1:9080/api/accounting/v1/companies/' + company + target, { headers: { Host: 'contabilidad.localhost:9080', Accept: 'application/json', Authorization: 'Bearer ' + actor.token, 'X-Accounting-Verification': actor.verification } });
  assert.equal(response.headers()['x-accounting-isolated-test'], '1'); assert.equal(response.status(), expected); return response.json();
}
async function stored() {
  return page.evaluate(() => new Promise((resolve, reject) => {
    const request = indexedDB.open('benahia-accounting-reconciliation-intents-v1');
    request.onerror = () => reject(new Error('No se pudo leer el registro privado de prueba.'));
    request.onsuccess = () => { const db = request.result, read = db.transaction('captures', 'readonly').objectStore('captures').getAll(); read.onsuccess = () => { resolve(read.result); db.close(); }; read.onerror = () => { db.close(); reject(new Error('Lectura de prueba no disponible.')); }; };
  }));
}
async function capture() {
  const response = page.waitForResponse(r => r.url() === origin + base + '/sab/reconciliations' && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Capturar conciliación', exact: true }).click(); const received = await response; assert.equal(received.status(), 200);
  const receipt = (await received.json()).data; await expect(page.getByRole('heading', { name: 'Captura pendiente de confirmar', exact: true })).toHaveCount(0);
  await page.getByText('Integridad comprobada', { exact: true }).waitFor(); return receipt;
}
function cleanError(error) {
  let text = String(error.stack || error);
  for (const account of Object.values(actors)) for (const key of ['password', 'token', 'verification', 'verification_token']) if (typeof account[key] === 'string' && account[key].length > 3) text = text.split(account[key]).join('[REDACTED]');
  return text.replace(/(authorization:|x-accounting-verification:)[^\n]+/gi, '$1 [REDACTED]');
}
(async () => {
  browser = await chromium.launch({ executablePath: '/opt/google/chrome/chrome', headless: true, args: ['--no-sandbox', '--host-resolver-rules=MAP contabilidad.localhost 127.0.0.1'] });
  context = await browser.newContext({ viewport: { width: 1600, height: 1100 }, serviceWorkers: 'block' });
  const health = await context.request.get('http://127.0.0.1:9080/api/accounting/v1/health', { headers: { Host: 'contabilidad.localhost:9080', Accept: 'application/json' } });
  assert.equal(health.headers()['x-accounting-isolated-test'], '1'); assert.equal(health.status(), 401);
  let nextRequestAt = 0;
  await context.route(origin + '/api/**', async route => {
    const now = Date.now(), at = Math.max(now, nextRequestAt); nextRequestAt = at + 1500;
    if (at > now) await new Promise(resolve => setTimeout(resolve, at - now)); await route.continue();
  });
  page = await context.newPage(); page.on('pageerror', error => pageErrors.push(error.message)); page.on('dialog', dialog => dialog.accept());
  page.on('request', request => { if (request.url() === origin + base + '/sab/reconciliations' && request.method() === 'POST') capturePosts++; });
  await page.goto(origin + '/contabilidad/'); await login(); await page.getByLabel('Empresa activa', { exact: true }).selectOption(fixture.company_id);
  await page.getByRole('heading', { name: 'Tu contabilidad, en orden', exact: true }).waitFor(); await navigate();
  await expect(page.getByRole('button', { name: 'Capturar conciliación', exact: true })).toBeEnabled();
  await page.getByLabel('Desde', { exact: true }).fill(fixture.to); await page.getByLabel('Hasta', { exact: true }).fill(fixture.from);
  await page.getByRole('button', { name: 'Capturar conciliación', exact: true }).click(); await expect(page.getByText(/El intervalo debe estar ordenado/)).toBeVisible();
  assert.equal(capturePosts, 0); assert.deepEqual(await stored(), []);
  record('Un intervalo inválido se rechaza antes de reservar identidad o enviar una captura');
  await page.getByLabel('Desde', { exact: true }).fill(fixture.from); await page.getByLabel('Hasta', { exact: true }).fill(fixture.to);
  const first = await capture(), frozen = (await api('/sab/reconciliations/' + first.run_id)).data;
  assert.equal(frozen.manifest.record_count, fixture.expected_records); assert.equal(frozen.manifest.difference_count, fixture.expected_records); assert.equal(frozen.integrity, 'verified');
  assert.equal((await api('/sab/reconciliations')).data.find(row => row.id === first.run_id).captured_at, frozen.captured_at);
  assert.equal(frozen.manifest.comparison_complete, false);
  const cash = frozen.manifest.groups.find(g => g.scope === 'physical_cash' && g.state === 'active' && g.currency === 'VES');
  assert.deepEqual(cash.sides.source.amounts.cash.total, { d: '1', n: '100' });
  const usd = frozen.manifest.groups.find(g => g.scope === 'documents' && g.currency === 'USD'); assert.equal(usd.sides.source.amounts.total.total.n, '1'); assert.equal(usd.sides.source.amounts.total.total.d, '3');
  record('El corte conserva seis documentos y movimientos, fracción USD exacta y efectivo sin duplicar derivados o reutilizados');
  fixtureAction('mutate');
  await page.getByRole('button', { name: new RegExp('^Corte 1 ·') }).click(); await page.getByText('Integridad comprobada', { exact: true }).waitFor();
  assert.deepEqual((await api('/sab/reconciliations/' + first.run_id)).data, frozen);
  const second = await capture(), observed = (await api('/sab/reconciliations/' + second.run_id)).data;
  assert(observed.records.some(value => value.issues.includes('source_revision_differs'))); assert(observed.records.some(value => value.issues.includes('payment_changed_since_observation')));
  const received = (await api('/documents/' + fixture.sales.received.document_id)).data;
  assert.equal(received.source_revision, 1); assert.equal(received.amounts.total, '1160.000000000000');
  record('Una captura nueva distingue cambios del origen y conserva el manifiesto anterior y el documento recibido');

  let key = '', committed; const commitObserved = new Promise(resolve => { committed = resolve; });
  await page.route(origin + base + '/sab/reconciliations', async route => {
    key = route.request().headers()['idempotency-key'];
    try { const response = await route.fetch(); assert.equal(response.status(), 200); const body = await response.json(); await route.abort('failed'); committed({ status: 200, receipt: body.data }); }
    catch { committed({ error: 'No se pudo completar la simulación de respuesta perdida.' }); }
  }, { times: 1 });
  await page.getByRole('button', { name: 'Capturar conciliación', exact: true }).click(); const lost = await commitObserved; assert.equal(lost.status, 200);
  await expect(page.getByRole('heading', { name: 'Captura pendiente de confirmar', exact: true })).toBeVisible();
  const metadata = await stored(); assert.equal(metadata.length, 1); assert.equal(metadata[0].key, key);
  assert.deepEqual(Object.keys(metadata[0]).sort(), ['schema', 'company', 'user', 'key', 'from', 'to', 'sourceCompany'].sort());
  const beforeReload = capturePosts; await page.reload(); await login(); await navigate();
  await expect(page.getByRole('heading', { name: 'Captura pendiente de confirmar', exact: true })).toBeVisible(); assert.equal(capturePosts, beforeReload);
  record('La respuesta perdida se recupera tras recargar y autenticar de nuevo, sin reenvío automático ni datos contables en el registro local');

  await page.getByLabel('Motivo para cancelar esta captura', { exact: true }).fill('Motivo ficticio que debe conservarse hasta una decisión explícita.');
  await page.getByRole('link', { name: 'Inicio', exact: true }).click();
  await page.getByRole('dialog', { name: 'Motivo sin confirmar', exact: true }).getByRole('button', { name: 'Seguir aquí', exact: true }).click();
  await expect(page.getByLabel('Motivo para cancelar esta captura', { exact: true })).toHaveValue('Motivo ficticio que debe conservarse hasta una decisión explícita.');
  await page.getByLabel('Empresa activa', { exact: true }).selectOption(fixture.foreign_company_id);
  await page.getByRole('dialog', { name: 'Motivo sin confirmar', exact: true }).getByRole('button', { name: 'Descartar texto y salir', exact: true }).click();
  await page.getByRole('heading', { name: 'Tu contabilidad, en orden', exact: true }).waitFor(); await navigate();
  await expect(page.getByRole('heading', { name: 'Captura pendiente de confirmar', exact: true })).toHaveCount(0); await expect(page.locator('body')).not.toContainText(key);
  assert.equal((await stored())[0].key, key); await api('/sab/reconciliations/' + lost.receipt.run_id, 404, fixture.foreign_company_id);
  record('Cambiar de empresa respeta el motivo no confirmado y aísla los manifiestos y pendientes del otro libro');
  await page.getByLabel('Empresa activa', { exact: true }).selectOption(fixture.company_id); await page.getByRole('heading', { name: 'Tu contabilidad, en orden', exact: true }).waitFor(); await navigate();
  await page.getByRole('button', { name: 'Consultar resultado', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Captura pendiente de confirmar', exact: true })).toHaveCount(0); assert.deepEqual(await stored(), []);
  assert.equal((await api('/operations/source.reconcile/' + key)).data.result.run_id, lost.receipt.run_id); assert.equal(capturePosts, beforeReload);
  record('El recibo confirma el mismo corte y retira únicamente su identidad, sin duplicar la captura');

  const wrong = (await api('/sab/reconciliations/' + second.run_id)).data;
  await page.route(origin + base + '/sab/reconciliations/' + first.run_id + '?page=1', route => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: wrong }) }), { times: 1 });
  await page.getByRole('button', { name: new RegExp('^Corte 1 ·') }).click();
  await expect(page.getByText('La respuesta corresponde a otro corte o página. Vuelve a consultar el manifiesto.', { exact: true })).toBeVisible(); assert.equal(await page.locator('.reconciliation-summary').count(), 0);
  await page.getByRole('button', { name: new RegExp('^Corte 1 ·') }).click(); await page.getByText('Integridad comprobada', { exact: true }).waitFor();
  record('Una respuesta de otro corte del mismo libro se rechaza antes de presentar sus cifras');
  await page.evaluate(() => window.scrollTo(0, 0)); await page.screenshot({ path: root + '/reconciliation-desktop.png', fullPage: true });
  await page.setViewportSize({ width: 390, height: 1000 });
  await expect.poll(() => page.locator('.sidebar').evaluate(node => node.getBoundingClientRect().right)).toBeLessThanOrEqual(1);
  assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
  await page.screenshot({ path: root + '/reconciliation-mobile.png', fullPage: true });
  const posted = capturePosts; await context.setOffline(true); await page.evaluate(() => window.dispatchEvent(new Event('offline')));
  await page.getByText('Conecta con SAB para consultar o conservar manifiestos de conciliación.', { exact: true }).waitFor(); assert.equal(await page.locator('.reconciliation-summary').count(), 0);
  await context.setOffline(false); await page.evaluate(() => window.dispatchEvent(new Event('online'))); await page.getByText('Integridad comprobada', { exact: true }).waitFor(); assert.equal(capturePosts, posted);
  record('La interfaz móvil conserva sus magnitudes y la reconexión no captura ni envía operaciones automáticamente');
  assert.deepEqual(pageErrors, []);
  const result = { checks: checks.length, passed: checks, pageErrors, isolated: true, fictitiousEvidence: true, actualIndexedDB: true };
  fs.writeFileSync(root + '/reconciliation-browser-tests.json', JSON.stringify(result, null, 2)); console.log(JSON.stringify(result)); await browser.close();
})().catch(async error => {
  if (page) await page.screenshot({ path: root + '/reconciliation-browser-failure.png', fullPage: true }).catch(() => {});
  console.error(cleanError(error)); if (browser) await browser.close(); process.exit(1);
});
