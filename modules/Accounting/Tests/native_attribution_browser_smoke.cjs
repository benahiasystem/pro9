// Native private-clone acceptance. No mock API or external network is used.
const { chromium, expect: baseExpect } = require(process.env.ACCOUNTING_PLAYWRIGHT_MODULE || '@playwright/test');
const expect = baseExpect.configure({ timeout: 20000 });
const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const root = path.resolve(process.env.ACCOUNTING_RUNTIME_DIR || '.accounting-isolated');
assert.equal(path.basename(root), '.accounting-isolated');
if (!process.env.ACCOUNTING_FIXTURE_LOCKED) {
  const run = spawnSync('flock', [root + '/fixture.lock', process.execPath, __filename], { stdio: 'inherit', env: { ...process.env, ACCOUNTING_FIXTURE_LOCKED: '1' } });
  process.exit(run.status ?? 1);
}
const prepared = spawnSync('docker', ['exec', '-u', '1000:1000', '-e', 'ACCOUNTING_FIXTURE_LOCKED=1', 'contabilidad-api-v1-web', 'php', 'modules/Accounting/Tests/prepare_sources_fixture.php', 'ui', 'attribution'], { encoding: 'utf8' });
assert.equal(prepared.status, 0, prepared.stdout + prepared.stderr);
const fixture = JSON.parse(fs.readFileSync(root + '/sources-ui-fixture.json'));
assert(fixture.company_name.startsWith('Origen ficticio UI ')); assert(fixture.attribution);
const actors = JSON.parse(fs.readFileSync(root + '/clone-access.json')), actor = actors.revisor;
assert(actor.email.endsWith('.invalid'));
const origin = 'http://contabilidad.localhost:9080', base = '/api/accounting/v1/companies/' + fixture.company_id;
const checks = [], pageErrors = [], record = message => { checks.push(message); console.log('Check ' + checks.length + ': ' + message); };
const persist = () => fs.writeFileSync(root + '/clone-access.json', JSON.stringify(actors, null, 2));
let browser, context, page;
async function navigate(target) {
  await page.evaluate(value => { history.pushState({}, '', '/contabilidad' + value); window.dispatchEvent(new PopStateEvent('popstate')); }, target);
}
async function api(target, options = {}) {
  const { expected = 200, ...requestOptions } = options;
  const response = await context.request.fetch('http://127.0.0.1:9080' + base + target, { ...requestOptions, headers: { Host: 'contabilidad.localhost:9080', Accept: 'application/json', Authorization: 'Bearer ' + actor.token, 'X-Accounting-Verification': actor.verification, ...requestOptions.headers } });
  assert.equal(response.headers()['x-accounting-isolated-test'], '1'); assert.equal(response.status(), expected, 'HTTP privado inesperado');
  return response.json();
}
(async () => {
  browser = await chromium.launch({ executablePath: '/opt/google/chrome/chrome', headless: true, args: ['--no-sandbox', '--host-resolver-rules=MAP contabilidad.localhost 127.0.0.1'] });
  context = await browser.newContext({ viewport: { width: 1600, height: 1100 }, serviceWorkers: 'block' });
  const health = await context.request.get('http://127.0.0.1:9080/api/accounting/v1/health', { headers: { Host: 'contabilidad.localhost:9080', Accept: 'application/json' } });
  assert.equal(health.headers()['x-accounting-isolated-test'], '1'); assert.equal(health.status(), 401);
  page = await context.newPage(); page.on('pageerror', error => pageErrors.push(error.message));
  let nextRequestAt = 0;
  await page.route('**/*', async route => {
    const url = new URL(route.request().url()); assert.equal(url.origin, origin, 'Sólo el clon privado');
    if (url.pathname.startsWith('/api/')) {
      const now = Date.now(), at = Math.max(now, nextRequestAt); nextRequestAt = at + 1500;
      if (at > now) await new Promise(resolve => setTimeout(resolve, at - now));
    }
    await route.continue();
  });
  await page.goto(origin + '/contabilidad/');
  await page.getByLabel('Correo electrónico de SAB', { exact: true }).fill(actor.email);
  await page.getByLabel('Contraseña', { exact: true }).fill(actor.password);
  const logged = page.waitForResponse(r => r.url().endsWith('/api/login') && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Entrar', exact: true }).click(); actor.token = (await (await logged).json()).token;
  await page.getByLabel('Código de verificación', { exact: true }).waitFor(); const code = actor.recovery_codes.shift(); assert(code); persist();
  await page.getByLabel('Código de verificación', { exact: true }).fill(code);
  const verified = page.waitForResponse(r => r.url().endsWith('/auth/mfa/verify') && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Verificar y continuar', exact: true }).click(); actor.verification = (await (await verified).json()).verification_token; persist();
  await page.getByLabel('Empresa activa', { exact: true }).selectOption(fixture.company_id);
  await page.getByRole('heading', { name: 'Tu contabilidad, en orden' }).waitFor(); await navigate('/pro9');
  await expect(page.getByText('Ventas con emisor coincidente', { exact: true })).toBeVisible();
  await expect(page.getByText('Emisor histórico coincide', { exact: true }).first()).toBeVisible();
  const list = await api('/sab/sources/sales');
  for (const key of ['foreign', 'unknown', 'accented']) {
    assert(!list.data.some(row => row.id === fixture.attribution[key]));
    await api('/sab/sources/sales/' + fixture.attribution[key], { expected: 404 });
  }
  assert(list.data.length >= 1 && list.data.every(row => row.source_attribution.assessment.state === 'native_match'));
  record('Listado y acceso directo filtran emisor ajeno, ausente y Unicode no válido con la autenticación nativa de SAB');
  await page.screenshot({ path: root + '/native-attribution-desktop.png', fullPage: true });
  await page.setViewportSize({ width: 390, height: 844 });
  await expect(page.getByRole('heading', { name: 'SAB', exact: true })).toBeVisible();
  assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
  const scroll = page.getByRole('region', { name: 'Tabla de documentos de origen', exact: true });
  assert(await scroll.evaluate(el => el.scrollWidth > el.clientWidth));
  const party = await page.locator('.source-party-name').first().boundingBox(); assert(party && party.width >= 180 && party.height <= 44);
  await page.screenshot({ path: root + '/native-attribution-mobile.png', fullPage: true });
  record('Interfaz Índigo preciso identifica el alcance de las ventas en escritorio y móvil sin desbordamiento de página');
  const captured = (await api('/sab/reconciliations', { method: 'POST', data: { from: fixture.date, to: fixture.date, source_company_id: fixture.source_company_id }, headers: { 'Idempotency-Key': 'attribution-browser-' + Date.now() } })).data;
  const detail = (await api('/sab/reconciliations/' + captured.run_id)).data;
  assert(!detail.records.some(row => row.identity === 'documents:' + fixture.attribution.foreign));
  const unknown = detail.records.find(row => row.identity === 'documents:' + fixture.attribution.unknown);
  assert(unknown && unknown.current.availability === 'attribution_unverifiable'); assert(!unknown.current.amounts && !unknown.current.party);
  assert(unknown.issues.includes('source_attribution_unverifiable'));
  assert(!JSON.stringify(detail).includes('ATRIBUCION_SECRETO_'));
  record('Conciliación real conserva una incidencia mínima sin datos actuales de ventas no acreditadas');
  await page.setViewportSize({ width: 1600, height: 1100 }); await navigate('/conciliacion-sab?corte=' + captured.run_id);
  const row = page.locator('.reconciliation-record').filter({ hasText: unknown.document.number }); await row.click();
  await expect(page.getByText('No se acredita la pertenencia del origen al libro; los datos actuales están ocultos', { exact: true })).toBeVisible();
  record('El detalle del corte explica la falta de atribución con el compilado descargado de AWS');
  assert.deepEqual(pageErrors, []);
  fs.writeFileSync(root + '/native-attribution-browser-tests.json', JSON.stringify({ checks, pageErrors, checkedAt: new Date().toISOString(), fullV1Complete: false }, null, 2));
})().catch(error => { console.error(error.message); process.exitCode = 1; }).finally(async () => { if (browser) await browser.close(); });
