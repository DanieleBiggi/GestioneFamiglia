const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('playwright');

(async () => {
  const browser = await chromium.launch({ executablePath: process.env.GF_MENU_BROWSER });
  try {
    const origin='http://127.0.0.1:38081';
    const context=await browser.newContext({serviceWorkers:'block'});
    await context.route('**/*', route => {
      const url=route.request().url();
      if (new URL(url).origin===origin) return route.continue();
      if (url.endsWith('/bootstrap.bundle.min.js')) return route.fulfill({contentType:'application/javascript',body:fs.readFileSync(require.resolve('bootstrap/dist/js/bootstrap.bundle.min.js'))});
      if (url.endsWith('/bootstrap.min.css')) return route.fulfill({contentType:'text/css',body:fs.readFileSync(require.resolve('bootstrap/dist/css/bootstrap.min.css'))});
      return route.abort();
    });
    await context.addCookies([{name:'PHPSESSID',value:'family-a',url:origin}]);
    const page=await context.newPage();
    await context.addInitScript(() => localStorage.setItem('gestioneFamiglia.menuWeekStart','2026-09-21'));
    const [weekResponse] = await Promise.all([
      page.waitForResponse(r=>r.url().includes('get_menu_cene.php?week_start=2026-09-21') && r.ok()),
      page.goto(origin+'/Gestionale25/menu_cene.php')
    ]);
    assert.equal((await weekResponse.json()).week.start,'2026-09-21');
    const card=page.locator('.menu-card').filter({hasText:'Lunedì'});
    const open=async()=>await Promise.all([
      page.evaluate(()=>new Promise(resolve=>document.getElementById('editMenuModal').addEventListener('shown.bs.modal',()=>resolve(true),{once:true}))),
      card.locator('.edit-day-btn').click()
    ]);
    await open();
    const main=page.locator('#weekMainPicker'), side=page.locator('#weekSidePicker');
    const clear=async picker=>{while(await picker.getByRole('button',{name:/^Rimuovi/}).count()) await picker.getByRole('button',{name:/^Rimuovi/}).first().click();};
    await clear(main);await clear(side);
    const menu=await page.evaluate(()=>fetch('ajax/get_menu_cene.php?week_start=2026-09-21').then(r=>r.json()));
    const id=String(menu.catalogo.find(r=>r.nome==='Pasta').id_piatto);
    await main.getByPlaceholder('Cerca o scrivi un piatto').fill('Pasta');
    await main.getByPlaceholder('Cerca o scrivi un piatto').press('Enter');
    await main.getByPlaceholder('Cerca o scrivi un piatto').fill('Secondo libero');
    await main.getByRole('button',{name:'Usa testo libero: Secondo libero'}).click();
    await side.getByPlaceholder('Cerca o scrivi un piatto').fill('Contorno libero');
    await side.getByRole('button',{name:'Usa testo libero: Contorno libero'}).click();
    assert.match(await page.locator('[name=piatto]').first().inputValue(),/^Pasta \+ Secondo libero(?:\r?\n|$)/);
    const save=async()=>{
      const [response]=await Promise.all([
        page.waitForResponse(r=>r.url().endsWith('/ajax/update_menu_cena.php')),
        page.locator('#editMenuForm').getByRole('button',{name:'Salva',exact:true}).click()
      ]);
      assert.equal((await response.json()).success,true);
      await page.locator('#editMenuModal').waitFor({state:'hidden'});
    };
    await save();
    await card.getByText('Pasta',{exact:false}).waitFor();
    await page.reload();
    await open();
    assert.match(await page.locator('#editMenuForm [name=piatto]').inputValue(),/^Pasta \+ Secondo libero(?:\r?\n|$)/);
    const rowId=await page.locator('#editMenuForm [name=id]').inputValue();
    const week=await page.evaluate(()=>fetch('ajax/get_menu_cene.php?week_start=2026-09-21').then(r=>r.json()));
    const row=week.items.find(r=>String(r.id)===rowId);
    assert.ok(row.collegamenti.some(r=>String(r.id_piatto)===id));
    await clear(main);await clear(side);
    await main.getByPlaceholder('Cerca o scrivi un piatto').fill('Testo libero browser');
    await main.getByRole('button',{name:'Usa testo libero: Testo libero browser'}).click();
    await save();
    const after=await page.evaluate(()=>fetch('ajax/get_menu_cene.php?week_start=2026-09-21').then(r=>r.json()));
    assert.deepEqual(after.items.find(r=>String(r.id)===rowId).collegamenti,[]);
    // Regression: the arrows and week picker agree across ISO year rollover.
    const chooseWeek=async(value,date)=>{
      const [response]=await Promise.all([
        page.waitForResponse(r=>r.url().includes('get_menu_cene.php?week_start='+date)&&r.ok()),
        page.locator('#weekPicker').fill(value)
      ]);
      assert.equal((await response.json()).week.start,date);
      await page.locator('.menu-card').first().waitFor();
      assert.equal(await page.locator('#weekPicker').inputValue(),value);
    };
    const clickWeek=async(button,value,date)=>{
      const [response]=await Promise.all([
        page.waitForResponse(r=>r.url().includes('get_menu_cene.php?week_start='+date)&&r.ok()),
        page.locator(button).click()
      ]);
      assert.equal((await response.json()).week.start,date);
      await page.locator('.menu-card').first().waitFor();
      assert.equal(await page.locator('#weekPicker').inputValue(),value);
      assert.equal(await page.evaluate(()=>localStorage.getItem('gestioneFamiglia.menuWeekStart')),date);
    };
    await chooseWeek('2026-W53','2026-12-28');
    await clickWeek('#nextWeekBtn','2027-W01','2027-01-04');
    await clickWeek('#nextWeekBtn','2027-W02','2027-01-11');
    await clickWeek('#prevWeekBtn','2027-W01','2027-01-04');
    await clickWeek('#prevWeekBtn','2026-W53','2026-12-28');
    await page.setViewportSize({width:360,height:800});
    assert.equal(await page.locator('.menu-card').count(),7);
    assert.equal(await page.locator('[data-meal-filter="cena"]').getAttribute('aria-pressed'),'true');
    assert.equal(await page.getByRole('link',{name:'Lista della spesa',exact:true}).isVisible(),true);
    await page.locator('[data-meal-filter="colazione"]').click();
    assert.equal(await page.locator('.menu-card > [data-pasto="colazione"]').count(),7);
    await open();
    await main.getByPlaceholder('Cerca o scrivi un piatto').fill('Colazione browser');
    await main.getByRole('button',{name:'Usa testo libero: Colazione browser'}).click();
    await save();
    await page.getByText('Colazione browser',{exact:true}).waitFor();
    await page.locator('[data-meal-filter="tutti"]').click();
    assert.equal(await page.locator('.menu-card > [data-pasto]').count(),21);
    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=document.documentElement.clientWidth),true);
    await clickWeek('#nextWeekBtn','2027-W01','2027-01-04');
    assert.equal(await page.locator('[data-meal-filter="tutti"]').getAttribute('aria-pressed'),'true');
    await page.reload();
    await page.locator('.menu-card').first().waitFor();
    assert.equal(await page.locator('[data-meal-filter="cena"]').getAttribute('aria-pressed'),'true');
    console.log('OK: editor Chromium, cambio anno ISO, tre pasti, filtro predefinito e viewport mobile');
  } finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exitCode=1;});
