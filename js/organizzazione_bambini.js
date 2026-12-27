(() => {
  'use strict';
  const $=id=>document.getElementById(id), app=$('bambiniApp'), manage=app.dataset.manage==='1';
  const from=$('bFrom'),to=$('bTo'),status=$('bStatus'),days=$('bDays');
  const el=(tag,text,cls)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;if(cls)n.className=cls;return n;};
  const date=d=>new Date(d+'T12:00:00Z'), str=d=>d.toISOString().slice(0,10), add=(d,n)=>{let x=date(d);x.setUTCDate(x.getUTCDate()+n);return str(x);};
  const clock=n=>String(Math.floor(Number(n)/60)).padStart(2,'0')+':'+String(Number(n)%60).padStart(2,'0');
  let state=null, report='', loadedRange=null, generation=0, busy=false;
  async function req(p,range){
    const res=await fetch('ajax/organizzazione_bambini.php'+(p?'':'?'+new URLSearchParams({from:range[0],to:range[1]})),p?{method:'POST',headers:{'Content-Type':'application/json','X-GF-CSRF':app.dataset.csrf},body:JSON.stringify(p)}:{cache:'no-store'});
    const data=await res.json();if(!res.ok||!data.success)throw Error(data.error||'Errore');return data;
  }
  const bname=id=>state.bambini.find(x=>+x.id===+id)?.nome||'Bambino';
  const who=id=>state.responsabili.find(x=>+x.id===+id)?.nome||'Responsabile non più disponibile';
  function btn(label,fn,cls='btn btn-sm btn-outline-light'){const b=el('button',label,cls);b.type='button';b.onclick=fn;return b;}
  function catalog(){
    if(!manage)return;
    $('bChildren').replaceChildren();state.bambini.forEach(x=>{
      const l=el('label',undefined,'d-inline-flex gap-1 me-3');const cb=el('input');cb.type='checkbox';cb.value=x.id;cb.checked=true;l.append(cb,document.createTextNode(x.nome));$('bChildren').append(l);
    });
    $('bWho').replaceChildren();state.responsabili.forEach(x=>{const o=el('option',x.nome);o.value=x.id;$('bWho').append(o);});
    if(!state.bambini.length){$('bAction').value='crea_bambino';formMode();}
  }
  function render(){
    days.replaceChildren();let lines=[];
    const pbox=el('details',undefined,'card bg-dark text-white p-2 mb-3');pbox.append(el('summary','Periodi da coprire'));
    state.periodi.forEach(p=>{const r=el('div',undefined,'d-flex flex-wrap align-items-center gap-2 py-1');r.append(el('span',p.titolo+' · '+bname(p.id_bambino)+' · '+p.dal+' – '+p.al+' · '+clock(p.minuto_inizio)+'–'+clock(p.minuto_fine)));if(manage)r.append(btn('Elimina',()=>preview({azione:'elimina_periodi',ids:[+p.id],dal:loadedRange[0],al:loadedRange[1]})));pbox.append(r);});days.append(pbox);
    for(let d=loadedRange[0];d<=loadedRange[1];d=add(d,1)){
      const rows=state.assegnazioni.filter(x=>x.giorno===d), shifts=state.turni.filter(x=>x.data===d), periods=state.periodi.filter(p=>p.dal<=d&&p.al>=d), missing=state.fasce_non_confermate.filter(x=>x.giorno===d);
      const events=state.eventi.filter(x=>x.data_evento<=d&&(x.data_fine||x.data_evento)>=d);
      const box=el('section',undefined,'card bg-dark text-white mb-2 p-3');
      box.append(el('h5',date(d).toLocaleDateString('it-IT',{weekday:'long',day:'numeric',month:'short',timeZone:'UTC'}),'h6'));
      if(periods.length)box.append(el('div',[...new Set(periods.map(x=>x.titolo))].join(', '),'text-info small'));
      shifts.forEach(x=>box.append(el('div','Turno: '+x.descrizione+' '+(x.ora_inizio||'').slice(0,5)+'–'+(x.ora_fine||'').slice(0,5),'small opacity-75')));
      events.forEach(x=>box.append(el('div','Evento: '+x.titolo,'small opacity-75')));
      lines.push(d);
      if(!rows.length)box.append(el('div','Nessuna assegnazione registrata','small opacity-75'));
      rows.forEach(a=>{
        let txt=clock(a.minuto_inizio)+'–'+clock(a.minuto_fine)+' · '+bname(a.id_bambino)+' · '+who(a.id_responsabile)+(a.stato==='da_confermare'?' (da confermare)':'')+(a.note?' · '+a.note:'');
        lines.push(txt);const r=el('div',undefined,'border-top py-2 d-flex flex-wrap align-items-center gap-2');r.append(el('span',txt,'flex-grow-1'));
        if(manage){
          r.append(btn('Modifica',()=>{
            $('bAction').value='assegna';formMode();$('bStartDate').value=$('bEndDate').value=d;$('bStart').value=clock(a.minuto_inizio);$('bEnd').value=clock(a.minuto_fine);$('bWho').value=a.id_responsabile;$('bState').value=a.stato;$('bNotes').value=a.note;$('bExclude').value='';$('bChildren').querySelectorAll('input').forEach(c=>c.checked=+c.value===+a.id_bambino);$('bWeekdays').querySelectorAll('input').forEach(c=>c.checked=true);$('bForm').dataset.replace=String(a.id);$('bForm').closest('details').open=true;$('bForm').scrollIntoView();
          }));
          r.append(btn('Elimina',()=>preview({azione:'elimina_assegnazioni',ids:[+a.id],dal:d,al:d})));
        }box.append(r);
      });
      missing.forEach(m=>{const txt='Da organizzare: '+bname(m.id_bambino)+' '+m.inizio+'–'+m.fine;box.append(el('div',txt,'text-warning small'));lines.push(txt);});
      days.append(box);
    }
    report=lines.join('\n');
  }
  async function load(){
    const seq=++generation,range=[from.value,to.value];status.textContent='Caricamento…';state=null;days.replaceChildren();report='';
    if(manage){$('bPreview').hidden=true;$('bForm').dataset.replace='';}
    try{const data=await req(null,range);if(seq!==generation)return;state=data;loadedRange=range;status.textContent=state.fasce_non_confermate.length?state.fasce_non_confermate.length+' fasce non confermate':'Nessuna fascia scoperta nei periodi configurati';catalog();render();if(manage){$('bStartDate').value=range[0];$('bEndDate').value=range[1];}}
    catch(e){if(seq===generation)status.textContent=e.message;}
  }
  function formMode(){const a=$('bAction').value;$('bNameGroup').hidden=a==='assegna';$('bSchedule').hidden=a==='crea_bambino';$('bCareGroup').hidden=a!=='assegna';$('bAssignment').hidden=a!=='assegna';$('bForm').dataset.replace='';}
  async function preview(p){
    if(busy||!state)return;busy=true;const box=$('bPreview');box.hidden=false;box.replaceChildren(el('p','Caricamento anteprima…'));
    try{
      const data=await req({...p,dry_run:true});box.replaceChildren(el('h5','Anteprima'));
      box.append(el('p',data.operazioni.length+' operazioni · '+data.gia_presenti+' già presenti'));
      function description(o){return o.tipo==='assegnazione'?o.giorno+' '+clock(o.minuto_inizio)+'–'+clock(o.minuto_fine)+' · '+bname(o.id_bambino)+' · '+who(o.id_responsabile):o.tipo==='periodo'?o.titolo+' · '+bname(o.id_bambino)+' · '+o.dal+'–'+o.al+' '+clock(o.minuto_inizio)+'–'+clock(o.minuto_fine):o.tipo==='bambino'?'Nuovo bambino: '+o.nome:'Rimozione ID '+o.id;}
      const list=el('details');list.append(el('summary','Dettagli operazioni'));data.operazioni.forEach(o=>list.append(el('div',description(o),'small')));box.append(list);
      data.rimozioni.forEach(a=>box.append(el('div','Rimuove: '+(a.giorno||a.titolo)+' · '+bname(a.id_bambino)+' '+clock(a.minuto_inizio)+'–'+clock(a.minuto_fine),'text-warning')));
      data.conflitti.forEach(a=>box.append(el('div','Sovrapposizione: '+a.giorno+' '+bname(a.id_bambino)+' · '+who(a.id_responsabile)+' '+clock(a.minuto_inizio)+'–'+clock(a.minuto_fine),'text-warning')));
      if(data.salvabile)box.append(btn('Conferma e salva',async()=>{if(busy)return;busy=true;try{await req({...p,dry_run:false,expected_hash:data.expected_hash});box.hidden=true;await load();}catch(e){box.append(el('p',e.message,'text-warning'));}finally{busy=false;}},'btn btn-primary mt-2'));
      box.append(btn('Annulla',()=>{box.hidden=true;},'btn btn-outline-light mt-2'));box.scrollIntoView();
    }catch(e){box.replaceChildren(el('p',e.message,'text-warning'));}finally{busy=false;}
  }
  if(manage){
    ['Lun','Mar','Mer','Gio','Ven','Sab','Dom'].forEach((n,i)=>{const c=el('input');c.type='checkbox';c.checked=true;c.value=i+1;const l=el('label',undefined,'d-flex gap-1');l.append(c,document.createTextNode(n));$('bWeekdays').append(l);});
    $('bAction').onchange=formMode;
    $('bPresets').onclick=e=>{if(e.target.dataset.range)[$('bStart').value,$('bEnd').value]=e.target.dataset.range.split(',');};
    $('bForm').onsubmit=e=>{e.preventDefault();if(!state)return;const a=$('bAction').value,p={azione:a,dal:a==='crea_bambino'?loadedRange[0]:$('bStartDate').value,al:a==='crea_bambino'?loadedRange[1]:$('bEndDate').value};
      if(a==='crea_bambino')p.nome=$('bName').value;
      else{p.bambini=[...$('bChildren').querySelectorAll('input:checked')].map(c=>+c.value);p.inizio=$('bStart').value;p.fine=$('bEnd').value;
        if(a==='crea_periodo')p.titolo=$('bName').value;
        else Object.assign(p,{id_responsabile:+$('bWho').value,stato:$('bState').value,note:$('bNotes').value,escludi:$('bExclude').value.split(',').map(s=>s.trim()).filter(Boolean),giorni_settimana:[...$('bWeekdays').querySelectorAll('input:checked')].map(c=>+c.value),sostituisci_ids:$('bForm').dataset.replace?[+$('bForm').dataset.replace]:[]});
      }preview(p);
    };formMode();
  }
  $('bLoad').onclick=load;
  $('bNext').onclick=()=>{from.value=add(to.value,1);to.value=add(from.value,6);load();};
  $('bCopy').onclick=async()=>{try{if(report)await navigator.clipboard.writeText(report);status.textContent='Riepilogo copiato';}catch(e){status.textContent='Copia non disponibile';}};
  load();
})();
