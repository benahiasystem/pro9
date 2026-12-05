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
const checks = [], pageErrors = [];
const acknowledge = 'Reconocer actualización sin cambio del documento';
const record = message => { checks.push(message); console.log('Check ' + checks.length + ': ' + message); };
const persist = () => fs.writeFileSync(root + '/clone-access.json', JSON.stringify(actors, null, 2));
let browser, context, page;
async function navigate(target) {
  const state = page.getByLabel('Estado de revisión', { exact: true });
  if (await state.count()) await expect(state).toBeEnabled();
  await page.evaluate(value => { history.pushState({}, '', '/contabilidad' + value); window.dispatchEvent(new PopStateEvent('popstate')); }, target);
}
async function api(target, options = {}) {
  const { expected = 200, ...requestOptions } = options;
  const response = await context.request.fetch('http://127.0.0.1:9080' + base + target, { ...requestOptions, headers: { Host: 'contabilidad.localhost:9080', Accept: 'application/json', Authorization: 'Bearer ' + actor.token, 'X-Accounting-Verification': actor.verification, ...options.headers } });
  assert.equal(response.headers()['x-accounting-isolated-test'], '1');
  assert.equal(response.status(), expected, 'HTTP de verificación privada inesperado.');
  return response.json();
}
async function reviewCase(name) {
  const value = fixture.cases[name];
  await navigate('/origen?incidencia=' + value.incident_id);
  await expect(page.locator('.origin-task.selected')).toHaveAttribute('href', '/contabilidad/origen?incidencia=' + value.incident_id);
  await expect(page.locator('.origin-comparison')).toContainText('1.160,00');
  return value;
}
async function openDecision() {
  await page.locator('.origin-action').filter({ hasText: acknowledge }).getByRole('button', { name: 'Revisar decisión', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: acknowledge, exact: true }); await expect(dialog).toBeVisible(); return dialog;
}
async function confirm(dialog) {
  await dialog.getByLabel('Motivo de la resolución', { exact: true }).fill('Revisión ficticia explícita con su evidencia original conservada.');
  await dialog.getByRole('button', { name: 'Confirmar resolución', exact: true }).click();
}
(async () => {
  browser = await chromium.launch({ executablePath: '/opt/google/chrome/chrome', headless: true, args: ['--no-sandbox', '--host-resolver-rules=MAP contabilidad.localhost 127.0.0.1'] });
  context = await browser.newContext({ viewport: { width: 1600, height: 1100 }, serviceWorkers: 'block' });
  const health = await context.request.get('http://127.0.0.1:9080/api/accounting/v1/health', { headers: { Host: 'contabilidad.localhost:9080', Accept: 'application/json' } });
  assert.equal(health.headers()['x-accounting-isolated-test'], '1'); assert.equal(health.status(), 401);
  page = await context.newPage(); page.on('pageerror', error => pageErrors.push(error.message));
  // Exercise SAB's unchanged native 60/min limit at a human request rate.
  // This includes authenticated reads triggered by company/MFA refreshes.
  let nextRequestAt = 0;
  await page.route(origin + '/api/**', async route => {
    const now = Date.now(), at = Math.max(now, nextRequestAt); nextRequestAt = at + 1500;
    if (at > now) await new Promise(resolve => setTimeout(resolve, at - now));
    await route.continue();
  });
  await page.goto(origin + '/contabilidad/');
  await page.getByLabel('Correo electrónico de SAB', { exact: true }).fill(actor.email); await page.getByLabel('Contraseña', { exact: true }).fill(actor.password);
  const logged = page.waitForResponse(r => r.url().endsWith('/api/login') && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Entrar', exact: true }).click(); actor.token = (await (await logged).json()).token;
  await page.getByLabel('Código de verificación', { exact: true }).waitFor(); const code = actor.recovery_codes.shift(); assert(code); persist();
  await page.getByLabel('Código de verificación', { exact: true }).fill(code);
  const verified = page.waitForResponse(r => r.url().endsWith('/auth/mfa/verify') && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Verificar y continuar', exact: true }).click(); actor.verification = (await (await verified).json()).verification_token; persist();
  await page.getByLabel('Empresa activa', { exact: true }).selectOption(fixture.company_id);
  await page.getByRole('heading', { name: 'Tu contabilidad, en orden' }).waitFor();

  const monetary = await reviewCase('monetary');
  await expect(page.locator('.origin-comparison')).toContainText('2.320,00');
  await expect(page.locator('.origin-action').filter({ hasText: 'Aplicar revisión después de los reversos' }).getByRole('button', { name: 'Revisar decisión', exact: true })).toBeDisabled();
  const originalEntry = (await api('/entries/' + monetary.entry_id)).data;
  record('Comparación exacta del documento registrado y observado; aplicación bloqueada mientras el asiento conserva sus efectos');

  await page.getByLabel('Estado de revisión', { exact: true }).selectOption('all');
  await expect(page.locator('.origin-comparison')).toContainText('2.320,00');
  assert(page.url().includes(monetary.incident_id));
  record('El filtro conserva la incidencia seleccionada explícitamente');

  await navigate('/comprobantes/' + monetary.entry_id);
  await page.getByRole('link', { name: 'Consultar origen conservado · revisión 1', exact: true }).click();
  await page.getByRole('heading', { name: 'Origen · revisión 1', exact: true }).waitFor();
  await expect(page.locator('.origin-amounts')).toContainText('1.160,00');
  await navigate('/documentos/' + monetary.document_id + '/origen/2');
  await page.getByRole('heading', { name: 'Origen · revisión 2', exact: true }).waitFor();
  await expect(page.locator('.origin-amounts')).toContainText('2.320,00');
  record('El asiento conserva enlace a su revisión original y el historial distingue la nueva versión');

  await page.getByLabel('Empresa activa', { exact: true }).selectOption(fixture.foreign_company_id);
  await navigate('/documentos/' + monetary.document_id + '/origen/1');
  await page.getByRole('alert').waitFor(); assert.equal(await page.locator('.origin-amounts').count(), 0);
  await page.getByLabel('Empresa activa', { exact: true }).selectOption(fixture.company_id);
  record('Cambiar de empresa descarta los datos de la revisión anterior y el servidor rechaza el registro ajeno');

  const mfa = await reviewCase('metadata_mfa'); let dialog = await openDecision();
  await dialog.getByLabel('Motivo de la resolución', { exact: true }).fill('Motivo ficticio que debe conservarse al revisar la navegación.');
  await dialog.getByRole('button', { name: 'Volver a revisar', exact: true }).click();
  await page.getByRole('link', { name: 'Inicio', exact: true }).click();
  const leave = page.getByRole('dialog', { name: 'Revisión sin confirmar', exact: true });
  await leave.getByRole('button', { name: 'Seguir aquí', exact: true }).click();
  await page.getByRole('button', { name: 'Continuar revisión', exact: true }).click();
  await expect(page.getByLabel('Motivo de la resolución', { exact: true })).toHaveValue('Motivo ficticio que debe conservarse al revisar la navegación.');
  await page.getByRole('button', { name: 'Volver a revisar', exact: true }).click();
  await page.getByRole('link', { name: 'Inicio', exact: true }).click();
  await page.getByRole('dialog', { name: 'Revisión sin confirmar', exact: true }).getByRole('button', { name: 'Salir y consultar después', exact: true }).click();
  await page.getByRole('heading', { name: 'Tu contabilidad, en orden' }).waitFor();
  record('La navegación protege el motivo y solo lo descarta después de una decisión explícita');

  await reviewCase('metadata_mfa'); dialog = await openDecision();
  await page.route(origin + base + '/sab/incidents/' + mfa.incident_id + '/resolve', route => route.fulfill({ status: 403, contentType: 'application/json', body: JSON.stringify({ code: 'MFA_REQUIRED', message: 'Confirma la verificación en dos pasos para continuar.' }) }), { times: 1 });
  await confirm(dialog);
  await dialog.getByLabel('Código de verificación o recuperación', { exact: true }).waitFor();
  // Keep the contextual read pending while MFA replaces the session. A frozen
  // operation must still retry with its original identity, independent of it.
  let releaseReads; const readsReady = new Promise(resolve => { releaseReads = resolve; });
  const heldReads = [], routeErrors = [];
  await page.route(origin + base + '/sab/incidents/' + mfa.incident_id, route => {
    const task = readsReady.then(() => route.continue()).catch(error => { routeErrors.push(error.message); });
    heldReads.push(task); return task;
  });
  const fresh = actor.recovery_codes.shift(); assert(fresh); persist();
  await dialog.getByLabel('Código de verificación o recuperación', { exact: true }).fill(fresh);
  const contextualRead = page.waitForRequest(r => r.url() === origin + base + '/sab/incidents/' + mfa.incident_id && r.method() === 'GET');
  const renewed = page.waitForResponse(r => r.url().endsWith('/auth/mfa/verify') && r.request().method() === 'POST');
  await dialog.getByRole('button', { name: 'Verificar cuenta', exact: true }).click(); actor.verification = (await (await renewed).json()).verification_token; persist();
  await contextualRead;
  await expect(dialog.getByRole('button', { name: 'Confirmar resolución', exact: true })).toBeEnabled();
  const resolvedAfterMfa = page.waitForResponse(r => r.url() === origin + base + '/sab/incidents/' + mfa.incident_id + '/resolve' && r.request().method() === 'POST');
  await dialog.getByRole('button', { name: 'Confirmar resolución', exact: true }).click();
  try { const response = await resolvedAfterMfa; assert.equal(response.status(), 200, 'La resolución tras MFA fue rechazada: ' + response.status() + ' ' + await response.text()); }
  finally { releaseReads(); await Promise.all(heldReads); }
  await page.unroute(origin + base + '/sab/incidents/' + mfa.incident_id);
  assert.deepEqual(routeErrors, [], 'La lectura contextual retenida debe poder completarse.');
  await page.locator('.origin-decision').waitFor();
  record('Una respuesta MFA vencida conserva motivo e identidad; la renovación real no confirma automáticamente la resolución');

  await page.route(origin + base + '/documents/' + mfa.document_id + '/revisions/1', async route => {
    const response = await route.fetch(), body = await response.json();
    assert.equal(body.data.resolutions[0].integrity, 'verified');
    body.data.resolutions[0].integrity = 'failed'; body.data.resolutions[0].reason = 'MOTIVO_NO_VERIFICADO_QUE_NO_DEBE_MOSTRARSE';
    body.data.resolutions[0].integrity_note = 'La decisión no coincide con su huella conservada.';
    await route.fulfill({ response, json: body });
  }, { times: 1 });
  await navigate('/documentos/' + mfa.document_id + '/origen/1');
  await page.locator('.origin-decision-warning').waitFor();
  await expect(page.locator('body')).not.toContainText('MOTIVO_NO_VERIFICADO_QUE_NO_DEBE_MOSTRARSE');
  record('El historial distingue una decisión no comprobada y oculta su motivo alterado');

  const metadata = await reviewCase('metadata'); dialog = await openDecision(); let uncertainKey = '';
  let committed; const commitObserved = new Promise(resolve => { committed = resolve; });
  await page.route(origin + base + '/sab/incidents/' + metadata.incident_id + '/resolve', async route => { uncertainKey = route.request().headers()['idempotency-key']; try { const response = await route.fetch(); assert.equal(response.status(), 200); await route.abort('failed'); committed({ status: response.status() }); } catch { committed({ error: 'La simulación de respuesta perdida no terminó.' }); } }, { times: 1 });
  await confirm(dialog);
  assert.deepEqual(await commitObserved, { status: 200 });
  await page.getByRole('heading', { name: 'Resolución pendiente de confirmar', exact: true }).waitFor(); assert(uncertainKey);
  await page.getByLabel('Empresa activa', { exact: true }).selectOption(fixture.foreign_company_id);
  await expect(page.getByLabel('Empresa activa', { exact: true })).toHaveValue(fixture.company_id);
  await page.getByRole('button', { name: 'Consultar resultado', exact: true }).click();
  await page.locator('.origin-decision').waitFor();
  assert.equal((await api('/operations/source.resolve/' + uncertainKey)).data.status, 'confirmed');
  assert.deepEqual((await api('/entries/' + metadata.entry_id)).data.source_revision, 1);
  record('Respuesta perdida después del commit: la identidad original permanece, bloquea cambiar de empresa y recupera una única resolución');

  const cancellation = await reviewCase('metadata_cancel'); dialog = await openDecision(); let cancelledKey = '', cancelledBody;
  let aborted; const abortObserved = new Promise(resolve => { aborted = resolve; });
  await page.route(origin + base + '/sab/incidents/' + cancellation.incident_id + '/resolve', async route => { cancelledKey = route.request().headers()['idempotency-key']; cancelledBody = route.request().postDataJSON(); await route.abort('failed'); aborted(); }, { times: 1 });
  await confirm(dialog); await abortObserved; await page.getByRole('heading', { name: 'Resolución pendiente de confirmar', exact: true }).waitFor();
  await page.getByLabel('Motivo para cancelar este envío', { exact: true }).fill('Cancelar explícitamente el envío ficticio incierto antes de otra revisión.');
  await page.getByRole('button', { name: 'Cancelar envío pendiente', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Resolución pendiente de confirmar', exact: true })).toHaveCount(0);
  assert.equal((await api('/operations/source.resolve/' + cancelledKey)).data.status, 'cancelled');
  assert.equal((await api('/sab/incidents/' + cancellation.incident_id + '/resolve', { method: 'POST', data: cancelledBody, expected: 409, headers: { 'If-Match': '1', 'Idempotency-Key': cancelledKey } })).code, 'OPERATION_CANCELLED');
  record('La cancelación explícita conserva el motivo y rechaza un envío tardío con la misma identidad');

  const missing = fixture.cases.missing; await navigate('/documentos/' + missing.document_id);
  await page.getByRole('button', { name: 'Comprobar origen en SAB', exact: true }).click();
  await page.getByRole('heading', { name: 'Revisión de origen', exact: true }).waitFor();
  await expect(page.locator('.origin-case-detail')).toContainText('no está disponible en SAB');
  const missingReview = (await api('/documents/' + missing.document_id)).data.origin_review;
  const absent = (await api('/sab/incidents/' + missingReview.incident_id)).data;
  assert(Object.values(absent.actions).every(value => !value));
  record('Comprobar el origen desde el documento recibido registra una ausencia sin inferir anulación');

  await reviewCase('monetary'); await page.evaluate(() => window.scrollTo(0, 0)); await page.screenshot({ path: root + '/sources-desktop.png', fullPage: true });
  await page.setViewportSize({ width: 390, height: 1000 });
  assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
  await page.screenshot({ path: root + '/sources-mobile.png', fullPage: true });
  await context.setOffline(true); await page.evaluate(() => window.dispatchEvent(new Event('offline')));
  await expect(page.getByText('Conecta con SAB para consultar y resolver cambios del origen. Los asientos definitivos se conservan en el servidor.', { exact: true })).toBeVisible();
  assert.equal(await page.locator('.origin-comparison').count(), 0);
  await context.setOffline(false); await page.evaluate(() => window.dispatchEvent(new Event('online')));
  await page.locator('.origin-comparison').waitFor();
  record('Diseño móvil legible y revisión definitiva disponible solo con conexión al servidor');
  assert.deepEqual((await api('/entries/' + monetary.entry_id)).data, originalEntry);
  assert.deepEqual(pageErrors, []);
  const result = { checks: checks.length, passed: checks, pageErrors, isolated: true, fictitiousEvidence: true };
  fs.writeFileSync(root + '/sources-browser-tests.json', JSON.stringify(result, null, 2)); console.log(JSON.stringify(result));
  await browser.close();
})().catch(async error => {
  if (page) { await page.screenshot({ path: root + '/sources-browser-failure.png', fullPage: true }).catch(() => {}); }
  console.error(error.stack); if (browser) await browser.close(); process.exit(1);
});
