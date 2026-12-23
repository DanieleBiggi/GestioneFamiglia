/* Shared multi-dish editor. Enter accepts the highlighted suggestion; free text is explicit. */
window.MenuDishPicker = function(root, {text='',catalog=[],links=[],onChange=()=>{},disabled=false}={}) {
  const norm=s=>s.trim().toLocaleLowerCase('it-IT').replace(/\s+/g,' ');
  const pool=links.slice();
  let items=text.split(/\r?\n|\s*\+\s*|\s*;\s*/).map(s=>s.trim()).filter(Boolean).map(nome=>{
    const i=pool.findIndex(l=>norm(l.nome)===norm(nome));
    return i<0?{nome}: {...pool.splice(i,1)[0],nome,existing:true};
  });
  const chips=document.createElement('div'); chips.className='d-flex flex-wrap gap-1 mb-1';
  const input=document.createElement('input'); input.className='form-control bg-dark text-white'; input.placeholder='Cerca o scrivi un piatto'; input.autocomplete='off'; input.disabled=disabled;
  const list=document.createElement('div'); list.className='list-group mt-1'; list.hidden=true;
  root.replaceChildren(chips,input,list);
  let matches=[],cursor=0,dirty=false;
  const emit=()=>{dirty=true;onChange(items.map(x=>x.nome).join(' + '),items);};
  function renderChips(){
    chips.replaceChildren();
    items.forEach((item,i)=>{
      const chip=document.createElement('span');chip.className='badge bg-secondary d-inline-flex align-items-center gap-2 text-wrap text-start';
      chip.append(document.createTextNode(item.nome));
      if(!disabled){
        const remove=document.createElement('button');remove.type='button';remove.className='btn btn-sm text-white p-0';remove.textContent='×';remove.setAttribute('aria-label','Rimuovi '+item.nome);
        remove.onclick=()=>{items.splice(i,1);renderChips();emit();};chip.append(remove);
      }
      chips.append(chip);
    });
  }
  function add(item){if(!item.nome.trim())return;if(item.id_piatto)items.push(item);else items.push(...item.nome.split(/\r?\n|\s*\+\s*|\s*;\s*/).map(nome=>({nome:nome.trim()})).filter(x=>x.nome));input.value='';list.hidden=true;renderChips();emit();input.focus();}
  function show(reset=true){
    if(reset)cursor=0;
    const search=norm(input.value);
    const available=catalog.filter(d=>norm(d.nome).includes(search)).sort((a,b)=>Number(!norm(a.nome).startsWith(search))-Number(!norm(b.nome).startsWith(search))||a.nome.localeCompare(b.nome,'it'));
    matches=search?[...available.slice(0,8),{nome:input.value.trim(),free:true}]:[];
    list.replaceChildren();list.hidden=!matches.length;
    matches.forEach((item,i)=>{
      const button=document.createElement('button');button.type='button';button.className='list-group-item list-group-item-action '+(i===cursor?'active':'');
      button.textContent=item.free?'Usa testo libero: '+item.nome:item.nome;button.onpointerdown=e=>e.preventDefault();button.onclick=()=>add(item);list.append(button);
    });
  }
  input.addEventListener('input',()=>show());
  input.addEventListener('focus',()=>show());
  input.addEventListener('keydown',e=>{
    if(e.key==='Escape'){list.hidden=true;return;}
    if(e.key==='ArrowDown'||e.key==='ArrowUp'){if(!matches.length)return;e.preventDefault();cursor=(cursor+(e.key==='ArrowDown'?1:-1)+matches.length)%matches.length;show(false);}
    if(e.key==='Enter'){e.preventDefault();if(input.value.trim())add(!list.hidden&&matches[cursor]?matches[cursor]:{nome:input.value.trim()});}
  });
  root.addEventListener('focusout',e=>{if(!root.contains(e.relatedTarget))list.hidden=true;});
  renderChips();
  return {flush(){if(input.value.trim())add({nome:input.value.trim()});},get items(){return items;},get dirty(){return dirty;}};
};
