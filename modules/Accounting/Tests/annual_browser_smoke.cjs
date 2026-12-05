const {chromium}=require(process.env.ACCOUNTING_PLAYWRIGHT_MODULE || '@playwright/test');
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const root=path.resolve(process.env.ACCOUNTING_RUNTIME_DIR || '.accounting-isolated');
assert.equal(path.basename(root),'.accounting-isolated');
if(!process.env.ACCOUNTING_FIXTURE_LOCKED){const job=require('node:child_process').spawnSync('flock',[root+'/fixture.lock',process.execPath,__filename],{stdio:'inherit',env:{...process.env,ACCOUNTING_FIXTURE_LOCKED:'1'}});process.exit(job.status??1);}
const actors=JSON.parse(fs.readFileSync(root+'/clone-access.json')),fixture=JSON.parse(fs.readFileSync(root+'/annual-ui-fixture.json'));
assert(fixture.company_name.startsWith('Cierre anual ficticio UI '));
const origin='http://contabilidad.localhost:9080',base='/api/accounting/v1/companies/'+fixture.company_id;
let browser,primary,secondary;const errors=[],checks=[];
async function login(context,actor){
 const page=await context.newPage();page.on('pageerror',e=>errors.push(e.message));
 await page.goto(origin+'/contabilidad/');await page.getByLabel('Correo electrónico de SAB').fill(actor.email);await page.getByLabel('Contraseña',{exact:true}).fill(actor.password);
 const auth=page.waitForResponse(r=>r.url().endsWith('/api/login')&&r.request().method()==='POST');await page.getByRole('button',{name:'Entrar',exact:true}).click();actor.token=(await(await auth).json()).token;
 await page.getByLabel('Código de verificación',{exact:true}).waitFor();const code=actor.recovery_codes.shift();assert(code);fs.writeFileSync(root+'/clone-access.json',JSON.stringify(actors,null,2));
 await page.getByLabel('Código de verificación',{exact:true}).fill(code);const verified=page.waitForResponse(r=>r.url().endsWith('/auth/mfa/verify')&&r.request().method()==='POST');await page.getByRole('button',{name:'Verificar y continuar'}).click();actor.verification=(await(await verified).json()).verification_token;fs.writeFileSync(root+'/clone-access.json',JSON.stringify(actors,null,2));
 await page.getByLabel('Empresa activa',{exact:true}).selectOption(fixture.company_id);await page.getByRole('heading',{name:'Tu contabilidad, en orden'}).waitFor();
 await page.evaluate(year=>{history.pushState({},'','/contabilidad/cierres/anual?ejercicio='+year);dispatchEvent(new PopStateEvent('popstate'));},fixture.year);
 await page.getByRole('heading',{name:'Cierre anual',exact:true}).waitFor();await page.getByRole('heading',{name:'Ejercicio '+fixture.year,exact:true}).waitFor();return page;
}
const phases=p=>p.locator('section.annual-phase');
async function refresh(page){const done=page.waitForResponse(r=>r.url().includes('/years/'+fixture.year+'/closing')&&r.request().method()==='GET');await page.getByRole('button',{name:'Actualizar conjunto',exact:true}).click();assert.equal((await done).status(),200);await page.waitForFunction(()=>{const button=document.querySelector('.annual-toolbar button');return button && !button.disabled;});}
async function prepareModal(page,reasonLabel,reason,submit){const modal=page.getByRole('dialog');await modal.getByLabel(reasonLabel,{exact:true}).fill(reason);await modal.getByRole('checkbox').check();await modal.getByRole('button',{name:submit,exact:true}).click();await modal.waitFor({state:'hidden'});}
async function submitAll(page){for(let i=0;i<3;i++){await phases(page).nth(i).getByRole('button',{name:'Enviar a revisión',exact:true}).click();await phases(page).nth(i).getByText('Por revisar',{exact:true}).waitFor();}}
async function approveAll(page){for(let i=0;i<3;i++){await phases(page).nth(i).getByRole('button',{name:'Aprobar versión',exact:true}).click();await prepareModal(page,'Motivo de la aprobación','Revisión independiente del comprobante anual y de sus soportes ficticios.','Aprobar comprobante controlado');await phases(page).nth(i).getByText('Aprobado',{exact:true}).waitFor();}}
(async()=>{
 browser=await chromium.launch({executablePath:'/opt/google/chrome/chrome',headless:true,args:['--no-sandbox','--host-resolver-rules=MAP contabilidad.localhost 127.0.0.1']});
 const first=await browser.newContext({viewport:{width:1600,height:1050},serviceWorkers:'block',acceptDownloads:true}),second=await browser.newContext({viewport:{width:1600,height:1050},serviceWorkers:'block'});
 const probe=await first.request.get('http://127.0.0.1:9080/api/accounting/v1/health',{headers:{Host:'contabilidad.localhost:9080',Accept:'application/json'}});assert.equal(probe.headers()['x-accounting-isolated-test'],'1');
 primary=await login(first,actors.revisor);
 const start = primary.getByRole('button',{name:'Preparar conjunto anual',exact:true});
 await start.waitFor();
 assert.equal(await start.isDisabled(),true);
 await primary.getByRole('button',{name:'Adjuntar soporte',exact:true}).click();
 await primary.getByLabel('Archivo del soporte',{exact:true}).setInputFiles({
   name:'diciembre.txt', mimeType:'text/plain', buffer:Buffer.from('Papel ficticio de diciembre. Saldo conciliado: 750,00 VES.'),
 });
 await primary.getByLabel('Descripción del soporte',{exact:true}).fill('Papel de diciembre');
 await primary.getByLabel('Motivo y relación con el registro',{exact:true}).fill('Conciliación ficticia del extracto de diciembre.');
 const upload = primary.waitForResponse(r=>r.url().includes('/evidence/period/')&&r.url().endsWith('/attachments')&&r.request().method()==='POST');
 await primary.getByRole('button',{name:'Conservar soporte en SAB',exact:true}).click();
 const savedPaper = await upload;
 assert.equal(savedPaper.status(),200);
 const paper = (await savedPaper.json()).data.attachment;
 await primary.waitForFunction(()=>Array.from(document.querySelectorAll('button')).some(b=>b.textContent.trim()==='Preparar conjunto anual' && !b.disabled));
 checks.push('Diciembre bloquea el cierre anual hasta adjuntar su papel de trabajo');
 assert.equal(await phases(primary).count(),3);await primary.locator('.annual-summary').getByText('750,00',{exact:true}).first().waitFor();
 await primary.screenshot({path:root+'/annual-desktop.png',fullPage:true});checks.push('propuesta anual en PWA con resultado independiente de 750 VES y tres comprobantes controlados');
 await primary.getByRole('button',{name:'Preparar conjunto anual',exact:true}).click();const modal=primary.getByRole('dialog',{name:'Preparar conjunto anual',exact:true});assert.equal(await modal.getByRole('button',{name:'Preparar conjunto anual',exact:true}).isDisabled(),true);
 for(const label of ['Conciliación anual con SAB y otros orígenes','Conciliación de cajas y bancos al cierre','Revisión fiscal y soportes del ejercicio'])await modal.getByLabel(label,{exact:true}).fill('Papel anual ficticio revisado, conciliado y con sus soportes identificados.');
 await modal.getByLabel(/Comprobantes manuales para revisar su soporte fiscal/).fill('Las operaciones ficticias cuentan con sus soportes y clasificación revisados.');
 const preparedResponse=primary.waitForResponse(r=>r.url().endsWith('/closing/prepare')&&r.request().method()==='POST');await prepareModal(primary,'Motivo del cierre anual','Cierre anual ficticio preparado desde la interfaz con revisión documentada.','Preparar conjunto anual');
 const prepared=(await(await preparedResponse).json()).data;assert.equal(prepared.status,'prepared');assert.equal(prepared.basis.review.cash_bank_workpaper.items[0].sha256,paper.sha256);assert.equal(prepared.prepared_by,actors.revisor.id);
 checks.push('la preparación exige documentación y crea borradores sin mover los saldos');
 await submitAll(primary);assert.equal(await primary.getByRole('button',{name:'Aprobar versión',exact:true}).count(),0);assert.equal(await primary.getByText('Otro contador autorizado debe aprobar este comprobante.',{exact:true}).count(),3);
 checks.push('el preparador envía las fases a revisión y no puede aprobarlas con política separada');
 secondary=await login(second,actors.autor);await approveAll(secondary);await refresh(primary);
 assert.equal(await primary.getByRole('button',{name:'Contabilizar cierre anual',exact:true}).isEnabled(),true);
 checks.push('otro usuario aprueba desde la interfaz la versión de cada comprobante del conjunto');
 await phases(primary).nth(2).getByRole('link',{name:'Ver comprobante',exact:true}).click();await primary.getByRole('heading',{name:'Datos del comprobante',exact:true}).waitFor();
 assert.equal(await primary.getByRole('link',{name:'Editar borrador',exact:true}).count(),0);assert.equal(await primary.getByRole('button',{name:'Contabilizar',exact:true}).count(),0);assert.equal(await primary.getByRole('button',{name:'Preparar reverso',exact:true}).count(),0);
 await primary.evaluate(id=>{history.pushState({},'','/contabilidad/comprobantes/'+id+'/editar');dispatchEvent(new PopStateEvent('popstate'));},prepared.entries.opening.id);await primary.waitForURL('**/cierres/anual?conjunto=*');await primary.getByRole('heading',{name:'Ejercicio '+fixture.year,exact:true}).waitFor();
 checks.push('la apertura del ejercicio siguiente conserva el enlace al conjunto y bloquea edición, reverso y contabilización individual');
 let writes=0,posted;
 await primary.route('**/year-closings/*/post',async route=>{writes++;const response=await route.fetch();assert.equal(response.status(),200);posted=(await response.json()).data;await route.abort('connectionfailed');});
 await primary.getByRole('button',{name:'Contabilizar cierre anual',exact:true}).click();const final=primary.getByRole('dialog',{name:'Contabilizar cierre anual',exact:true});await final.getByRole('checkbox').check();await final.getByRole('button',{name:'Contabilizar cierre anual',exact:true}).click();
 await primary.getByText('Hay un envío anual sin confirmar',{exact:true}).waitFor();await final.getByRole('button',{name:'Volver al conjunto',exact:true}).click();await primary.unroute('**/year-closings/*/post');await primary.getByRole('button',{name:'Consultar resultado anual',exact:true}).click();
 await primary.getByRole('button',{name:'Preparar reapertura anual',exact:true}).waitFor();assert.equal(writes,1);assert.equal(posted.status,'posted');assert.equal(posted.posted_snapshot.closing_balances_zero,true);
 checks.push('un cierre anual confirmado con respuesta perdida se recupera por recibo sin repetir sus efectos');
 const downloadEvent=primary.waitForEvent('download');await primary.getByRole('button',{name:'Descargar revisión del conjunto',exact:true}).click();const download=await downloadEvent;const exported=JSON.parse(fs.readFileSync(await download.path(),'utf8'));
 assert.equal(exported.posted_snapshot_sha256,posted.posted_snapshot_sha256);assert.equal(exported.proposal.result,'750.00000000');assert.equal(exported.posted_snapshot.fiscal_year.status,'closed');
 checks.push('la descarga conserva el resultado, la versión del ejercicio y la huella del cierre');
 async function request(endpoint,body,actor=actors.revisor,headers={},expected=200){const options={method:body===undefined?'GET':'POST',data:body,headers:{Accept:'application/json',Authorization:'Bearer '+actor.token,'X-Accounting-Verification':actor.verification,...headers}};let r=await first.request.fetch(origin+endpoint,options);if(r.status()===429 && body===undefined){const seconds=Number(r.headers()['retry-after']);assert(Number.isFinite(seconds)&&seconds<=60);await new Promise(resolve=>setTimeout(resolve,(seconds+.1)*1000));r=await first.request.fetch(origin+endpoint,options);}assert.equal(r.headers()['x-accounting-isolated-test'],'1');assert.equal(r.status(),expected);return r.json();}
 const nextUrl=base+'/reports/balance-sheet?from='+(fixture.year+1)+'-01-01&to='+(fixture.year+1)+'-01-31';const balance=(await request(nextUrl)).data;assert.equal(balance.totals.assets,'750.00');assert.equal(balance.totals.equity,'750.00');assert.equal(balance.totals.difference,'0.00');assert(balance.basis_note);
 checks.push('la situación financiera del siguiente ejercicio conserva 750 VES sin duplicar el traslado');
 const accounts=(await request(base+'/catalogs/accounts',undefined,actors.autor)).data;let entry=(await request(base+'/entries',{accounting_date:(fixture.year+1)+'-01-15',concept:'Ingreso nuevo ficticio posterior al cierre anual',lines:[{account_id:accounts.find(a=>a.code==='1.1.02').id,debit:'25.00',credit:'0'},{account_id:accounts.find(a=>a.code==='4.1').id,debit:'0',credit:'25.00'}]},actors.autor,{'Idempotency-Key':require('node:crypto').randomUUID()})).data;
 entry=(await request(base+'/entries/'+entry.id+'/submit',{},actors.autor,{'If-Match':String(entry.version)})).data;entry=(await request(base+'/entries/'+entry.id+'/approve',{comment:'Revisión independiente del ingreso ficticio del siguiente ejercicio.'},actors.revisor,{'If-Match':String(entry.version)})).data;await request(base+'/entries/'+entry.id+'/post',{},actors.revisor,{'If-Match':String(entry.version),'Idempotency-Key':require('node:crypto').randomUUID()});
 await primary.getByRole('button',{name:'Preparar reapertura anual',exact:true}).click();await primary.getByRole('dialog').locator('.affected-periods li').first().waitFor();assert.equal(await primary.getByRole('dialog').locator('.affected-periods li').count(),12);await prepareModal(primary,'Motivo de la reapertura anual','Reapertura anual ficticia para corregir el papel de trabajo del ejercicio anterior.','Preparar reapertura anual');
 const beforeReverse=(await request(nextUrl)).data;assert.equal(beforeReverse.totals.assets,'775.00');assert.equal(beforeReverse.totals.equity,'750.00');assert.equal(beforeReverse.totals.unclosed_result,'25.00');
 checks.push('preparar la reapertura presenta doce períodos y deja intactos los saldos hasta su confirmación');
 await submitAll(primary);await refresh(secondary);await approveAll(secondary);await refresh(primary);assert.equal(await primary.getByRole('button',{name:'Confirmar reapertura anual',exact:true}).isEnabled(),true);
 const reopening=(await request(base+'/year-closings/'+posted.id)).data;const opening=reopening.reopening_review.entries.opening;
 assert.equal((await request(base+'/entries/'+opening.id+'/post',{},actors.revisor,{'If-Match':String(opening.version),'Idempotency-Key':require('node:crypto').randomUUID()},409)).code,'YEAR_CLOSING_BATCH_REQUIRED');
 checks.push('los reversos requieren otra aprobación independiente y tampoco pueden contabilizarse por separado');
 await primary.getByRole('button',{name:'Confirmar reapertura anual',exact:true}).click();const reopenDialog=primary.getByRole('dialog',{name:'Confirmar reapertura anual',exact:true});assert.equal(await reopenDialog.getByRole('button',{name:'Confirmar reapertura anual',exact:true}).isDisabled(),true);assert.equal(await reopenDialog.locator('.affected-periods li').count(),12);await reopenDialog.getByRole('checkbox').check();await reopenDialog.getByRole('button',{name:'Confirmar reapertura anual',exact:true}).click();await reopenDialog.waitFor({state:'hidden'});
 await primary.getByRole('heading',{name:'Reversos confirmados de la reapertura',exact:true}).waitFor();assert.equal(await primary.getByRole('link',{name:'Ver reverso',exact:true}).count(),3);const reopened=(await request(base+'/year-closings/'+posted.id)).data;assert.equal(reopened.status,'reopened');assert.equal(reopened.posted_snapshot_sha256,posted.posted_snapshot_sha256);
 const after=(await request(nextUrl)).data;assert.equal(after.totals.assets,'775.00');assert.equal(after.totals.equity,'0.00');assert.equal(after.totals.unclosed_result,'775.00');assert.equal(after.totals.difference,'0.00');const income=(await request(base+'/reports/income-statement?from='+(fixture.year+1)+'-01-01&to='+(fixture.year+1)+'-12-31')).data;assert.equal(income.totals.result,'25.00');
 checks.push('la reapertura conjunta conserva los originales y su huella, y respeta la actividad nueva del ejercicio siguiente');
 await first.setOffline(true);await primary.getByText('La preparación, revisión, contabilización y reapertura del cierre anual requieren conexión con SAB.',{exact:false}).waitFor();assert.equal(await primary.getByRole('button',{name:'Contabilizar cierre anual',exact:true}).count(),0);assert.equal(await primary.getByRole('button',{name:'Confirmar reapertura anual',exact:true}).count(),0);
 checks.push('las acciones anuales definitivas se ocultan sin conexión y no se preparan para envío automático');
 await first.setOffline(false);await primary.getByRole('heading',{name:'Reversos confirmados de la reapertura',exact:true}).waitFor();await primary.setViewportSize({width:390,height:844});await primary.waitForFunction(()=>{const sidebar=document.querySelector('.sidebar');return !sidebar || sidebar.getBoundingClientRect().right<=1;});assert.equal(await primary.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);await primary.screenshot({path:root+'/annual-mobile.png',fullPage:true});
 checks.push('el conjunto anual y sus reversos se consultan en móvil sin desbordar la página');
 assert.deepEqual(errors,[]);const result={passed:checks.length,checks,pageErrors:errors};fs.writeFileSync(root+'/annual-browser-tests.json',JSON.stringify(result,null,2));console.log(JSON.stringify(result));await browser.close();
})().catch(async e=>{if(primary)await primary.screenshot({path:root+'/annual-browser-failure.png',fullPage:true});console.error(e.message);if(browser)await browser.close();process.exit(1);});
