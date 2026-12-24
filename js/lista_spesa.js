document.addEventListener('DOMContentLoaded',()=>{
  const list=document.getElementById('listaSpesaList'),form=document.getElementById('listaForm');
  const perm=window.GFShoppingPermissions||{};
  const weekInput=document.getElementById('spesaAssociationWeek'), choices=document.getElementById('spesaAssociationChoices');
  let items=[],selection=new Set(),dirty=false,openItem=null,loaded=null,loadSeq=0,busy=false;
  const el=(tag,cls,text)=>{const n=document.createElement(tag);if(cls)n.className=cls;if(text!==undefined)n.textContent=text;return n;};
  const button=(label,cls,fn)=>{const b=el('button',cls,label);b.type='button';b.onclick=fn;return b;};
  const iconButton=(label,icon,cls,fn)=>{
    const b=button(label,cls+' flex-shrink-0',fn);
    b.title=label;b.setAttribute('aria-label',label);
    const i=el('i','bi bi-'+icon);i.setAttribute('aria-hidden','true');b.replaceChildren(i);
    return b;
  };
  const weekToDate=value=>{
    const [year,week]=(value||'').split('-W').map(Number);
    if(!year||!week||week<1||week>53)return null;
    const d=new Date(Date.UTC(year,0,4));d.setUTCDate(d.getUTCDate()-((d.getUTCDay()+6)%7)+(week-1)*7);
    return d.toISOString().slice(0,10);
  };
  const dateToWeek=value=>{
    const d=new Date(value+'T12:00:00Z');d.setUTCDate(d.getUTCDate()+4-(d.getUTCDay()||7));
    return d.getUTCFullYear()+'-W'+String(Math.ceil(((d-new Date(Date.UTC(d.getUTCFullYear(),0,1)))/86400000+1)/7)).padStart(2,'0');
  };
  const defaultWeek=()=>window.GestioneMenuWeek?.get()||new Date().toISOString().slice(0,10);
  const selectedWeek=()=>weekToDate(weekInput?.value)||weekToDate(dateToWeek(defaultWeek()));
  async function json(url,options){
    const r=await fetch(url,options),data=await r.json();if(!r.ok||!data.success)throw Error(data.error||'Errore');return data;
  }
  async function post(url,body){return json(url,{method:'POST',body});}
  async function verified(week){return json('ajax/spesa_verifica.php?week_start='+encodeURIComponent(week));}
  async function savePlan(body,confirmImport=false){
    const request=async payload=>{
      const fd=new FormData();fd.set('csrf_token',perm.csrf);fd.set('json',JSON.stringify(payload));return post('ajax/spesa_verifica.php',fd);
    };
    const preview=await request({...body,dry_run:true});
    if(confirmImport&&!confirm('Importare '+preview.anteprima.modifiche.length+' prodotti nella lista della spesa?'+(preview.anteprima.duplicati_possibili?.length?'\nPossibili duplicati: '+preview.anteprima.duplicati_possibili.join(', '):'')))return false;
    await request({...body,expected_hash:preview.expected_hash});return true;
  }
  function render(){
    list.replaceChildren();
    for(const item of items){
      const row=el('div','d-flex align-items-center gap-2 py-2 border-bottom');row.dataset.id=item.id;
      if(perm.edit)row.append(iconButton('Modifica','pencil','btn btn-sm btn-outline-light',()=>open(item)));
      if(perm.delete)row.append(iconButton('Elimina','trash','btn btn-sm btn-outline-danger',()=>remove(item)));
      const info=el('div','flex-grow-1 text-break'),title=el('span',Number(item.checked)?'text-decoration-line-through':'',item.nome);
      info.style.minWidth='0';
      info.append(title);if(item.quantita)info.append(el('span','badge bg-secondary ms-2',item.quantita));
      if(item.note)info.append(el('div','small text-muted',item.note));
      const refs=el('div','d-flex flex-wrap gap-1 mt-1');
      for(const a of item.associazioni||[])refs.append(el('span','badge text-wrap text-start text-break mw-100 '+(a.stato==='da_rivedere'?'bg-warning text-dark':'bg-info text-dark'),a.giorno+' · '+a.nome_piatto+(a.stato==='da_rivedere'?' (da rivedere)':'')));
      if(!item.associazioni?.length)refs.append(el('span','small text-muted',!Number(item.associazioni_esplicite)&&item.note?'Nota storica o libera':'Acquisto generico'));
      info.append(refs);row.append(info);
      const chk=el('input','form-check-input flex-shrink-0');chk.type='checkbox';chk.checked=!!Number(item.checked);chk.disabled=!perm.edit;chk.setAttribute('aria-label','Acquistato: '+item.nome);
      chk.onchange=()=>toggle(item,chk.checked).catch(err=>{alert(err.message);chk.checked=!!Number(item.checked);});
      row.append(chk);list.append(row);
    }
  }
  async function refresh(notify=false){
    try{items=(await json('ajax/get_lista_spesa.php')).items||[];render();
      if(notify)document.dispatchEvent(new CustomEvent('gf-shopping-changed'));
    }catch(e){if(notify)alert(e.message);}
  }
  async function toggle(item,checked){
    const fd=new FormData();fd.set('id',item.id);fd.set('checked',checked?'1':'0');
    await post('ajax/update_lista_spesa.php',fd);await refresh(true);
  }
  async function remove(item){
    if(!confirm('Eliminare '+item.nome+' e le sue associazioni?'))return;
    const fd=new FormData();fd.set('id',item.id);
    try{await post('ajax/delete_lista_spesa.php',fd);await refresh(true);}catch(e){alert(e.message);}
  }
  async function loadChoices(prefill=null){
    if(!choices||!weekInput)return;
    const seq=++loadSeq;loaded=null;selection=new Set();dirty=false;choices.replaceChildren(el('p','text-muted','Caricamento piatti…'));
    try{
      const data=await verified(selectedWeek());if(seq!==loadSeq)return;loaded=data;
      const current=data.items.find(i=>String(i.id)===String(openItem?.id));
      const refs=(current?.associazioni||[]).filter(a=>a.week_start===data.week_start);
      for(const a of refs)if(a.stato==='associato')selection.add(a.key);
      if(prefill&&data.targets.some(t=>t.key===prefill)){selection.add(prefill);dirty=true;}
      choices.replaceChildren();
      const stale=refs.filter(a=>a.stato==='da_rivedere');
      if(stale.length)choices.append(el('p','text-warning','Da rivedere: '+stale.map(a=>a.giorno+' · '+a.nome_piatto).join('; ')+'. Se modifichi i collegamenti di questa settimana, quelli obsoleti verranno scollegati.'));
      const historical=data.targets.filter(t=>t.storici.some(i=>String(i.id)===String(openItem?.id)));
      if(historical.length)choices.append(button('Conferma suggerimenti storici','btn btn-sm btn-outline-info mb-2',()=>{
        historical.forEach(t=>selection.add(t.key));dirty=true;draw();
      }));
      const panel=el('div','border rounded px-2 py-1');choices.append(panel);
      function draw(){
        panel.replaceChildren();
        for(const day of ['Lunedì','Martedì','Mercoledì','Giovedì','Venerdì']){
          panel.append(el('div','fw-semibold mt-2',day));
          for(const t of data.targets.filter(t=>t.giorno===day)){
            const label=el('label','d-flex align-items-start gap-2 py-1'),box=el('input','form-check-input');
            box.type='checkbox';box.checked=selection.has(t.key);box.onchange=()=>{box.checked?selection.add(t.key):selection.delete(t.key);dirty=true;};
            label.append(box,el('span','text-break',t.nome_piatto+(t.tipo==='contorno'?' · contorno':'')+(t.origine==='previsto_master'?' · previsto':'')));panel.append(label);
          }
        }
      }
      draw();
      choices.append(button('Scollega tutti per questa settimana','btn btn-sm btn-outline-light mt-2',()=>{selection.clear();dirty=true;draw();}));
    }catch(e){if(seq===loadSeq)choices.replaceChildren(el('p','text-warning',e.message));}
  }
  function open(item=null,context={}){
    if(!form||(!item?.id&&!perm.add)||(item?.id&&!perm.edit))return;
    openItem=item;form.reset();selection=new Set();dirty=false;loaded=null;
    for(const key of ['id','nome','quantita','note'])form.elements[key].value=item?.[key]??'';
    const modal=document.getElementById('listaModal');modal.querySelector('.modal-title').textContent=item?.id?'Modifica elemento':'Nuovo elemento';
    if(weekInput){
      const weeks=[...new Set((item?.associazioni||[]).map(a=>a.week_start))];
      const current=weekToDate(dateToWeek(defaultWeek()));
      // When editing from the shopping list, show the only associated week if it differs from the current one.
      weekInput.value=dateToWeek(context.week||(weeks.length===1?weeks[0]:current));loadChoices(context.key);
    }
    bootstrap.Modal.getOrCreateInstance(modal).show();
  }
  weekInput?.addEventListener('change',()=>{
    if(dirty&&!confirm('Cambiare settimana senza salvare le associazioni selezionate?')){if(loaded)weekInput.value=dateToWeek(loaded.week_start);return;}
    loadChoices();
  });
  form?.addEventListener('submit',async e=>{
    e.preventDefault();if(busy)return;
    busy=true;
    try{
      const fd=new FormData(form),id=fd.get('id');
      if(perm.verify&&weekInput){
        if(!loaded)throw Error('Attendi il caricamento della settimana');
        const op={azione:id?'modifica':'crea',campi:{nome:String(fd.get('nome')),quantita:String(fd.get('quantita')),note:String(fd.get('note'))}};
        if(id)op.id=Number(id);if(!id||dirty)op.target_keys=[...selection];
        await savePlan({week_start:loaded.week_start,operazioni:[op]});
      }else await post(id?'ajax/update_lista_spesa.php':'ajax/add_lista_spesa.php',fd);
      bootstrap.Modal.getInstance(document.getElementById('listaModal'))?.hide();await refresh(true);
    }catch(e){alert(e.message);}finally{busy=false;}
  });
  document.getElementById('clearListaBtn')?.addEventListener('click',async()=>{
    if(confirm('Svuotare tutta la lista?'))try{await post('ajax/clear_lista_spesa.php',new FormData());await refresh(true);}catch(e){alert(e.message);}
  });
  const importForm=document.getElementById('importForm');
  importForm?.addEventListener('submit',async e=>{
    e.preventDefault();if(busy)return;busy=true;
    try{
      let parsed=null;try{parsed=JSON.parse(importForm.elements.items.value);}catch(_){}
      if(parsed?.version===2){
        if(!Array.isArray(parsed.items)||!parsed.items.length||!parsed.week_start)throw Error('JSON v2 non valido');
        const ops=parsed.items.map(i=>({azione:'crea',campi:{nome:i.nome,quantita:i.quantita??null,note:i.note??null,...(i.checked===undefined?{}:{checked:i.checked})},target_keys:i.target_keys??[]}));
        if(!(await savePlan({week_start:parsed.week_start,operazioni:ops},true)))return;
      }else await post('ajax/import_lista_spesa.php',new FormData(importForm));
      importForm.reset();bootstrap.Modal.getInstance(document.getElementById('importModal'))?.hide();await refresh(true);
    }catch(e){alert(e.message);}finally{busy=false;}
  });
  window.GFShopping={open,toggle,remove,verified,refresh,weekToDate,dateToWeek,defaultWeek,perm,el,button,iconButton};
  refresh();setInterval(()=>refresh(),5000);
});
function openListaModal(item){window.GFShopping?.open(item);}
function openImportModal(){document.getElementById('importForm')?.reset();bootstrap.Modal.getOrCreateInstance(document.getElementById('importModal')).show();}
