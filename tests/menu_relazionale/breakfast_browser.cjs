const assert=require('node:assert/strict');
const fs=require('node:fs');
const {chromium}=require('playwright');
(async()=>{
  const browser=await chromium.launch({executablePath:process.env.GF_MENU_BROWSER});
  try{
    const origin='http://127.0.0.1:38081';
    const ctx=await browser.newContext({serviceWorkers:'block',viewport:{width:360,height:800}});
    await ctx.route('**/*',route=>{
      const url=route.request().url();
      if(new URL(url).origin===origin)return route.continue();
      if(url.endsWith('/bootstrap.bundle.min.js'))return route.fulfill({contentType:'application/javascript',body:fs.readFileSync(require.resolve('bootstrap/dist/js/bootstrap.bundle.min.js'))});
      if(url.endsWith('/bootstrap.min.css'))return route.fulfill({contentType:'text/css',body:fs.readFileSync(require.resolve('bootstrap/dist/css/bootstrap.min.css'))});
      return route.abort();
    });
    await ctx.addCookies([{name:'PHPSESSID',value:'family-a',url:origin}]);
    await ctx.addInitScript(()=>localStorage.setItem('gestioneFamiglia.menuWeekStart','2027-02-01'));
    const page=await ctx.newPage();
    await page.goto(origin+'/Gestionale25/menu_cene_config.php?section=colazioni');
    await page.locator('#cfgDays [data-day]').first().waitFor();
    assert.equal(await page.locator('#cfgDays [data-day]').count(),7);
    assert.equal(await page.locator('#cfgCycleFields').isVisible(),false);
    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=document.documentElement.clientWidth),true);
    await page.goto(origin+'/Gestionale25/menu_cene.php');
    await page.locator('.menu-card').first().waitFor();
    const button=page.getByRole('button',{name:'Genera colazioni dal master'});
    assert.equal(await button.isVisible(),false);
    await page.locator('[data-meal-filter="colazione"]').click();
    assert.equal(await button.isVisible(),true);
    page.once('dialog',dialog=>dialog.dismiss());
    await button.click();
    await button.waitFor({state:'visible'});
    await page.waitForFunction(()=>!document.getElementById('generateBreakfastBtn').disabled);
    assert.equal(await page.getByText('Kefir test',{exact:true}).count(),0);
    page.once('dialog',dialog=>dialog.accept());
    await button.click();
    await page.getByText('Kefir test',{exact:true}).waitFor();
    await page.getByText(/Colazioni generate:/).waitFor();
    assert.equal(await page.locator('.menu-card > [data-pasto="colazione"]').count(),7);
    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=document.documentElement.clientWidth),true);
    console.log('OK: master colazioni mobile e generazione con annullamento/conferma da Chromium');
  }finally{await browser.close();}
})().catch(err=>{console.error(err);process.exitCode=1;});
