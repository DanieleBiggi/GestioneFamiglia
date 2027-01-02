document.addEventListener('DOMContentLoaded', () => {
  const grid = document.getElementById('menuGrid');
  const editForm = document.getElementById('editMenuForm');
  const importForm = document.getElementById('importMenuForm');
  const weekInfo = document.getElementById('weekInfo');
  const weekPicker = document.getElementById('weekPicker');
  const prevWeekBtn = document.getElementById('prevWeekBtn');
  const nextWeekBtn = document.getElementById('nextWeekBtn');
  const exportMenuBtn = document.getElementById('exportMenuBtn');
  const weeks = window.GestioneMenuWeek;
  let lastPayload = null;
  let mealFilter='cena';
  const mealLabels={cena:'Cena',pranzo:'Pranzo',colazione:'Colazione'};
  const filters=Array.from(document.querySelectorAll('[data-meal-filter]'));
  const breakfastActions=document.getElementById('breakfastActions');
  const breakfastButton=document.getElementById('generateBreakfastBtn');
  const breakfastStatus=document.getElementById('breakfastStatus');
  let loadSequence = 0;
  let breakfastBusy=false;
  let pickers = [];
  const dishText = editForm?.querySelector('[name="piatto"]');
  function setupPickers(item) {
    const [main,...sides]=(item.piatto||'').split('\n');
    const types=['principale','contorno'];
    const refs=item.collegamenti||[];
    const norm=s=>s.trim().toLocaleLowerCase('it-IT').replace(/\s+/g,' ');
    const tokens=(item.piatto||'').split(/\r?\n|\s*\+\s*|\s*;\s*/).map(norm).filter(Boolean);
    const complete=refs.length===tokens.length&&refs.every((r,i)=>norm(r.nome)===tokens[i])&&refs.every(r=>types.includes(r.tipo));
    const values=complete?types.map(t=>refs.filter(r=>r.tipo===t).map(r=>r.nome).join(' + ')):[main,sides.join('\n')];
    pickers=['weekMainPicker','weekSidePicker'].map((id,i)=>MenuDishPicker(document.getElementById(id),{
      text:values[i], catalog:lastPayload.catalogo||[],
      links:(item.collegamenti||[]).filter(l=>l.tipo===types[i]),
      onChange:text=>{values[i]=text;dishText.value=values[1]?values.join('\n'):values[0];}
    }));
  }

  function render(items) {
    if (!grid) return;
    grid.replaceChildren();
    const groups=new Map();
    for(const item of items){
      if(mealFilter!=='tutti'&&item.pasto!==mealFilter)continue;
      if(!groups.has(item.giorno))groups.set(item.giorno,[]);
      groups.get(item.giorno).push(item);
    }
    for(const [day,meals] of groups){
      const card=document.createElement('div');
      card.className='menu-card d-flex flex-column';
      card.dataset.giorno=day;
      const title=document.createElement('div');
      title.className='fw-semibold text-uppercase small mb-2';
      title.textContent=day+' '+Number(meals[0].data.slice(8,10));
      card.append(title);
      for(const item of meals){
        const section=document.createElement('div');
        section.className='d-flex flex-column gap-1'+(mealFilter==='tutti'?' border-top pt-2 mt-1':'');
        section.dataset.pasto=item.pasto;
        const row=document.createElement('div');
        row.className='d-flex align-items-start justify-content-between gap-2';
        const content=document.createElement('div');content.className='flex-grow-1 text-break';
        if(mealFilter==='tutti'){
          const label=document.createElement('div');label.className='small fw-semibold text-info';label.textContent=mealLabels[item.pasto];content.append(label);
        }
        const dish=document.createElement('div');dish.className='small'+(!item.piatto?' text-muted':'');
        dish.style.whiteSpace='pre-line';dish.textContent=item.piatto||'Non pianificato';content.append(dish);row.append(content);
        if(MENU_CENE_CAN_EDIT){
          const editBtn=document.createElement('button');editBtn.type='button';
          editBtn.className='btn btn-sm btn-outline-light px-3 py-2 edit-day-btn flex-shrink-0';
          editBtn.dataset.giorno=item.giorno;editBtn.dataset.pasto=item.pasto;
          editBtn.setAttribute('aria-label',(item.piatto?'Modifica ':'Aggiungi ')+mealLabels[item.pasto]+' '+day);
          editBtn.innerHTML=item.piatto?'<i class="bi bi-pencil"></i>':'<i class="bi bi-plus-lg"></i>';
          row.append(editBtn);
        }
        section.append(row);
        if(item.note?.trim()){
          const note=document.createElement('div');note.className='small text-break border-top pt-1';note.style.whiteSpace='pre-wrap';
          const label=document.createElement('span');label.className='fw-semibold';label.textContent='Nota: ';
          note.append(label,document.createTextNode(item.note));section.append(note);
        }
        for(const [entries,label,style] of [[item.turni,'Turni (18-22)','text-warning'],[item.eventi,'Eventi (18-22)','text-info']]){
          if(!entries?.length)continue;
          const block=document.createElement('div');block.className='small';
          const heading=document.createElement('div');heading.className=style+' fw-semibold';heading.textContent=label;block.append(heading);
          for(const entry of entries){
            const entryRow=document.createElement('div');
            entryRow.textContent=formatTimeRange(entry.ora_inizio||entry.ora_evento,entry.ora_fine)+' - '+(entry.descrizione||entry.titolo);
            block.append(entryRow);
          }
          section.append(block);
        }
        card.append(section);
      }
      grid.append(card);
    }
  }

  async function refreshMenu() {
    const sequence = ++loadSequence;
    const weekStart = getSelectedWeekStart();
    weeks.set(weekStart);
    if (weekPicker) weekPicker.value = weeks.dateToWeek(weekStart);
    lastPayload = null;
    if(breakfastButton)breakfastButton.disabled=true;
    if(breakfastStatus)breakfastStatus.textContent='';
    if (grid) grid.textContent = 'Caricamento menù…';
    const url = new URL('ajax/get_menu_cene.php', window.location.href);
    url.searchParams.set('week_start', weekStart);
    url.searchParams.set('pasti','tutti');
    try {
      const response = await fetch(url);
      const res = await response.json();
      if (sequence !== loadSequence) return;
      if (!response.ok || !res.success) throw new Error(res.error || 'Caricamento non riuscito');
      if (res.week?.start !== weekStart) throw new Error('Il server ha restituito una settimana diversa da quella richiesta');
      lastPayload = res;
      if(breakfastButton&&!breakfastBusy)breakfastButton.disabled=false;
      render(res.items);
      updateWeekInfo(res.week);
    } catch (error) {
      if (sequence !== loadSequence) return;
      if (grid) grid.textContent = 'Impossibile caricare il menù: ' + error.message;
    }
  }

  function updateWeekInfo(week) {
    if (!week) return;
    const start=new Date(week.start),end=new Date(week.end);
    const full=new Intl.DateTimeFormat('it-IT',{day:'numeric',month:'long',year:'numeric',timeZone:'UTC'});
    const sameMonth=start.getUTCFullYear()===end.getUTCFullYear()&&start.getUTCMonth()===end.getUTCMonth();
    if(weekInfo)weekInfo.textContent=(sameMonth?start.getUTCDate():full.format(start))+' – '+full.format(end);
    if (weekPicker) weekPicker.value = weeks.dateToWeek(week.start);
    weeks.set(week.start);
  }

  function formatTimeRange(start, end) {
    const display = [];
    if (start) display.push(start.slice(0,5));
    if (end) display.push(end.slice(0,5));
    return display.length ? display.join(' - ') : 'Orario non indicato';
  }

  function getSelectedWeekStart() {
    return weeks.weekToDate(weekPicker?.value) || weeks.get();
  }

  async function exportMenu() {
    if (!lastPayload?.items?.length) { alert('Nessun menù disponibile da esportare'); return; }
    try {
      const weekStart = lastPayload.week?.start || getSelectedWeekStart();
      const response = await fetch('ajax/export_menu_spesa.php?week_start=' + encodeURIComponent(weekStart)+'&pasti=tutti');
      const data = await response.json();
      if (!response.ok || !data.success) throw new Error(data.error || 'Esportazione non riuscita');
      const rows = data.menu.filter(item => (item.piatto || '').trim() !== '').map(item =>
        item.piatto.replace(/\n+/g, ' ').trim() + ' -' + (item.giorno || '').toLocaleLowerCase('it-IT').trim() + ' · '+(item.pasto||'cena')+'-'
      );
      const recipes = (data.ricette || []).filter(r => (r.istruzioni || '').trim()).map(r =>
        '- ' + r.nome + ': ' + r.istruzioni
      );
      const missing = (data.non_associati || []).map(x => x.giorno + ' · '+(x.pasto||'cena')+': ' + x.piatto);
      const output = rows.join('\n') + (recipes.length ? '\n\nPreferenze familiari da rispettare per la lista della spesa:\n' + recipes.join('\n') : '') +
        (missing.length ? '\n\nPiatti senza ricetta configurata (usa ingredienti standard, senza inventare preferenze):\n' + missing.join('\n') : '');
      const targetData=(data.targets||[]).map(t=>({key:t.key,giorno:t.giorno,pasto:t.pasto,piatto:t.nome_piatto,tipo:t.tipo}));
      const suffix=targetData.length?'\n\nPer importare collegamenti relazionali, genera il formato JSON {version:2,week_start,items:[{nome,quantita,note,target_keys:[...] }]}. Non inventare key; usare quelle qui riportate. Quantità totale per ingrediente condiviso.\n'+JSON.stringify({week_start:data.week_start,targets:targetData}):'';
      await navigator.clipboard.writeText(output+suffix);
      if (exportMenuBtn) {
        exportMenuBtn.textContent = 'Copiato!';
        setTimeout(() => { exportMenuBtn.textContent = 'Esporta menù'; }, 1500);
      }
    } catch (err) { alert('Impossibile esportare il menù: ' + err.message); }
  }

  grid?.addEventListener('click', e => {
    const btn = e.target.closest('.edit-day-btn');
    if (btn) {
      const item = lastPayload?.items.find(entry => entry.giorno===btn.dataset.giorno&&entry.pasto===btn.dataset.pasto);
      if (!item) return;
      openEditMenuModal(item, lastPayload.note_configurabili === true,lastPayload.week.start);
      setupPickers(item);
    }
  });

  editForm?.addEventListener('submit', e => {
    e.preventDefault();
    pickers.forEach(p=>p.flush());
    const dirty=pickers.some(p=>p.dirty);
    const selections=dirty?pickers.flatMap((p,i)=>p.items.flatMap((x,ordine)=>x.id_piatto?[{id_piatto:Number(x.id_piatto),tipo:i===0?'principale':'contorno',nome:x.nome,ordine}]:[])):[];

    const fd = new FormData(editForm);
    fd.set('catalogo', JSON.stringify(selections));
    if(dirty)fd.set('catalogo_completo','1');
    fetch('ajax/update_menu_cena.php', { method: 'POST', body: fd }).then(r => r.json()).then(res => {
      if (res.success) {
        bootstrap.Modal.getInstance(document.getElementById('editMenuModal'))?.hide();
        refreshMenu();
      } else alert(res.error || 'Errore durante il salvataggio');
    });
  });

  importForm?.addEventListener('submit', e => {
    e.preventDefault();
    const fd = new FormData(importForm);
    fd.append('week_start', getSelectedWeekStart());
    fetch('ajax/import_menu_cene.php', { method: 'POST', body: fd }).then(r => r.json()).then(res => {
      if (res.success) {
        bootstrap.Modal.getInstance(document.getElementById('importMenuModal'))?.hide();
        importForm.reset();
        refreshMenu();
      } else alert(res.error || 'Errore durante l\'import');
    });
  });

  exportMenuBtn?.addEventListener('click', exportMenu);
  breakfastButton?.addEventListener('click',async()=>{
    if(!lastPayload||breakfastBusy)return;
    const week=lastPayload.week.start;
    const request=async(mode,hash)=>{
      const fd=new FormData();
      fd.set('week_start',week);fd.set('csrf_token',MENU_BREAKFAST_CSRF);fd.set('mode',mode);
      if(hash)fd.set('expected_hash',hash);
      const response=await fetch('ajax/menu_colazioni_genera.php',{method:'POST',body:fd});
      const result=await response.json();
      if(!response.ok||!result.success)throw new Error(result.error||'Generazione non riuscita');
      return result;
    };
    breakfastBusy=true;breakfastButton.disabled=true;
    try{
      const {anteprima:p}=await request('preview');
      if(lastPayload?.week.start!==week)return;
      if(!p.da_salvare){
        breakfastStatus.textContent='Nessuna colazione da generare: master vuoto o colazioni già salvate.';
        return;
      }
      const lines=p.giorni_da_generare.map(i=>i.giorno+': '+i.piatto.replace(/\n/g,' + '));
      const keep=p.giorni_conservati.length?'\n\nConservate: '+p.giorni_conservati.join(', '):'';
      if(!confirm('Generare per la settimana '+week+'?\n\n'+lines.join('\n')+keep))return;
      const result=await request('confirm',p.expected_hash);
      if(lastPayload?.week.start===week){
        await refreshMenu();
        breakfastStatus.textContent='Colazioni generate: '+result.giorni_generati.length;
      }
    }catch(error){if(lastPayload?.week.start===week)breakfastStatus.textContent=error.message;}
    finally{breakfastBusy=false;breakfastButton.disabled=!lastPayload;}
  });
  filters.forEach(btn=>btn.addEventListener('click',()=>{
    mealFilter=btn.dataset.mealFilter;
    if(breakfastActions)breakfastActions.hidden=mealFilter!=='colazione';
    filters.forEach(b=>{
      const active=b===btn;b.classList.toggle('btn-light',active);b.classList.toggle('btn-outline-light',!active);
      b.setAttribute('aria-pressed',String(active));
    });
    if(lastPayload)render(lastPayload.items);
  }));
  weekPicker?.addEventListener('change', refreshMenu);
  function changeWeek(step) {
    if (!weekPicker) return;
    const target = weeks.shift(getSelectedWeekStart(), step);
    if (!target) return;
    weekPicker.value = weeks.dateToWeek(target);
    refreshMenu();
  }
  prevWeekBtn?.addEventListener('click', () => changeWeek(-1));
  nextWeekBtn?.addEventListener('click', () => changeWeek(1));
  // La settimana condivisa prevale sul valore ripristinato dal browser.
  if (weekPicker) weekPicker.value = weeks.dateToWeek(weeks.get());
  refreshMenu();
});

function openEditMenuModal(item, notesEnabled = false,weekStart='') {
  const form = document.getElementById('editMenuForm');
  const modalEl = document.getElementById('editMenuModal');
  if (form && modalEl) {
    form.reset();
    form.querySelector('[name="id"]').value = item?.id || '';
    form.querySelector('[name="revision"]').value = item?.revision || '';
    form.querySelector('[name="giorno"]').value = (item?.giorno||'')+' · '+(item?.pasto||'cena');
    form.querySelector('[name="giorno_slot"]').value=item?.giorno||'';
    form.querySelector('[name="pasto"]').value=item?.pasto||'cena';
    form.querySelector('[name="week_start"]').value=weekStart;
    form.querySelector('[name="piatto"]').value = item?.piatto || '';
    const note = form.querySelector('[name="note"]');
    if (note) {
      note.disabled = !notesEnabled;
      note.value = item?.note || '';
      document.getElementById('weekNoteGroup').hidden = !notesEnabled;
    }
    new bootstrap.Modal(modalEl).show();
  }
}

function openImportMenuModal() {
  const form = document.getElementById('importMenuForm');
  const modalEl = document.getElementById('importMenuModal');
  if (form && modalEl) {
    form.reset();
    new bootstrap.Modal(modalEl).show();
  }
}
