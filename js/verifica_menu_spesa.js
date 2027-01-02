document.addEventListener('DOMContentLoaded',()=>{
  const root=document.getElementById('verificaMenuContent'),tab=document.getElementById('verificaMenuTab'),picker=document.getElementById('verificaWeekPicker'),gf=window.GFShopping;
  if(!root||!tab||!gf)return;
  const {el,button,iconButton}=gf;
  const mealLabel=t=>({colazione:'Colazione',pranzo:'Pranzo',cena:'Cena'}[t.pasto]||'Cena');
  picker.value=gf.dateToWeek(gf.defaultWeek());
  let seq=0,data=null;
  const week=()=>gf.weekToDate(picker.value);
  const active=()=>tab.classList.contains('active');
  async function load(){
    const n=++seq;const date=week();if(!date)return;
    window.GestioneMenuWeek?.set(date);
    root.replaceChildren(el('p','text-muted','Caricamento verifica…'));
    try{const response=await gf.verified(date);if(n!==seq)return;data=response;render();}
    catch(e){if(n===seq)root.replaceChildren(el('p','alert alert-warning',e.message));}
  }
  function itemLine(item,key=null,legacy=false){
    const row=el('div','d-flex align-items-center gap-2 py-1');
    const chk=el('input','form-check-input flex-shrink-0');chk.type='checkbox';chk.checked=!!Number(item.checked);chk.disabled=!gf.perm.edit;chk.setAttribute('aria-label','Acquistato: '+item.nome);
    chk.onchange=()=>gf.toggle(item,chk.checked).catch(e=>{alert(e.message);chk.checked=!!Number(item.checked);});row.append(chk);
    const info=el('div','flex-grow-1 text-break');
    info.append(el('span',Number(item.checked)?'text-decoration-line-through':'',item.nome+(item.quantita?' ('+item.quantita+')':'')));
    const other=(item.associazioni||[]).filter(a=>a.key!==key&&a.stato==='associato');
    if(other.length)info.append(el('div','small text-info','Condiviso con: '+other.map(a=>a.giorno+' · '+mealLabel(a)+' · '+a.nome_piatto).join('; ')+' · quantità totale'));
    if(legacy)info.append(el('div','small text-warning','Nota storica: da confermare'));
    row.append(info);
    if(gf.perm.edit)row.append(iconButton('Modifica / associa','pencil','btn btn-sm btn-outline-light',()=>gf.open(item,{week:data.week_start,key:legacy?key:null})));
    if(gf.perm.delete)row.append(iconButton('Elimina','trash','btn btn-sm btn-outline-danger',()=>gf.remove(item)));
    return row;
  }
  function section(title,entries,reason){
    if(!entries.length)return;
    const card=el('section','card bg-dark text-white border-secondary mb-3'),body=el('div','card-body');
    body.append(el('h5','card-title',title));
    for(const entry of entries){if(reason)body.append(el('div','text-warning small',entry.motivo+(entry.associazione?' · '+entry.associazione.giorno+' · '+mealLabel(entry.associazione)+' · '+entry.associazione.nome_piatto:'')));body.append(itemLine(reason?entry.item:entry));}
    card.append(body);root.append(card);
  }
  function render(){
    root.replaceChildren(el('p','small text-muted',data.avviso));
    const controls=el('div','d-flex gap-2 mb-3');
    controls.append(button('Aggiorna','btn btn-sm btn-outline-light',load),
      button('Esporta JSON','btn btn-sm btn-outline-light',async()=>{
        // Export the entire list including all association snapshots; only valid selected-week keys are importable.
        const items=data.items.map(i=>({nome:i.nome,quantita:i.quantita,note:i.note,checked:!!Number(i.checked),
          target_keys:i.associazioni.filter(a=>a.week_start===data.week_start&&a.stato==='associato').map(a=>a.key),associazioni:i.associazioni}));
        if(items.some(i=>i.associazioni.some(a=>a.week_start!==data.week_start||a.stato!=='associato'))&&!confirm('Il JSON conserva anche le associazioni storiche; reimportando verranno collegati soltanto i piatti validi della settimana selezionata. Continuare?'))return;
        const text=JSON.stringify({version:2,week_start:data.week_start,items},null,2);
        try{await navigator.clipboard.writeText(text);alert('JSON copiato');}catch(e){alert('Impossibile copiare: '+e.message);}
      }));root.append(controls);
    section('Ingredienti da rivedere',data.da_rivedere,true);
    for(const day of ['Lunedì','Martedì','Mercoledì','Giovedì','Venerdì','Sabato','Domenica']){
      const card=el('section','card bg-dark text-white border-secondary mb-3'),body=el('div','card-body');
      const targets=data.targets.filter(t=>t.giorno===day);
      if(!targets.length)continue;
      body.append(el('h5','card-title',day));
      let currentMeal=null;
      for(const t of targets){
        if(t.pasto!==currentMeal){currentMeal=t.pasto;body.append(el('div','small fw-semibold text-info mt-2',mealLabel(t)+(t.origine==='previsto_master'?' · previsto':'')));}
        const block=el('div','border-top border-secondary py-2');
        const header=el('div','d-flex flex-wrap align-items-center justify-content-between gap-2');
        header.append(el('strong','text-break',t.nome_piatto+(t.tipo==='contorno'?' · contorno':'')));
        if(gf.perm.add)header.append(button('+ Ingrediente','btn btn-sm btn-outline-light',()=>gf.open(null,{week:data.week_start,key:t.key})));
        block.append(header);
        if(t.items.length)block.append(el('div','small text-success','Ingredienti associati'));
        else if(t.tipo!=='altro')block.append(el('div','small text-warning','Nessun ingrediente associato'));
        t.items.forEach(i=>block.append(itemLine(i,t.key)));
        body.append(block);
      }
      card.append(body);root.append(card);
    }
    const historical=data.targets.filter(t=>t.storici.length);
    if(historical.length){
      const card=el('section','card bg-dark text-white border-warning mb-3'),body=el('div','card-body');
      body.append(el('h5','card-title','Suggerimenti dalle note (non associati)'));
      body.append(el('p','small text-muted','Questi riferimenti non risultano collegati ai piatti. Conferma solo gli abbinamenti corretti.'));
      for(const t of historical){
        body.append(el('div','fw-semibold text-warning border-top border-secondary mt-2 pt-2',t.giorno+' · '+mealLabel(t)+' · '+t.nome_piatto));
        t.storici.forEach(i=>body.append(itemLine(i,t.key,true)));
      }
      card.append(body);root.append(card);
    }
    section('Acquisti generici / senza associazioni',data.generici,false);
    section('Prodotti di altre settimane',data.altre_settimane,false);
  }
  function change(step){const date=window.GestioneMenuWeek.shift(week(),step);if(!date)return;picker.value=gf.dateToWeek(date);load();}
  picker.onchange=load;
  document.getElementById('verificaPrevWeekBtn').onclick=()=>change(-1);
  document.getElementById('verificaNextWeekBtn').onclick=()=>change(1);
  tab.addEventListener('click',()=>{if(window.bootstrap?.Tab)window.bootstrap.Tab.getOrCreateInstance(tab).show();load();});
  document.addEventListener('gf-shopping-changed',()=>{if(active())load();});
});
