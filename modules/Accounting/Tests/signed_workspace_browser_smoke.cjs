// Requires the preview's configured Ed25519 seed and an AWS build with its public pin.
const { chromium, expect: baseExpect } = require(process.env.ACCOUNTING_PLAYWRIGHT_MODULE || '@playwright/test');
const expect = baseExpect.configure({ timeout: 22000 });
const fs = require('node:fs');
const path = require('node:path');
const { createPublicKey, randomUUID, verify } = require('node:crypto');
const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const root = path.resolve('.accounting-isolated');
if (process.env.ACCOUNTING_FIXTURE_LOCKED !== '1') {
  const locked = spawnSync('flock', [root + '/fixture.lock', process.execPath, __filename], {
    env: { ...process.env, ACCOUNTING_FIXTURE_LOCKED: '1' }, stdio: 'inherit',
  });
  process.exit(locked.status ?? 1);
}

const fixture = JSON.parse(fs.readFileSync(root + '/sources-ui-fixture.json'));
const authFile = root + '/clone-access.json';
const actors = JSON.parse(fs.readFileSync(authFile)), actor = actors.revisor;
const pin = Buffer.from(fs.readFileSync(root + '/preview-workspace-public-key', 'utf8').trim(), 'base64');
const origin = 'http://contabilidad.localhost:9080';
const phrase = 'Firma de autorización de la copia ficticia';
const checks = [], pageErrors = [];
assert(actor.email.endsWith('.invalid') && fixture.company_name.startsWith('Origen ficticio UI '));
assert.equal(pin.length, 32);
let browser, page;
const report = message => { checks.push(message); console.log(message); };

async function login() {
  await page.goto(origin + '/contabilidad/');
  await page.getByLabel('Correo electrónico de SAB', { exact: true }).fill(actor.email);
  await page.getByLabel('Contraseña', { exact: true }).fill(actor.password);
  const loginResponse = page.waitForResponse(r => r.url().endsWith('/api/login') && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Entrar', exact: true }).click();
  const authenticated = await loginResponse;
  assert.equal(authenticated.status(), 200);
  const challenge = page.getByLabel('Código de verificación', { exact: true });
  await challenge.waitFor();
  const code = actor.recovery_codes.shift();
  assert(code);
  fs.writeFileSync(authFile, JSON.stringify(actors, null, 2), { mode: 0o600 });
  await challenge.fill(code);
  const confirmed = page.waitForResponse(r => r.url().endsWith('/auth/mfa/verify') && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Verificar y continuar', exact: true }).click();
  const mfa = await confirmed;
  assert.equal(mfa.status(), 200);
  actor.token = (await authenticated.json()).token;
  actor.verification = (await mfa.json()).verification_token;
  fs.writeFileSync(authFile, JSON.stringify(actors, null, 2), { mode: 0o600 });
  await page.getByLabel('Empresa activa', { exact: true }).selectOption(fixture.company_id);
}
async function openOffline() {
  await page.goto(origin + '/contabilidad/abrir-copia');
  await page.getByLabel('Frase local', { exact: true }).fill(phrase);
  await page.getByRole('button', { name: 'Desbloquear copia', exact: true }).click();
}
async function rewriteEncryptedPackage(id) {
  return page.evaluate(async ({ id, phrase }) => {
    const database = await new Promise((resolve, reject) => {
      const opening = indexedDB.open('benahia-accounting-local-v1');
      opening.onsuccess = () => resolve(opening.result);
      opening.onerror = () => reject(opening.error);
    });
    try {
      const get = store => new Promise((resolve, reject) => {
        const request = database.transaction(store).objectStore(store).get(id);
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
      });
      const [row, clock] = await Promise.all([get('workspaces'), get('workspaceClocks')]);
      const encoder = new TextEncoder();
      const base = await crypto.subtle.importKey('raw', encoder.encode(phrase), 'PBKDF2', false, ['deriveKey']);
      const key = await crypto.subtle.deriveKey({ name: 'PBKDF2', salt: row.salt, iterations: 600000, hash: 'SHA-256' },
        base, { name: 'AES-GCM', length: 256 }, false, ['decrypt', 'encrypt']);
      const data = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: row.cipher.iv, additionalData: encoder.encode(id) }, key, row.cipher.data);
      const copy = JSON.parse(new TextDecoder().decode(data));
      copy.company.permissions.push('permiso-ficticio-agregado');
      copy.expires_at = new Date(Date.parse(copy.expires_at) - 60000).toISOString();
      const iv = crypto.getRandomValues(new Uint8Array(12));
      const cipher = await crypto.subtle.encrypt({ name: 'AES-GCM', iv, additionalData: encoder.encode(id) }, key, encoder.encode(JSON.stringify(copy)));
      const decoded = await crypto.subtle.decrypt({ name: 'AES-GCM', iv, additionalData: encoder.encode(id) }, key, cipher);
      await new Promise((resolve, reject) => {
        const tx = database.transaction(['workspaces', 'workspaceClocks'], 'readwrite');
        tx.objectStore('workspaces').put({ ...row, expiresAt: copy.expires_at, cipher: { iv: iv.buffer, data: cipher } });
        tx.objectStore('workspaceClocks').put({ ...clock, grant: btoa(String.fromCharCode(...iv)) });
        tx.oncomplete = resolve;
        tx.onerror = () => reject(tx.error);
      });
      return JSON.parse(new TextDecoder().decode(decoded)).company.permissions.includes('permiso-ficticio-agregado');
    } finally { database.close(); }
  }, { id, phrase });
}

(async () => {
  browser = await chromium.launch({ executablePath: '/opt/google/chrome/chrome', headless: true, args: ['--no-sandbox', '--host-resolver-rules=MAP contabilidad.localhost 127.0.0.1'] });
  const context = await browser.newContext({ viewport: { width: 1500, height: 1050 } });
  const health = await context.request.get('http://127.0.0.1:9080/api/accounting/v1/health', { headers: { Host: 'contabilidad.localhost:9080' } });
  assert.equal(health.headers()['x-accounting-isolated-test'], '1');
  page = await context.newPage();
  page.on('pageerror', error => pageErrors.push(error.message));
  await login();
  await page.getByRole('link', { name: 'Preparar trabajo local', exact: true }).click();
  await page.getByLabel('Frase local de cifrado', { exact: true }).fill(phrase);
  await page.getByLabel('Repetir frase local', { exact: true }).fill(phrase);
  const prepared = page.waitForResponse(r => r.url().endsWith('/offline/prepare') && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Preparar copia cifrada', exact: true }).click();
  const response = await prepared;
  assert.equal(response.status(), 200);
  assert.equal(response.headers()['x-accounting-isolated-test'], '1');
  const pkg = (await response.json()).data;
  const publicKey = createPublicKey({ key: { kty: 'OKP', crv: 'Ed25519', x: pin.toString('base64url') }, format: 'jwk' });
  const payload = Buffer.from(pkg.authorization.payload, 'base64');
  assert(verify(null, payload, publicKey, Buffer.from(pkg.authorization.signature, 'base64')));
  const scope = JSON.parse(payload);
  assert.equal(scope.origin, origin);
  assert.equal(scope.challenge, response.request().postDataJSON().authorization_challenge);
  assert.equal(scope.challenge, pkg.authorization.challenge);
  assert.equal(scope.signed_at, pkg.authorization.signed_at);
  assert.equal(scope.company, fixture.company_id);
  assert.equal(scope.device, pkg.device_id);
  assert.equal(scope.expires_at, pkg.expires_at);
  await expect(page.getByRole('heading', { name: 'Copia desbloqueada', exact: true })).toBeVisible();
  report('SAB firma la autorización del usuario, empresa, dispositivo y plazo con la clave fijada en la compilación.');

  await page.waitForFunction(() => !!navigator.serviceWorker.controller);
  await context.setOffline(true);
  await openOffline();
  await expect(page.getByRole('heading', { name: 'Copia desbloqueada', exact: true })).toBeVisible();
  report('Chrome comprueba la firma al reabrir la copia sin red.');

  await page.evaluate(value => localStorage.setItem('accounting.device', value), randomUUID());
  await openOffline();
  await expect(page.getByRole('alert').filter({ hasText: /preparó para otro dispositivo/ })).toBeVisible();
  await page.evaluate(value => localStorage.setItem('accounting.device', value), pkg.device_id);
  report('Una copia válida pide autorización cuando cambia la identidad local del dispositivo.');

  assert(await rewriteEncryptedPackage(pkg.user.id + ':' + pkg.company.id));
  await openOffline();
  await expect(page.getByRole('alert').filter({ hasText: /firma o alcance/ })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Copia desbloqueada', exact: true })).toHaveCount(0);
  assert.deepEqual(pageErrors, []);
  report('Volver a cifrar una copia con permisos y vencimiento modificados no permite usar la autorización original.');
  fs.writeFileSync(root + '/workspace-signature-browser-tests.json', JSON.stringify({ checks, pageErrors, privateClone: true, checkedAt: new Date().toISOString() }, null, 2));
})().catch(async error => {
  if (page && !page.isClosed()) {
    await page.screenshot({ path: root + '/workspace-signature-failure.png', fullPage: true });
    console.error(JSON.stringify({ route: new URL(page.url()).pathname, alerts: await page.getByRole('alert').allTextContents() }));
  }
  console.error(error.stack);
  process.exitCode = 1;
}).finally(async () => { await browser?.close(); });
