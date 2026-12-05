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
const prepared = spawnSync('docker', ['exec', '-u', '1000:1000', '-e', 'ACCOUNTING_FIXTURE_LOCKED=1', 'contabilidad-api-v1-web', 'php', 'modules/Accounting/Tests/prepare_sources_fixture.php', 'ui'], { encoding: 'utf8' });
assert.equal(prepared.status, 0, prepared.stdout + prepared.stderr);
const fixture = JSON.parse(fs.readFileSync(root + '/sources-ui-fixture.json'));
assert(fixture.company_name.startsWith('Origen ficticio UI '));
const actors = JSON.parse(fs.readFileSync(root + '/clone-access.json')), actor = actors.revisor;
const origin = 'http://contabilidad.localhost:9080', base = '/api/accounting/v1/companies/' + fixture.company_id;
const dbName = 'benahia-accounting-origin-journal-v1', checks = [], pageErrors = [];
const acknowledge = 'Reconocer actualización sin cambio del documento';
const record = message => { checks.push(message); console.log('Check ' + checks.length + ': ' + message); };
const persist = () => fs.writeFileSync(root + '/clone-access.json', JSON.stringify(actors, null, 2));
let browser, context, page;
async function login(target) {
  await target.getByLabel('Correo electrónico de SAB', { exact: true }).fill(actor.email);
  await target.getByLabel('Contraseña', { exact: true }).fill(actor.password);
  const logged = target.waitForResponse(r => r.url().endsWith('/api/login') && r.request().method() === 'POST');
  await target.getByRole('button', { name: 'Entrar', exact: true }).click(); actor.token = (await (await logged).json()).token;
  await target.getByLabel('Código de verificación', { exact: true }).waitFor();
  const code = actor.recovery_codes.shift(); assert(code); persist();
  await target.getByLabel('Código de verificación', { exact: true }).fill(code);
  const verified = target.waitForResponse(r => r.url().endsWith('/auth/mfa/verify') && r.request().method() === 'POST');
  await target.getByRole('button', { name: 'Verificar y continuar', exact: true }).click(); actor.verification = (await (await verified).json()).verification_token; persist();
  await target.getByLabel('Empresa activa', { exact: true }).waitFor();
}
async function review(target, name) {
  const value = fixture.cases[name];
  await target.evaluate(id => { history.pushState({}, '', '/contabilidad/origen?incidencia=' + id); window.dispatchEvent(new PopStateEvent('popstate')); }, value.incident_id);
  await expect(target.locator('.origin-task.selected')).toHaveAttribute('href', '/contabilidad/origen?incidencia=' + value.incident_id);
  await expect(target.locator('.origin-comparison')).toContainText('1.160,00');
  return value;
}
async function open(target, reason) {
  await target.locator('.origin-action').filter({ hasText: acknowledge }).getByRole('button', { name: 'Revisar decisión', exact: true }).click();
  const dialog = target.getByRole('dialog', { name: acknowledge, exact: true });
  await dialog.getByLabel('Motivo de la resolución', { exact: true }).fill(reason);
  return dialog;
}
async function rows(target) {
  return target.evaluate(name => new Promise((resolve, reject) => {
    const request = indexedDB.open(name);
    request.onerror = () => reject(new Error('No se pudo leer el journal de prueba.'));
    request.onsuccess = () => {
      const database = request.result, transaction = database.transaction('identities', 'readonly');
      const reading = transaction.objectStore('identities').getAll();
      reading.onsuccess = () => { resolve(reading.result); database.close(); };
      reading.onerror = () => { database.close(); reject(new Error('No se pudieron leer las identidades de prueba.')); };
    };
  }), dbName);
}
async function api(target, options = {}) {
  const { expected = 200, ...requestOptions } = options;
  const response = await context.request.fetch('http://127.0.0.1:9080' + base + target, { ...requestOptions, headers: { Host: 'contabilidad.localhost:9080', Accept: 'application/json', Authorization: 'Bearer ' + actor.token, 'X-Accounting-Verification': actor.verification, ...options.headers } });
  assert.equal(response.headers()['x-accounting-isolated-test'], '1'); assert.equal(response.status(), expected);
  return response.json();
}
(async () => {
  browser = await chromium.launch({ executablePath: '/opt/google/chrome/chrome', headless: true, args: ['--no-sandbox', '--host-resolver-rules=MAP contabilidad.localhost 127.0.0.1'] });
  context = await browser.newContext({ viewport: { width: 1600, height: 1100 }, serviceWorkers: 'block' });
  const health = await context.request.get('http://127.0.0.1:9080/api/accounting/v1/health', { headers: { Host: 'contabilidad.localhost:9080', Accept: 'application/json' } });
  assert.equal(health.headers()['x-accounting-isolated-test'], '1'); assert.equal(health.status(), 401);
  // Pace native API requests without changing SAB's configured rate limits.
  let nextRequestAt = 0;
  await context.route(origin + '/api/**', async route => {
    const now = Date.now(), at = Math.max(now, nextRequestAt); nextRequestAt = at + 1500;
    if (at > now) await new Promise(resolve => setTimeout(resolve, at - now));
    await route.continue();
  });
  page = await context.newPage(); page.on('pageerror', error => pageErrors.push(error.message)); page.on('dialog', dialog => dialog.accept());
  await page.goto(origin + '/contabilidad/'); await login(page);
  await page.getByLabel('Empresa activa', { exact: true }).selectOption(fixture.company_id);
  const cancellation = await review(page, 'metadata_cancel');
  const firstReason = 'Motivo ficticio de la primera pestaña, conservado únicamente en memoria.';
  let dialog = await open(page, firstReason), posts = 0;
  page.on('request', request => { if (request.url().endsWith('/resolve') && request.method() === 'POST') posts++; });
  await dialog.getByRole('button', { name: 'Volver a revisar', exact: true }).click();
  await page.getByRole('button', { name: 'Bloquear sesión', exact: true }).click();
  await page.getByRole('heading', { name: 'Sesión bloqueada', exact: true }).waitFor();
  assert.equal(await page.locator('#protected-application').isVisible(), false);
  await page.waitForFunction(() => !document.querySelector('.session-lock fieldset')?.disabled);
  await page.getByLabel('Correo electrónico de SAB', { exact: true }).fill(actor.email);
  await page.getByLabel('Contraseña', { exact: true }).fill(actor.password);
  await page.getByRole('button', { name: 'Verificar mi cuenta', exact: true }).click();
  await page.getByLabel('Código de verificación', { exact: true }).waitFor();
  const unlockCode = actor.recovery_codes.shift(); assert(unlockCode); persist();
  await page.getByLabel('Código de verificación', { exact: true }).fill(unlockCode);
  const unlocked = page.waitForResponse(r => r.url().endsWith('/auth/mfa/verify') && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Verificar y desbloquear', exact: true }).click(); actor.verification = (await (await unlocked).json()).verification_token; persist();
  await expect(page.getByRole('heading', { name: 'Sesión bloqueada', exact: true })).toHaveCount(0);
  await page.getByRole('button', { name: 'Continuar revisión', exact: true }).click();
  await expect(dialog.getByLabel('Motivo de la resolución', { exact: true })).toHaveValue(firstReason);
  assert.equal(posts, 0); assert.deepEqual(await rows(page), []);
  record('Bloquear y renovar la cuenta conserva el motivo no enviado detrás de la pantalla protegida');
  await page.evaluate(() => {
    window.__originalAccountingAdd = IDBObjectStore.prototype.add;
    IDBObjectStore.prototype.add = function (...args) {
      if (this.transaction.db.name === 'benahia-accounting-origin-journal-v1' && this.name === 'identities') throw new DOMException('Almacenamiento de prueba lleno', 'QuotaExceededError');
      return window.__originalAccountingAdd.apply(this, args);
    };
  });
  await dialog.getByRole('button', { name: 'Confirmar resolución', exact: true }).click();
  await expect(page.getByText(/Almacenamiento de prueba lleno/)).toBeVisible();
  assert.equal(posts, 0); assert.deepEqual(await rows(page), []);
  await page.evaluate(() => { IDBObjectStore.prototype.add = window.__originalAccountingAdd; delete window.__originalAccountingAdd; });
  await page.getByRole('button', { name: 'Continuar revisión', exact: true }).click();
  await expect(page.getByLabel('Motivo de la resolución', { exact: true })).toHaveValue(firstReason);
  record('Un fallo de almacenamiento impide el POST y conserva el motivo sin crear una identidad solo en memoria');

  const second = await context.newPage(); second.on('pageerror', error => pageErrors.push(error.message)); second.on('dialog', value => value.accept());
  // Delay only journal notifications to exercise a stale second tab against
  // the actual IndexedDB transaction, then deliver the queued notification.
  await second.addInitScript(() => {
    let held = true; const queue = [], original = BroadcastChannel.prototype.addEventListener;
    BroadcastChannel.prototype.addEventListener = function (type, listener, ...rest) {
      if (this.name === 'benahia-accounting-origin-journal-v1' && type === 'message') {
        return original.call(this, type, event => { const deliver = () => listener.call(this, event); if (held) queue.push(deliver); else deliver(); }, ...rest);
      }
      return original.call(this, type, listener, ...rest);
    };
    window.__releaseOriginNotifications = () => { held = false; for (const deliver of queue.splice(0)) deliver(); };
  });
  await second.goto(origin + '/contabilidad/'); await login(second);
  await second.getByLabel('Empresa activa', { exact: true }).selectOption(fixture.company_id); await review(second, 'metadata_cancel');
  const secondReason = 'Motivo ficticio de la segunda pestaña que debe conservarse sin sustituciones.';
  const otherDialog = await open(second, secondReason);
  let cancelledKey = '', cancelledBody, aborted;
  const abortObserved = new Promise(resolve => { aborted = resolve; });
  await page.route(origin + base + '/sab/incidents/' + cancellation.incident_id + '/resolve', async route => {
    cancelledKey = route.request().headers()['idempotency-key']; cancelledBody = route.request().postDataJSON(); await route.abort('failed'); aborted();
  }, { times: 1 });
  await dialog.getByRole('button', { name: 'Confirmar resolución', exact: true }).click(); await abortObserved;
  await otherDialog.getByRole('button', { name: 'Confirmar resolución', exact: true }).click();
  await expect(second.getByText(/Consulta o cancela el envío original antes/)).toBeVisible();
  await second.getByRole('button', { name: 'Continuar revisión', exact: true }).click();
  await expect(otherDialog.getByLabel('Motivo de la resolución', { exact: true })).toHaveValue(secondReason);
  await second.evaluate(() => window.__releaseOriginNotifications());
  await expect(otherDialog.getByText(/Otra pestaña registró un envío/)).toBeVisible();
  await expect(otherDialog.getByLabel('Motivo de la resolución', { exact: true })).toHaveValue(secondReason);
  await expect(otherDialog.getByRole('button', { name: 'Confirmar resolución', exact: true })).toBeDisabled();
  assert.equal(posts, 1);
  const identities = await rows(page); assert.equal(identities.length, 1); assert.equal(identities[0].key, cancelledKey);
  assert.deepEqual(Object.keys(identities[0]).sort(), ['schema', 'company', 'user', 'incident', 'incidentVersion', 'document', 'documentVersion', 'observedVersion', 'revision', 'key', 'action'].sort());
  assert(!JSON.stringify(identities).includes('Motivo ficticio'));
  record('IndexedDB rechaza otra clave desde una pestaña desactualizada; la notificación conserva el motivo y solo se guardan metadatos permitidos');

  await otherDialog.getByRole('button', { name: 'Volver a revisar', exact: true }).click();
  await second.getByRole('button', { name: 'Descartar este motivo y consultar envío', exact: true }).click();
  await expect(second.getByRole('heading', { name: 'Resolución pendiente de confirmar', exact: true })).toBeVisible();
  await expect(second.getByRole('button', { name: 'Reintentar mismo envío', exact: true })).toBeDisabled();
  await expect(second.locator('body')).not.toContainText(firstReason);
  await second.getByLabel('Motivo para cancelar este envío', { exact: true }).fill('Cancelar el envío ficticio antes de reconstruir una decisión diferente.');
  await second.getByRole('button', { name: 'Cancelar envío pendiente', exact: true }).click();
  await expect(second.getByRole('heading', { name: 'Resolución pendiente de confirmar', exact: true })).toHaveCount(0);
  assert.deepEqual(await rows(second), []);
  assert.equal((await api('/sab/incidents/' + cancellation.incident_id + '/resolve', { method: 'POST', data: cancelledBody, expected: 409, headers: { 'If-Match': '1', 'Idempotency-Key': cancelledKey } })).code, 'OPERATION_CANCELLED');
  await page.getByRole('button', { name: 'Consultar resultado', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Resolución pendiente de confirmar', exact: true })).toHaveCount(0);
  record('Otra pestaña puede consultar y cancelar con la misma identidad; el servidor rechaza una solicitud tardía');
  await second.close();

  const metadata = await review(page, 'metadata'); dialog = await open(page, 'Motivo ficticio que llegará a SAB antes de perderse su respuesta.');
  let uncertainKey = '', committed; const commitObserved = new Promise(resolve => { committed = resolve; });
  await page.route(origin + base + '/sab/incidents/' + metadata.incident_id + '/resolve', async route => {
    uncertainKey = route.request().headers()['idempotency-key'];
    try { const response = await route.fetch(); assert.equal(response.status(), 200); await route.abort('failed'); committed({ status: response.status() }); }
    catch { committed({ error: 'La simulación no pudo confirmar el commit.' }); }
  }, { times: 1 });
  await dialog.getByRole('button', { name: 'Confirmar resolución', exact: true }).click(); assert.deepEqual(await commitObserved, { status: 200 });
  await expect(page.getByRole('button', { name: 'Consultar resultado', exact: true })).toBeEnabled();
  assert.equal((await rows(page))[0].key, uncertainKey);
  await page.evaluate(company => localStorage.setItem('accounting.company', company), fixture.foreign_company_id);
  await page.reload(); await login(page);
  await page.evaluate(id => { history.pushState({}, '', '/contabilidad/origen?incidencia=' + id); window.dispatchEvent(new PopStateEvent('popstate')); }, metadata.incident_id);
  await page.getByRole('heading', { name: 'Revisión de origen', exact: true }).waitFor();
  await expect(page.getByLabel('Empresa activa', { exact: true })).toHaveValue(fixture.foreign_company_id);
  await expect(page.getByRole('heading', { name: 'Resolución pendiente de confirmar', exact: true })).toHaveCount(0);
  await expect(page.locator('body')).not.toContainText(uncertainKey);
  assert.equal((await rows(page))[0].key, uncertainKey);
  record('Recargar y entrar en otra empresa conserva la identidad sin mostrar los pendientes ajenos');
  await page.getByLabel('Empresa activa', { exact: true }).selectOption(fixture.company_id);
  await page.getByRole('heading', { name: 'Tu contabilidad, en orden', exact: true }).waitFor();
  await page.evaluate(id => { history.pushState({}, '', '/contabilidad/origen?incidencia=' + id); window.dispatchEvent(new PopStateEvent('popstate')); }, metadata.incident_id);
  await expect(page.getByRole('heading', { name: 'Resolución pendiente de confirmar', exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Reintentar mismo envío', exact: true })).toBeDisabled();
  await expect(page.getByText('Se recuperó la identidad sin el formulario original. Consulta o cancela; no se reenviará automáticamente.', { exact: true })).toBeVisible();
  await page.route(origin + base + '/operations/source.resolve/' + uncertainKey, route => route.fulfill({ status: 409, contentType: 'application/json', body: JSON.stringify({ code: 'SOURCE_RECEIPT_INTEGRITY', message: 'El recibo de prueba no coincide con su evidencia. Conserva la identidad.' }) }), { times: 1 });
  await page.getByRole('button', { name: 'Consultar resultado', exact: true }).click();
  await expect(page.getByText('El recibo de prueba no coincide con su evidencia. Conserva la identidad.', { exact: true })).toBeVisible();
  assert.equal((await rows(page))[0].key, uncertainKey);
  record('Una respuesta de integridad fallida mantiene la identidad recuperada y bloquea su sustitución');
  const beforeRecovery = posts;
  await page.getByRole('button', { name: 'Consultar resultado', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Resolución pendiente de confirmar', exact: true })).toHaveCount(0);
  await page.locator('.origin-decision').waitFor();
  assert.equal(posts, beforeRecovery); assert.deepEqual(await rows(page), []);
  const history = (await api('/documents/' + metadata.document_id + '/revisions/1')).data;
  assert.equal(history.resolutions.length, 1); assert.equal(history.resolutions[0].integrity, 'verified');
  record('Después de una recarga, el recibo recupera una única decisión sin reenviar ni reconstruir su motivo');
  assert.deepEqual(pageErrors, []);
  const result = { checks: checks.length, passed: checks, pageErrors, isolated: true, fictitiousEvidence: true, actualIndexedDB: true };
  fs.writeFileSync(root + '/source-journal-browser-tests.json', JSON.stringify(result, null, 2)); console.log(JSON.stringify(result));
  await browser.close();
})().catch(async error => {
  if (page) await page.screenshot({ path: root + '/source-journal-browser-failure.png', fullPage: true }).catch(() => {});
  console.error(error.stack); if (browser) await browser.close(); process.exit(1);
});
