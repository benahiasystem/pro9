// Requires a disposable derivative prepared with fictitious sales and payments.
const { chromium, expect: baseExpect } = require(process.env.ACCOUNTING_PLAYWRIGHT_MODULE || '@playwright/test');
const expect = baseExpect.configure({ timeout: 26000 });
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve('.accounting-isolated');
const contextMode = process.argv.includes('--payment-context');
const scenario = contextMode ? 'context' : 'cascade';
const evidencePath = root + '/sales-payment-' + scenario;
const port = 9083;
const statePath = root + '/sales-payment-context-browser-runtime/private';
const fixture = JSON.parse(fs.readFileSync(statePath + '/payment-' + scenario + '-fixture.json'));
const authFile = statePath + '/clone-access.json';
const accounts = JSON.parse(fs.readFileSync(authFile)), actor = accounts.revisor;
assert(actor.email.endsWith('.invalid') && fixture.company_name.startsWith('Origen ficticio UI '));
const origin = 'http://contabilidad.localhost:' + port;
const cut = '/api/accounting/v1/companies/' + fixture.company_id + '/sab/reconciliations';
const checks = [], pageErrors = [];
let browser, page;
const report = message => { checks.push(message); console.log(message); };

(async () => {
  browser = await chromium.launch({ executablePath: '/opt/google/chrome/chrome', headless: true, args: ['--no-sandbox', '--host-resolver-rules=MAP contabilidad.localhost 127.0.0.1'] });
  const context = await browser.newContext({ viewport: { width: 1512, height: 1024 }, serviceWorkers: 'block' });
  const health = await context.request.get('http://127.0.0.1:' + port + '/api/accounting/v1/health', {
    headers: { Host: 'contabilidad.localhost:' + port, Accept: 'application/json' },
  });
  assert.equal(health.headers()['x-accounting-isolated-test'], '1');
  page = await context.newPage();
  page.on('pageerror', error => pageErrors.push(error.message));
  let next = 0;
  await page.route('**/*', async route => {
    const url = new URL(route.request().url());
    if (url.origin !== origin) return route.abort('blockedbyclient');
    if (url.pathname.startsWith('/api/')) {
      const now = Date.now(), start = Math.max(now, next);
      next = start + 900;
      if (start > now) await new Promise(resolve => setTimeout(resolve, start - now));
    }
    return route.continue();
  });
  await page.goto(origin + '/contabilidad/');
  await page.getByLabel('Correo electrónico de SAB', { exact: true }).fill(actor.email);
  await page.getByLabel('Contraseña', { exact: true }).fill(actor.password);
  await page.getByRole('button', {name: 'Entrar', exact: true}).click();
  const challenge = page.getByLabel('Código de verificación', { exact: true });
  await challenge.waitFor();
  const recovery = actor.recovery_codes.shift();
  assert(recovery, 'El usuario de la copia desechable necesita un código MFA ficticio.');
  fs.writeFileSync(authFile, JSON.stringify(accounts, null, 2), { mode: 0o600 });
  await challenge.fill(recovery);
  await page.getByRole('button', { name: 'Verificar y continuar', exact: true }).click();
  await page.getByLabel('Empresa activa', { exact: true }).selectOption(fixture.company_id);
  await page.getByRole('heading', { name: 'Tu contabilidad, en orden', exact: true }).waitFor();
  await page.evaluate(() => {
    history.pushState({}, '', '/contabilidad/conciliacion-sab');
    window.dispatchEvent(new PopStateEvent('popstate'));
  });
  await page.getByLabel('Desde', { exact: true }).fill(fixture.date);
  await page.getByLabel('Hasta', { exact: true }).fill(fixture.date);
  const posted = page.waitForResponse(r => new URL(r.url()).pathname === cut && r.request().method() === 'POST');
  const opened = page.waitForResponse(async r => {
    if (!new URL(r.url()).pathname.startsWith(cut + '/') || r.request().method() !== 'GET') return false;
    const anticipated = (await (await posted).json()).data;
    return new URL(r.url()).pathname === cut + '/' + anticipated?.run_id;
  });
  await page.getByRole('button', { name: 'Capturar conciliación', exact: true }).click();
  const saved = await posted, loaded = await opened;
  assert.equal(saved.headers()['x-accounting-isolated-test'], '1');
  assert.equal(saved.status(), 200, 'SAB debe conservar el corte de la copia desechable.');
  assert.equal(loaded.status(), 200);
  const receipt = (await saved.json()).data, detail = (await loaded.json()).data;
  assert.equal(detail.company_id, fixture.company_id);
  assert.equal(detail.id, receipt.run_id);
  assert.equal(detail.manifest_hash, receipt.manifest_hash);
  const summaries = detail.manifest.native_sales_replay;
  const expectedCount = contextMode ? 2 : 1;
  assert.equal(summaries[contextMode ? 'payment_changes' : 'cascade_payments'].record_count, expectedCount);
  assert.equal(detail.manifest.comparison_complete, false);
  const history = detail.records.filter(record => record.kind === 'native_sales_payment_history' &&
    !!record.native_sales_payment_history.change === contextMode);
  assert.equal(history.length, expectedCount);
  for (const record of history) {
    assert.deepEqual(record.metrics, []);
    assert.equal(record.task_id, null);
    assert.equal(record.native_sales_payment_history.payment_id, fixture.payment_id);
    assert.equal(record.native_sales_payment_history.payment_date, fixture.date);
    assert.equal(record.document.number, fixture.historical_number);
  }
  if (contextMode) {
    const changes = history.map(record => record.native_sales_payment_history.change);
    assert.deepEqual(changes.sort((a, b) => a.action.localeCompare(b.action)), [
      { action: 'insert', side: 'after' }, { action: 'update', side: 'before' },
    ]);
    assert.equal(new Set(history.map(record => record.identity)).size, expectedCount);
  }
  const serialized = JSON.stringify(detail);
  assert(!serialized.includes(contextMode ? 'CNTA-9062' : 'CSAJ-9072') &&
    !serialized.includes('987654.42') && !serialized.includes('REFERENCIA-FICTICIA-RESERVADA'));
  report('La API real atribuye el cobro histórico al emisor del documento y lo separa de totales y tareas.');

  const rows = page.locator('.reconciliation-record').filter({ hasText: fixture.historical_number });
  const row = rows.filter({ hasText: contextMode ? 'Actualización · imagen anterior' : 'Eliminación conservada' });
  await expect(row.getByText('Historial de cobro', { exact: true })).toBeVisible();
  await row.click();
  const evidence = page.getByRole('region', { name: 'Cobro histórico de SAB' });
  const heading = contextMode ? 'Imagen conservada del cobro' : 'Cobro conservado al eliminar la venta';
  await expect(evidence.getByRole('heading', { name: heading, exact: true })).toBeVisible();
  if (contextMode) {
    await expect(evidence.getByText('Actualización · imagen anterior', { exact: true })).toBeVisible();
    await rows.filter({ hasText: 'Registro · imagen posterior' }).click();
    await expect(evidence.getByText('Registro · imagen posterior', { exact: true })).toBeVisible();
    await row.click();
    report('La interfaz distingue el alta del cobro de la imagen anterior a un traslado entre empresas.');
  }
  await expect(evidence.getByText('33,333333333333', { exact: true })).toBeVisible();
  await expect(evidence.getByText('Fracción 100/3', { exact: true })).toBeVisible();
  await expect(evidence.getByText('Fracción 2/7', { exact: true })).toBeVisible();
  await expect(evidence.getByText('Reversión registrada', { exact: true })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Revisar vínculos del pago', exact: true })).toHaveCount(0);
  await evidence.screenshot({ path: evidencePath + '-desktop.png', animations: 'disabled' });
  report('El detalle conserva precisión, impuesto y reversión en una fila histórica sin abrir vínculos del pago vigente.');

  await page.setViewportSize({ width: 390, height: 844 });
  await expect.poll(() => page.locator('.sidebar').evaluate(element => element.getBoundingClientRect().right)).toBeLessThanOrEqual(1);
  assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
  await evidence.screenshot({ path: evidencePath + '-mobile.png', animations: 'disabled' });
  await context.setOffline(true);
  await expect(evidence).toHaveCount(0);
  assert.deepEqual(pageErrors, []);
  report('La evidencia cabe en móvil y se retira al desconectar la consulta de SAB.');
  fs.writeFileSync(evidencePath + '-browser.json', JSON.stringify({ checks, pageErrors, privateDerivative: true, checkedAt: new Date().toISOString() }, null, 2));
})().catch(async error => {
  if (page && !page.isClosed()) {
    await page.screenshot({ path: evidencePath + '-browser-failure.png', fullPage: true });
    console.error(JSON.stringify({ route: new URL(page.url()).pathname, alerts: await page.getByRole('alert').allTextContents() }));
  }
  console.error(error.stack);
  process.exitCode = 1;
}).finally(async () => { await browser?.close(); });
