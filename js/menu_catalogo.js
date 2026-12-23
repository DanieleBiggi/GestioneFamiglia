window.MenuCatalogEditor=async function(kind){
  const dish=kind==='piatti', resource=dish?'piatto':'ricetta', canSave=window.MENU_CONFIG_CAN_SAVE;
  const root=document.getElementById('catalogContent'), alert=document.getElementById('menuConfigAlert');
  document.getElementById('catalogEditor').hidden=false;
  document.getElementById('configActions').style.setProperty('display','none','important');
  document.getElementById('menuConfigTitle').textContent='Configurazione · Menù cene · '+(dish?'Catalogo piatti':'Ricettario');
  let data, editing=null;
  const el=(tag,cls,text)=>{const n=document.createElement(tag);n.className=cls||'';if(text!==undefined)n.textContent=text;return n;};
  const notify=(message,error=false)=>{alert.className='alert '+(error?'alert-warning':'alert-success');alert.textContent=message;};
  async function req(body){
    const fd=new FormData();if(body){fd.set('csrf_token',window.MENU_CONFIG_CSRF);fd.set('json',JSON.stringify(body));}
    const r=await fetch('ajax/menu_catalogo.php',body?{method:'POST',body:fd}:{});
    const result=await r.json();if(!r.ok||!result.success)throw Error(result.error||'Errore catalogo');return result;
  }
  async function change(body){
    try{
      const p=await req({...body,dry_run:true});
      const before=p.anteprima.prima,after=p.anteprima.dopo;
      if(!confirm((before?before.nome+' → ':'')+after.nome+'\n'+body.azione+' '+resource+'?'))return;
      await req({...body,expected_hash:p.expected_hash});
      editing=null;data=await req();render();notify('Modifica salvata.');
    }catch(e){notify(e.message,true);}
  }
  const toolbar=el('div','d-flex gap-2 flex-wrap mb-3');
  const search=el('input','form-control bg-dark text-white');search.placeholder='Cerca '+(dish?'piatti':'ricette');toolbar.append(search);
  const editor=el('div','mb-3'), list=el('div','d-flex flex-column gap-2');
  const add=el('button','btn btn-primary',dish?'+ Nuovo piatto':'+ Nuova ricetta');add.type='button';
  if(canSave){toolbar.append(add);add.onclick=()=>open(null);}
  root.append(toolbar,editor,list);
  function open(row){
    editing=row;editor.replaceChildren();const form=el('form','card bg-dark border-secondary p-3 gap-2');
    const name=el('input','form-control bg-dark text-white');name.required=true;name.maxLength=dish?500:150;name.value=row?.nome||'';
    form.append(el('label','form-label','Nome'),name);
    let detail;
    if(dish){
      detail=el('select','form-select bg-dark text-white');
      detail.append(new Option('Nessuna ricetta',''));
      data.ricette.filter(r=>Number(r.attiva)||String(r.id_ricetta)===String(row?.id_ricetta)).forEach(r=>detail.append(new Option(r.nome+(Number(r.attiva)?'':' (archiviata)'),r.id_ricetta)));
      detail.value=row?.id_ricetta||'';form.append(el('label','form-label','Ricetta associata'),detail);
    }else{
      detail=el('textarea','form-control bg-dark text-white');detail.rows=5;detail.maxLength=3000;detail.value=row?.istruzioni||'';
      form.append(el('label','form-label','Istruzioni e preferenze familiari'),detail);
    }
    const buttons=el('div','d-flex gap-2');const save=el('button','btn btn-primary','Salva');save.type='submit';const cancel=el('button','btn btn-outline-light','Annulla');cancel.type='button';cancel.onclick=()=>editor.replaceChildren();buttons.append(save,cancel);form.append(buttons);
    form.onsubmit=e=>{e.preventDefault();const campi={nome:name.value};if(dish){if(!row||String(detail.value)!==String(row.id_ricetta||''))campi.id_ricetta=detail.value?Number(detail.value):null;}else campi.istruzioni=detail.value;change({risorsa:resource,azione:row?'modifica':'crea',...(row?{id:Number(row[dish?'id_piatto':'id_ricetta'])}:{}),campi});};
    editor.append(form);name.focus();
  }
  function render(){
    list.replaceChildren();editor.replaceChildren();
    const rows=data[kind].filter(r=>r.nome.toLocaleLowerCase('it').includes(search.value.toLocaleLowerCase('it')));
    for(const row of rows){
      const active=Number(row[dish?'attivo':'attiva']),id=Number(row[dish?'id_piatto':'id_ricetta']);
      const card=el('div','card bg-dark text-white border-secondary p-3');
      card.append(el('div','fw-semibold',row.nome+(active?'':' (archiviato)')));
      const detail=dish?(data.ricette.find(r=>String(r.id_ricetta)===String(row.id_ricetta))?.nome||'Nessuna ricetta'):(row.istruzioni||'Nessuna istruzione');
      card.append(el('div','small text-secondary text-break',detail));
      if(dish&&Number(row.nel_master))card.append(el('div','small text-info','Nel master attivo'));
      if(!dish){const links=data.piatti.filter(p=>String(p.id_ricetta)===String(id));if(links.length)card.append(el('div','small text-info','Piatti: '+links.map(p=>p.nome).join(', ')));}
      if(canSave){
        const actions=el('div','d-flex gap-2 mt-2');const edit=el('button','btn btn-sm btn-outline-light','Modifica');edit.onclick=()=>open(row);
        const archive=el('button','btn btn-sm btn-outline-light',active?'Archivia':'Riattiva');archive.disabled=dish&&active&&Number(row.nel_master);archive.onclick=()=>change({risorsa:resource,azione:active?'archivia':'riattiva',id});actions.append(edit,archive);card.append(actions);
      }
      list.append(card);
    }
    if(!rows.length)list.append(el('p','text-secondary','Nessun risultato'));
  }
  search.oninput=render;
  try{data=await req();render();}catch(e){notify(e.message,true);}
};
