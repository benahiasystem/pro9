const { chromium, expect: baseExpect } = require(process.env.ACCOUNTING_PLAYWRIGHT_MODULE || '@playwright/test');
const expect = baseExpect.configure({ timeout: 25000 });
const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process'), { randomUUID } = require('node:crypto');
const root = path.resolve(process.env.ACCOUNTING_RUNTIME_DIR || '.accounting-isolated');
assert.equal(path.basename(root), '.accounting-isolated');
if (!process.env.ACCOUNTING_FIXTURE_LOCKED) {
  const child = spawnSync('flock', [root + '/fixture.lock', process.execPath, __filename], { stdio: 'inherit', env: { ...process.env, ACCOUNTING_FIXTURE_LOCKED: '1' } }); process.exit(child.status ?? 1);
}
function fixtureCommand(file, mode) {
  const child = spawnSync('docker', ['exec', '-u', '1000:1000', '-e', 'ACCOUNTING_FIXTURE_LOCKED=1', 'contabilidad-api-v1-web', 'php', 'modules/Accounting/Tests/' + file, mode], { encoding: 'utf8' });
  assert.equal(child.status, 0, child.stdout + child.stderr);
  return child.stdout;
}
fixtureCommand('prepare_reconciliation_fixture.php', 'schedule-execution');
const fixture = JSON.parse(fs.readFileSync(root + '/reconciliation-fixture.json'));
assert(fixture.company_name.startsWith('Conciliación ficticia ')); assert(fixture.from.endsWith('-01'));
const actors = JSON.parse(fs.readFileSync(root + '/clone-access.json')), actor = actors.revisor;
assert((actor.recovery_codes || []).length >= 8, 'Se requieren ocho códigos ficticios.');
const origin = 'http://contabilidad.localhost:9080', base = '/api/accounting/v1/companies/' + fixture.company_id;
let browser, context, page, posts = 0, nextApiAt = 0;
const checks = [], pageErrors = [], initialCodes = [...actor.recovery_codes];
const record = label => { checks.push(label); console.log('Check ' + checks.length + ': ' + label); };
const persist = () => fs.writeFileSync(root + '/clone-access.json', JSON.stringify(actors, null, 2));
function native(mode) { return JSON.parse(fixtureCommand('run_reconciliation_schedule_fixture.php', mode)); }
function cleanError(error) {
  let text = String(error.stack || error);
  for (const account of Object.values(actors)) for (const key of ['password', 'token', 'verification', 'verification_token']) if (typeof account[key] === 'string' && account[key].length > 3) text = text.split(account[key]).join('[REDACTED]');
  for (const code of initialCodes) text = text.split(code).join('[REDACTED]');
  return text.replace(/(authorization:|x-accounting-verification:)[^\n]+/gi, '$1 [REDACTED]');
}
async function login() {
  await page.getByLabel('Correo electrónico de SAB', { exact: true }).fill(actor.email);
  await page.getByLabel('Contraseña', { exact: true }).fill(actor.password);
  const logged = page.waitForResponse(r => r.url().endsWith('/api/login') && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Entrar', exact: true }).click(); actor.token = (await (await logged).json()).token;
  await page.getByLabel('Código de verificación', { exact: true }).waitFor();
  const code = actor.recovery_codes.shift(); assert(code); persist();
  await page.getByLabel('Código de verificación', { exact: true }).fill(code);
  const verified = page.waitForResponse(r => r.url().endsWith('/auth/mfa/verify') && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Verificar y continuar', exact: true }).click(); actor.verification = (await (await verified).json()).verification_token; persist();
  await page.getByLabel('Empresa activa', { exact: true }).waitFor();
}
async function api(target, { method = 'GET', body, headers = {}, expected = 200 } = {}) {
  const at = Math.max(Date.now(), nextApiAt); nextApiAt = at + 1500;
  if (at > Date.now()) await new Promise(resolve => setTimeout(resolve, at - Date.now()));
  const response = await context.request.fetch('http://127.0.0.1:9080' + base + target, { method, data: body, headers: { Host: 'contabilidad.localhost:9080', Accept: 'application/json', Authorization: 'Bearer ' + actor.token, 'X-Accounting-Verification': actor.verification, ...headers } });
  assert.equal(response.headers()['x-accounting-isolated-test'], '1');
  assert.equal(response.status(), expected, 'Unexpected isolated response: ' + target); return response.json();
}
async function navigate() {
  await page.evaluate(() => { history.pushState({}, '', '/contabilidad/conciliacion-sab/programacion'); window.dispatchEvent(new PopStateEvent('popstate')); });
  await page.getByRole('heading', { name: 'Programación de conciliación', exact: true }).waitFor();
  await expect(page.getByRole('button', { name: 'Actualizar programación', exact: true })).toBeEnabled();
}
async function company(id) {
  await page.getByLabel('Empresa activa', { exact: true }).selectOption(id);
  await page.getByRole('heading', { name: 'Tu contabilidad, en orden', exact: true }).waitFor();
}
async function refreshExecutions() {
  await page.getByRole('button', { name: 'Actualizar ejecuciones', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Actualizar ejecuciones', exact: true })).toBeEnabled();
}
(async () => {
  browser = await chromium.launch({ executablePath: '/opt/google/chrome/chrome', headless: true, args: ['--no-sandbox', '--host-resolver-rules=MAP contabilidad.localhost 127.0.0.1'] });
  context = await browser.newContext({ viewport: { width: 1600, height: 1100 }, serviceWorkers: 'block' });
  await context.route('**/*', route => route.request().url().startsWith(origin + '/') ? route.continue() : route.abort('blockedbyclient'));
  let next = 0;
  await context.route(origin + '/api/**', async route => { const at = Math.max(Date.now(), next); next = at + 1500; if (at > Date.now()) await new Promise(resolve => setTimeout(resolve, at - Date.now())); await route.continue(); });
  context.on('page', target => {
    target.on('pageerror', error => pageErrors.push(error.message)); target.on('dialog', dialog => dialog.accept());
    target.on('request', request => { if (request.method() === 'POST' && /\/reconciliation-schedule\/(configure|revoke)$/.test(request.url())) posts++; });
  });
  page = await context.newPage();
  const health = await context.request.get('http://127.0.0.1:9080/api/accounting/v1/health', { headers: { Host: 'contabilidad.localhost:9080', Accept: 'application/json' } });
  assert.equal(health.headers()['x-accounting-isolated-test'], '1'); assert.equal(health.status(), 401);
  await page.goto(origin + '/contabilidad/');
  await login(); await company(fixture.company_id); await navigate();
  await page.getByText('Todavía no hay un plan autorizado para consultar.', { exact: true }).waitFor();
  await page.getByRole('button', { name: 'Preparar autorización', exact: true }).click();
  await page.getByLabel('Hora diaria · Venezuela', { exact: true }).fill('00:00');
  await page.getByLabel('Observar también el día anterior.', { exact: true }).uncheck();
  await page.getByLabel('Mes adicional 1', { exact: true }).fill(fixture.from.slice(0, 7));
  await page.getByLabel('Motivo de la decisión', { exact: true }).fill('Autorizar una observación del mes ficticio aislado y vacío antes de la fixture.');
  await page.getByLabel('Autorizo expresamente estas observaciones bajo mi usuario delegado de SAB.', { exact: true }).check();
  await page.getByRole('button', { name: 'Conservar autorización', exact: true }).click();
  await page.getByText('Esta autorización todavía no tiene fechas planificadas.', { exact: true }).waitFor();
  const firstGrant = (await api('/sab/reconciliation-schedule')).data;
  assert.equal(firstGrant.scheduler_enabled, false); assert.equal(firstGrant.executor_available, true); assert.equal(firstGrant.scheduler_status_basis, 'configuration');
  assert.equal(native('disabled').result.state, 'disabled');
  assert.equal(native('bad-retry').result.code, 'SCHEDULE_COMMAND_OPTIONS');
  assert.equal(native('automatic-retry').result.code, 'SCHEDULE_COMMAND_OPTIONS');
  assert.equal((await api('/sab/reconciliation-schedule/days')).data.total, 0);
  record('La autorización no acredita ejecuciones; el despacho desactivado no crea fechas ni capturas');

  const run = native('process'); assert.equal(run.result.state, 'processed'); assert.equal(run.result.books, 1); assert.equal(run.result.results[0].confirmed, 1); assert.equal(run.financial_effects_unchanged, true);
  const again = native('process'); assert.equal(again.result.state, 'processed'); assert.equal(again.result.results[0].selected_partitions, 0);
  assert.equal(native('manual-retry').result.results[0].selected_partitions, 0);
  const listing = (await api('/sab/reconciliation-schedule/days')).data;
  assert.equal(listing.data[0].state, 'recorded'); assert.equal(listing.data[0].complete, null); assert.equal(listing.data[0].full_capture_evidence_checked, false);
  const dayId = listing.data[0].id;
  const evidence = (await api('/sab/reconciliation-schedule/days/' + dayId)).data;
  assert.equal(evidence.day.complete, true); assert.equal(evidence.day.parts[0].receipt.record_count, fixture.expected_records); assert.equal(evidence.comparison_complete, false);
  const runId = evidence.day.parts[0].receipt.run_id;
  await refreshExecutions();
  await expect(page.locator('.execution-row')).toHaveCount(1);
  await expect(page.locator('.execution-detail')).toContainText('Capturas verificadas');
  await expect(page.locator('.execution-detail')).toContainText('Iniciada por el sistema');
  await expect(page.locator('.execution-detail')).toContainText('Captura atrasada');
  record('El comando real tenancy:run crea una sola captura con evidencia completa, procedencia del sistema y cero efectos financieros');

  await page.getByRole('link', { name: 'Abrir corte conservado', exact: true }).click();
  await page.getByRole('heading', { name: 'Conciliación de SAB', exact: true }).waitFor();
  await expect(page.locator('body')).toContainText('Captura programada iniciada por el sistema');
  await expect(page.locator('.reconciliation-cut')).toContainText('Programada por el sistema');
  assert.equal(new URL(page.url()).searchParams.get('corte'), runId);
  await navigate(); await page.getByRole('link', { name: 'Abrir corte conservado', exact: true }).waitFor();
  record('El corte enlazado conserva su identidad y muestra explícitamente que fue iniciado por el sistema');

  await page.route(origin + base + '/sab/reconciliation-schedule/days/' + dayId, async route => {
    const response = await route.fetch(), body = await response.json(); body.data.day.parts[0].receipt.execution.partition_id = randomUUID(); await route.fulfill({ response, body: JSON.stringify(body) });
  }, { times: 1 });
  await page.locator('.execution-row').click();
  await page.getByText('El historial de ejecución no conserva la empresa, el plan y los intervalos consultados. Vuelve a consultar SAB.', { exact: true }).waitFor();
  await expect(page.locator('.execution-cut')).toHaveCount(0); await expect(page.locator('.execution-part')).toHaveCount(0);
  await page.locator('.execution-row').click(); await page.getByRole('link', { name: 'Abrir corte conservado', exact: true }).waitFor();
  record('Un recibo alterado retira todo el detalle y sus enlaces sin presentar evidencia parcial');

  let release, captured;
  const released = new Promise(resolve => { release = resolve; }), pending = new Promise(resolve => { captured = resolve; });
  await page.route(origin + base + '/sab/reconciliation-schedule/days/' + dayId, async route => { const response = await route.fetch(); captured(); await released; await route.fulfill({ response }); }, { times: 1 });
  await page.locator('.execution-row').click(); await pending;
  await company(fixture.foreign_company_id); release(); await navigate();
  await page.getByText('Todavía no hay un plan autorizado para consultar.', { exact: true }).waitFor();
  await expect(page.locator('.execution-row')).toHaveCount(0); await expect(page.locator('.execution-cut')).toHaveCount(0);
  await company(fixture.company_id); await navigate(); await page.getByRole('link', { name: 'Abrir corte conservado', exact: true }).waitFor();
  record('Cambiar de empresa descarta una respuesta anterior que todavía estaba en vuelo');

  const beforeOffline = posts;
  await context.setOffline(true); await page.evaluate(() => window.dispatchEvent(new Event('offline')));
  await page.getByText('Conecta con SAB para consultar o cambiar la programación. Las decisiones requieren servidor.', { exact: true }).waitFor();
  await expect(page.locator('.execution-row')).toHaveCount(0);
  await context.setOffline(false); await page.evaluate(() => window.dispatchEvent(new Event('online')));
  await page.getByRole('link', { name: 'Abrir corte conservado', exact: true }).waitFor(); assert.equal(posts, beforeOffline);
  await page.evaluate(() => window.scrollTo(0, 0)); await page.screenshot({ path: root + '/schedule-execution-desktop.png', fullPage: true });
  await page.setViewportSize({ width: 390, height: 1000 });
  await expect.poll(() => page.locator('.sidebar').evaluate(node => node.getBoundingClientRect().right)).toBeLessThanOrEqual(1);
  assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
  await page.screenshot({ path: root + '/schedule-execution-mobile.png', fullPage: true });
  await page.setViewportSize({ width: 1600, height: 1100 });
  record('Escritorio y móvil conservan el detalle; perder conexión limpia la vista sin enviar decisiones al reconectar');

  const second = (await api('/sab/reconciliation-schedule/configure', { method: 'POST', body: { binding_hash: firstGrant.binding.hash, plan: { daily_time: '00:00', include_previous_day: false, recent_months: 0, historical_months: [fixture.from.slice(0, 7)] }, reason: 'Otro plan ficticio conserva separados los cortes del primero.', consent: true }, headers: { 'If-Match': String(firstGrant.version), 'Idempotency-Key': 'execution-browser-next-' + randomUUID() } })).data;
  assert.equal(native('plan-only').result.days, 1);
  await page.getByRole('button', { name: 'Actualizar programación', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Actualizar programación', exact: true })).toBeEnabled();
  await page.getByLabel('Plan que vas a consultar', { exact: true }).selectOption(second.authorization_id);
  await expect(page.locator('.execution-part .badge')).toHaveText('Pendiente'); await expect(page.locator('.execution-cut')).toHaveCount(0);
  assert.equal(native('claim-only').result.state, 'claimed'); await refreshExecutions();
  await expect(page.locator('.execution-part .badge')).toHaveText('En ejecución');
  assert.equal(native('complete-claim').result.state, 'confirmed'); await refreshExecutions();
  await expect(page.locator('.execution-part .badge')).toHaveText('Captura verificada');
  await api('/sab/reconciliation-schedule/revoke', { method: 'POST', body: { authorization_id: second.authorization_id, authorization_hash: second.authorization_hash, reason: 'Revocar el plan ficticio conservando las capturas anteriores.', consent: true }, headers: { 'If-Match': String(second.version_after), 'Idempotency-Key': 'execution-browser-revoke-' + randomUUID() } });
  await page.getByRole('button', { name: 'Actualizar programación', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Actualizar programación', exact: true })).toBeEnabled();
  await page.getByLabel('Plan que vas a consultar', { exact: true }).selectOption(firstGrant.authorization_id);
  await expect(page.getByRole('link', { name: 'Abrir corte conservado', exact: true })).toHaveAttribute('href', '/contabilidad/conciliacion-sab?corte=' + runId);
  record('El historial distingue pendiente, en ejecución y confirmada, y conserva otro plan después de revocar');

  assert.equal(native('accountant-only').result.state, 'roles_updated');
  await page.reload(); await login();
  await page.getByRole('link', { name: 'Conciliación SAB', exact: true }).click();
  await page.getByRole('heading', { name: 'Conciliación de SAB', exact: true }).waitFor();
  await expect(page.getByRole('button', { name: 'Capturar conciliación', exact: true })).toBeEnabled();
  await page.getByLabel('Desde', { exact: true }).fill(fixture.from); await page.getByLabel('Hasta', { exact: true }).fill(fixture.to);
  const capture = page.waitForResponse(r => r.url().endsWith(base + '/sab/reconciliations') && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Capturar conciliación', exact: true }).click();
  const response = await capture; assert.equal(response.status(), 200); const manual = (await response.json()).data; assert(!('execution' in manual));
  await page.getByText('Corte conservado con sus páginas y tareas. Las versiones recibidas y el libro permanecen separados.', { exact: true }).waitFor();
  await page.getByRole('link', { name: 'Programación diaria', exact: true }).click();
  await page.getByRole('heading', { name: 'Historial de ejecuciones', exact: true }).waitFor();
  await expect(page.getByRole('button', { name: 'Preparar otro plan', exact: true })).toHaveCount(0);
  const denied = await api('/sab/reconciliation-schedule/configure', { method: 'POST', body: { binding_hash: firstGrant.binding.hash, plan: { daily_time: '00:00', include_previous_day: false, recent_months: 0, historical_months: [fixture.from.slice(0, 7)] }, reason: 'Petición ficticia válida sin permiso para administrar el plan.', consent: true }, headers: { 'If-Match': '4', 'Idempotency-Key': 'accountant-no-admin-' + randomUUID() }, expected: 403 });
  assert.equal(denied.code, 'FORBIDDEN_ACTION');
  record('El contador solicita un corte desde su menú sin recibir permisos para administrar la programación');

  assert.deepEqual(pageErrors, []); native('restore-roles');
  const result = { checks: checks.length, passed: checks, pageErrors, isolated: true, nativeHynCommand: true, noFinancialEffectsFromCaptures: true, summaryNotFullEvidence: true, lateCompanyResponseDiscarded: true, frontendCommit: process.env.ACCOUNTING_FRONTEND_COMMIT || null };
  fs.writeFileSync(root + '/schedule-execution-browser-tests.json', JSON.stringify(result, null, 2)); console.log(JSON.stringify(result)); await browser.close();
})().catch(async error => {
  if (page) await page.screenshot({ path: root + '/schedule-execution-browser-failure.png', fullPage: true }).catch(() => {});
  try { native('restore-roles'); } catch {}
  console.error(cleanError(error)); if (browser) await browser.close(); process.exit(1);
});
