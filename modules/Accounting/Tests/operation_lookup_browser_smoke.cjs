// Run against a private SAB clone using only fictitious actors and books.
const { chromium, expect: baseExpect } = require(process.env.ACCOUNTING_PLAYWRIGHT_MODULE || '@playwright/test');
const expect = baseExpect.configure({ timeout: 25000 });
const { spawnSync } = require('node:child_process');
const { randomUUID } = require('node:crypto');
const path = require('node:path');
const fs = require('node:fs');
const assert = require('node:assert/strict');
const root = path.resolve('.accounting-isolated');
if (process.env.ACCOUNTING_FIXTURE_LOCKED !== '1') {
  const locked = spawnSync('flock', [root + '/fixture.lock', process.execPath, __filename], {
    env: { ...process.env, ACCOUNTING_FIXTURE_LOCKED: '1' }, stdio: 'inherit',
  });
  process.exit(locked.status ?? 1);
}

const authFile = root + '/clone-access.json';
const actors = JSON.parse(fs.readFileSync(authFile));
const origin = 'http://contabilidad.localhost:9080';
const api = '/api/accounting/v1';
const bookName = 'Empresa de muestra A, C.A.';
const concept = 'Comprobante ficticio para consulta de estado ' + Date.now();
const checks = [], pageErrors = [];
let browser, page, entryPath, original, operationKey, businessPosts = 0;
const report = message => { checks.push(message); console.log(message); };
async function login(actor, loseResponse = false) {
  assert(actor.email.endsWith('.invalid'));
  const context = await browser.newContext({ viewport: { width: 1500, height: 1010 }, serviceWorkers: 'block' });
  const health = await context.request.get('http://127.0.0.1:9080' + api + '/health', { headers: { Host: 'contabilidad.localhost:9080' } });
  assert.equal(health.headers()['x-accounting-isolated-test'], '1');
  const tab = await context.newPage();
  tab.on('pageerror', error => pageErrors.push(error.message));
  let next = 0;
  await tab.route('**/*', async route => {
    const request = route.request(), url = new URL(request.url());
    if (url.origin !== origin) return route.abort('blockedbyclient');
    if (url.pathname.startsWith('/api/')) {
      const now = Date.now(), start = Math.max(next, now);
      next = start + 1000;
      if (start > now) await new Promise(resolve => setTimeout(resolve, start - now));
    }
    if (url.pathname === entryPath && request.method() === 'POST') {
      businessPosts++;
      if (!loseResponse || businessPosts !== 1) return route.abort('blockedbyclient');
      operationKey = request.headers()['idempotency-key'];
      const response = await route.fetch({ maxRetries: 0, maxRedirects: 0 });
      const payload = await response.json();
      original = { status: response.status(), isolated: response.headers()['x-accounting-isolated-test'], data: payload.data, code: payload.code };
      return route.abort('failed');
    }
    return route.continue();
  });
  page = tab;
  await tab.goto(origin + '/contabilidad/');
  await tab.getByLabel('Correo electrónico de SAB', { exact: true }).fill(actor.email);
  await tab.getByLabel('Contraseña', { exact: true }).fill(actor.password);
  const loginResponse = tab.waitForResponse(r => r.url().endsWith('/api/login') && r.request().method() === 'POST');
  await tab.getByRole('button', { name: 'Entrar', exact: true }).click();
  const authenticated = await loginResponse;
  assert.equal(authenticated.status(), 200);
  const challenge = tab.getByLabel('Código de verificación', { exact: true });
  await challenge.waitFor();
  const recovery = actor.recovery_codes.shift();
  assert(recovery, 'El actor de prueba requiere un código MFA ficticio.');
  fs.writeFileSync(authFile, JSON.stringify(actors, null, 2), { mode: 0o600 });
  await challenge.fill(recovery);
  const verification = tab.waitForResponse(r => r.url().endsWith('/auth/mfa/verify') && r.request().method() === 'POST');
  await tab.getByRole('button', { name: 'Verificar y continuar' }).click();
  const verified = await verification;
  assert.equal(verified.status(), 200);
  actor.token = (await authenticated.json()).token;
  actor.verification = (await verified.json()).verification_token;
  fs.writeFileSync(authFile, JSON.stringify(actors, null, 2), { mode: 0o600 });
  await tab.getByLabel('Empresa activa', { exact: true }).selectOption({ label: bookName });
  await expect(tab.getByRole('heading', { name: 'Tu contabilidad, en orden' })).toBeVisible();
  const book = await tab.getByLabel('Empresa activa', { exact: true }).inputValue();
  return { context, tab, book };
}
async function openLookup(tab) {
  await tab.getByRole('link', { name: 'Preparar trabajo local', exact: true }).click();
  const card = tab.getByRole('region', { name: 'Consultar un envío en SAB' });
  await expect(card).toBeVisible();
  return card;
}
async function consult(tab, card, book, key) {
  await card.getByLabel('Tipo de envío').selectOption('entry.create');
  await card.getByLabel('Identidad del envío').fill(key);
  const summary = tab.waitForResponse(r => {
    const url = new URL(r.url());
    return url.pathname === api + '/companies/' + book + '/operations/entry.create/' + key + '/summary' && url.search === '';
  });
  await card.getByRole('button', { name: 'Consultar estado', exact: true }).click();
  const response = await summary;
  assert.equal(response.status(), 200);
  assert.equal(response.request().method(), 'GET');
  assert.match(response.headers()['cache-control'], /\bno-store\b/);
  assert.equal(response.headers()['x-accounting-isolated-test'], '1');
  return (await response.json()).data;
}
(async () => {
  browser = await chromium.launch({ executablePath: '/opt/google/chrome/chrome', headless: true, args: ['--no-sandbox', '--host-resolver-rules=MAP contabilidad.localhost 127.0.0.1'] });
  const source = await login(actors.autor, true);
  entryPath = api + '/companies/' + source.book + '/entries';
  await source.tab.getByRole('link', { name: 'Comprobantes', exact: true }).click();
  await source.tab.getByRole('link', { name: 'Nuevo comprobante', exact: true }).click();
  await source.tab.getByLabel('Concepto *', { exact: true }).fill(concept);
  await source.tab.getByLabel('Cuenta de línea 1', { exact: true }).selectOption({ label: '1.1.02 · Bancos' });
  await source.tab.getByLabel('Cuenta de línea 2', { exact: true }).selectOption({ label: '3.1 · Capital social' });
  await source.tab.getByLabel('Debe de línea 1', { exact: true }).fill('75,20');
  await source.tab.getByLabel('Haber de línea 2', { exact: true }).fill('75,20');
  await source.tab.getByRole('button', { name: 'Guardar borrador', exact: true }).first().click();
  await expect.poll(() => original?.status).toBe(200);
  assert.equal(original.isolated, '1');
  assert.equal(original.data.concept, concept);
  assert.equal(businessPosts, 1);
  await source.context.close();
  report('SAB guardó un borrador ficticio al perderse la respuesta del primer navegador.');

  const fresh = await login(actors.autor);
  assert.equal(fresh.book, source.book);
  const card = await openLookup(fresh.tab);
  await expect(fresh.tab.getByRole('heading', { name: 'Copia desbloqueada', exact: true })).toHaveCount(0);
  const unknown = randomUUID();
  const missing = await consult(fresh.tab, card, fresh.book, unknown);
  assert.deepEqual(missing, { action: 'entry.create', operation_key: unknown, status: 'not_found' });
  await expect(card.getByText(/SAB no encontró un registro para esta identidad/)).toBeVisible();
  const confirmed = await consult(fresh.tab, card, fresh.book, operationKey);
  assert.equal(confirmed.resource_id, original.data.id);
  assert.deepEqual(Object.keys(confirmed).sort(), ['action', 'confirmed_at', 'operation_key', 'resource_id', 'status']);
  assert.equal(confirmed.status, 'confirmed');
  await expect(card.getByText('SAB conserva la confirmación de este envío.')).toBeVisible();
  await expect(card.getByText(concept)).toHaveCount(0);
  await card.getByRole('link', { name: 'Abrir registro en SAB', exact: true }).click();
  await fresh.tab.waitForURL('**/comprobantes/' + original.data.id);
  await expect(fresh.tab.getByText(concept, { exact: true }).first()).toBeVisible();
  report('Un navegador limpio consulta la identidad sin copia, obtiene solo el resumen y abre el mismo borrador.');
  const again = await openLookup(fresh.tab);
  const otherBook = JSON.parse(fs.readFileSync(root + '/sources-ui-fixture.json'));
  assert(otherBook.company_name.startsWith('Origen ficticio UI '));
  let arrivedStatus, release;
  const letReplyGo = new Promise(resolve => { release = resolve; });
  const heldPath = '**/operations/entry.create/' + operationKey + '/summary';
  const holdResponse = async route => {
    const response = await route.fetch({ maxRedirects: 0, maxRetries: 0 });
    arrivedStatus = response.status();
    await letReplyGo;
    await route.fulfill({ response }).catch(() => {});
  };
  await fresh.tab.route(heldPath, holdResponse);
  await again.getByLabel('Tipo de envío').selectOption('entry.create');
  await again.getByLabel('Identidad del envío').fill(operationKey);
  await again.getByRole('button', { name: 'Consultar estado', exact: true }).click();
  await expect.poll(() => arrivedStatus).toBe(200);
  await fresh.tab.getByLabel('Empresa activa', { exact: true }).selectOption(otherBook.company_id);
  release();
  await fresh.tab.unroute(heldPath, holdResponse);
  await expect(again).toHaveCount(0);
  const alternate = await openLookup(fresh.tab);
  await expect(alternate.getByLabel('Identidad del envío')).toHaveValue('');
  await expect(alternate.getByRole('link', { name: 'Abrir registro en SAB' })).toHaveCount(0);
  const acrossBook = await consult(fresh.tab, alternate, otherBook.company_id, operationKey);
  assert.equal(acrossBook.status, 'not_found');
  report('Cambiar de empresa descarta una respuesta en curso y el otro libro no encuentra el envío.');

  await fresh.context.setOffline(true);
  await expect(fresh.tab.getByRole('region', { name: 'Consultar un envío en SAB' })).toHaveCount(0);
  await fresh.context.close();
  report('Al desconectar se retira la consulta y permanece el único POST de negocio.');

  const foreign = await login(actors.revisor);
  assert.equal(foreign.book, source.book);
  const other = await openLookup(foreign.tab);
  const hidden = await consult(foreign.tab, other, foreign.book, operationKey);
  assert.deepEqual(hidden, { action: 'entry.create', operation_key: operationKey, status: 'not_found' });
  await expect(other.getByRole('link', { name: 'Abrir registro en SAB' })).toHaveCount(0);
  assert.equal(businessPosts, 1);
  assert.deepEqual(pageErrors, []);
  report('Una cuenta distinta en la misma empresa recibe ausencia de registro y ningún dato del propietario.');
  fs.writeFileSync(root + '/operation-lookup-browser-tests.json', JSON.stringify({ checks, businessPosts, pageErrors, privateClone: true, checkedAt: new Date().toISOString() }, null, 2));
})().catch(async error => {
  if (page && !page.isClosed()) {
    await page.screenshot({ path: root + '/operation-lookup-failure.png', fullPage: true });
    console.error(JSON.stringify({ route: new URL(page.url()).pathname, alerts: await page.getByRole('alert').allTextContents() }));
  }
  console.error(error.stack);
  process.exitCode = 1;
}).finally(async () => { await browser?.close(); });
