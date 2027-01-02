const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const crypto=require('node:crypto');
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
  await page.setViewportSize({width:390,height:640});
  await page.goto(origin+'/Gestionale25/index.php');
  await page.locator('#homeAgenda').waitFor();
  await page.locator('#homeDinner').waitFor();
  const homeLayout=await page.locator('.home-dashboard-grid').evaluate(e=>{
    const a=e.children[0].getBoundingClientRect(),b=e.children[1].getBoundingClientRect();
    return {sideBySide:Math.abs(a.top-b.top)<2&&b.left>a.right,overflow:e.scrollWidth>e.clientWidth+1};
  });
  assert.equal(homeLayout.sideBySide,true);assert.equal(homeLayout.overflow,false);
  await page.getByRole('link',{name:'Lista spesa',exact:false}).filter({visible:true}).last().waitFor();
  await page.getByRole('button',{name:'Altre funzioni'}).click();
  await page.locator('#altroModal').getByRole('link',{name:'Movimenti bancari',exact:true}).filter({visible:true}).waitFor();
  await page.goto(origin+'/Gestionale25/lista_spesa.php');
  for(const name of ['menu_week_shared.js','lista_spesa.js','verifica_menu_spesa.js']){
   const expected=crypto.createHash('sha256').update(fs.readFileSync(path.resolve(__dirname,'../../js',name))).digest('hex');
   assert.equal(await page.locator('script[src^="js/'+name+'?v="]').getAttribute('src'),'js/'+name+'?v='+expected);
  }
  await page.getByRole('tab',{name:'Verifica menù',exact:true}).click();
  await page.locator('#verificaMenuContent').getByRole('button',{name:'+ Ingrediente',exact:true}).first().click();
  await page.locator('#spesaAssociationChoices input:checked').first().waitFor();
  await page.locator('#listaForm [name=nome]').fill('Browser PR4');
  await page.locator('#listaForm [name=quantita]').fill('2');
  const save=page.locator('#listaForm').getByRole('button',{name:'Salva',exact:true});
  await save.waitFor();
  // Bootstrap scrollable dialog keeps the footer on-screen on a small phone.
  const layout=await page.locator('#listaForm').evaluate(form=>{
    const body=form.querySelector('.modal-body'),footer=form.querySelector('.modal-footer'),rect=footer.getBoundingClientRect();
    return {top:rect.top,bottom:rect.bottom,viewport:innerHeight,overflow:getComputedStyle(body).overflowY};
  });
  assert.equal(layout.overflow,'auto');assert.ok(layout.top>=0&&layout.bottom<=layout.viewport+1,JSON.stringify(layout));
  await save.click();
  await page.locator('#listaModal').waitFor({state:'hidden'});
  await page.locator('#verificaMenuContent').getByText('Browser PR4 (2)',{exact:true}).waitFor();
  const chk=page.locator('#verificaMenuContent').getByRole('checkbox',{name:'Acquistato: Browser PR4'});
  await Promise.all([page.waitForResponse(r=>r.url().endsWith('/ajax/update_lista_spesa.php')&&r.ok()),chk.check()]);
  await page.locator('#listaSpesaTab').click();
  const row=page.locator('#listaSpesaList > div').filter({hasText:'Browser PR4'});
  await row.getByRole('button',{name:'Modifica',exact:true}).locator('i.bi-pencil').waitFor({state:'attached'});
  await row.getByRole('button',{name:'Elimina',exact:true}).locator('i.bi-trash').waitFor({state:'attached'});
  assert.equal(await row.getByRole('button',{name:'Elimina',exact:true}).innerText(),'');
  const data=await page.evaluate(()=>fetch('ajax/get_lista_spesa.php').then(r=>r.json()));
  const item=data.items.find(i=>i.nome==='Browser PR4');assert.ok(item.associazioni.length===1);assert.equal(Number(item.checked),1);
  const assoc=item.associazioni[0];
  const badge=row.locator('.badge.bg-info');
  assert.equal(await badge.innerText(),assoc.giorno+' · Cena · '+assoc.nome_piatto);
  assert.equal(await badge.evaluate(e=>getComputedStyle(e).whiteSpace),'normal');
  assert.ok(await row.evaluate(e=>e.scrollWidth<=e.clientWidth+1),'La riga non deve causare overflow orizzontale');
  await row.getByRole('button',{name:'Modifica',exact:true}).click();
  await page.locator('#spesaAssociationChoices input:checked').first().waitFor();
  await page.locator('#listaForm').getByRole('button',{name:'Salva',exact:true}).click();
  await page.locator('#listaModal').waitFor({state:'hidden'});
  page.once('dialog',d=>d.accept());await row.getByRole('button',{name:'Elimina',exact:true}).click();
  await row.waitFor({state:'detached'});
  const target=await page.evaluate(()=>fetch('ajax/spesa_verifica.php?week_start=2026-09-14').then(r=>r.json()).then(d=>d.targets.find(t=>t.tipo==='principale')));
  await page.getByRole('button',{name:'Importa',exact:true}).click();
  await page.locator('#importForm textarea').fill(JSON.stringify({version:2,week_start:'2026-09-14',items:[{nome:'Import PR4',quantita:'3',target_keys:[target.key]}]}));
  page.once('dialog',d=>d.accept());
  await page.locator('#importForm').getByRole('button',{name:'Importa',exact:true}).click();
  await page.locator('#importModal').waitFor({state:'hidden'});
  const imported=page.locator('#listaSpesaList > div').filter({hasText:'Import PR4'});
  await imported.waitFor();
  const after=await page.evaluate(()=>fetch('ajax/get_lista_spesa.php').then(r=>r.json()));
  assert.equal(after.items.find(i=>i.nome==='Import PR4').associazioni[0].key,target.key);
  page.once('dialog',d=>d.accept());await imported.getByRole('button',{name:'Elimina',exact:true}).click();await imported.waitFor({state:'detached'});
  console.log('OK: lista spesa e verifica Chromium, inserimento per piatto, spunta, import JSON v2 e rimozione');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
