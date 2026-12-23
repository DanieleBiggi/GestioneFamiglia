const assert=require('node:assert/strict');
const fs=require('node:fs');
const {chromium}=require('playwright');
(async()=>{
 const browser=await chromium.launch({executablePath:process.env.GF_MENU_BROWSER});
 try{
  const origin='http://127.0.0.1:38081',context=await browser.newContext({serviceWorkers:'block'});
  await context.route('**/*',r=>{
   const url=r.request().url();
   if(new URL(url).origin===origin)return r.continue();
   if(url.endsWith('/bootstrap.bundle.min.js'))return r.fulfill({contentType:'application/javascript',body:fs.readFileSync(require.resolve('bootstrap/dist/js/bootstrap.bundle.min.js'))});
   if(url.endsWith('/bootstrap.min.css'))return r.fulfill({contentType:'text/css',body:fs.readFileSync(require.resolve('bootstrap/dist/css/bootstrap.min.css'))});
   return r.abort();
  });
  await context.addCookies([{name:'PHPSESSID',value:'family-a',url:origin}]);
  await context.addInitScript(()=>localStorage.setItem('gestioneFamiglia.menuWeekStart','2026-09-14'));
  const page=await context.newPage();page.on('pageerror',e=>console.error(e.message));
  await page.goto(origin+'/Gestionale25/lista_spesa.php');
  await page.getByRole('button',{name:'Verifica menù',exact:true}).click();
  await page.locator('#verificaMenuContent').getByRole('button',{name:'+ Ingrediente',exact:true}).first().click();
  await page.locator('#spesaAssociationChoices input:checked').first().waitFor();
  await page.locator('#listaForm [name=nome]').fill('Browser PR4');
  await page.locator('#listaForm [name=quantita]').fill('2');
  await page.locator('#listaForm').getByRole('button',{name:'Salva',exact:true}).click();
  await page.locator('#listaModal').waitFor({state:'hidden'});
  await page.locator('#verificaMenuContent').getByText('Browser PR4 (2)',{exact:true}).waitFor();
  const chk=page.locator('#verificaMenuContent').getByRole('checkbox',{name:'Acquistato: Browser PR4'});
  await Promise.all([page.waitForResponse(r=>r.url().endsWith('/ajax/update_lista_spesa.php')&&r.ok()),chk.check()]);
  await page.locator('#listaSpesaTab').click();
  const row=page.locator('#listaSpesaList > div').filter({hasText:'Browser PR4'});
  const data=await page.evaluate(()=>fetch('ajax/get_lista_spesa.php').then(r=>r.json()));
  const item=data.items.find(i=>i.nome==='Browser PR4');assert.ok(item.associazioni.length===1);
  page.once('dialog',d=>d.accept());await row.getByRole('button',{name:'Elimina',exact:true}).click();
  await row.waitFor({state:'detached'});
  console.log('OK: lista spesa e verifica Chromium, inserimento per piatto, spunta e rimozione');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
