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
  function iconBtn(label,icon,fn){const b=btn('',fn,'btn btn-sm btn-outline-light b-icon');b.title=label;b.setAttribute('aria-label',label);const i=el('i',undefined,'bi bi-'+icon);i.setAttribute('aria-hidden','true');b.append(i);return b;}
  const detail=$('bCoverageDetail');
  $('bDetailClose').onclick=()=>detail.close();
  function openPanel(id){$('bManage').open=true;$(id).open=true;}
  function formatDay(d){return date(d).toLocaleDateString('it-IT',{weekday:'long',day:'numeric',month:'short',timeZone:'UTC'});}
  function formatRange(a,b){const fmt=d=>date(d).toLocaleDateString('it-IT',{day:'numeric',month:'short',year:'numeric',timeZone:'UTC'});return fmt(a)+' – '+fmt(b);}
  function assignmentText(a){return clock(a.minuto_inizio)+'–'+clock(a.minuto_fine)+' · '+bname(a.id_bambino)+' · '+who(a.id_responsabile)+(a.stato==='da_confermare'?' (da confermare)':a.stato==='automatico'?' (ordinaria)':'')+(a.note?' · '+a.note:'');}
  function editAssignment(a,d){
    detail.close();$('bAction').value='assegna';formMode();$('bStartDate').value=$('bEndDate').value=d;$('bStart').value=clock(a.minuto_inizio);$('bEnd').value=clock(a.minuto_fine);$('bWho').value=a.id_responsabile;$('bState').value=a.stato;$('bNotes').value=a.note;$('bExclude').value='';$('bChildren').querySelectorAll('input').forEach(c=>c.checked=+c.value===+a.id_bambino);$('bWeekdays').querySelectorAll('input').forEach(c=>c.checked=true);$('bForm').dataset.replace=String(a.id);openPanel('bPlanPanel');$('bForm').scrollIntoView();
  }
  function showDayDetail(d,rows,auto,alerts){
    $('bDetailTitle').textContent=formatDay(d)+' · Copertura';
    const body=$('bDetailBody');body.replaceChildren();
    const entries=[...rows,...auto].sort((a,b)=>a.minuto_inizio-b.minuto_inizio||a.id_bambino-b.id_bambino);
    if(!entries.length)body.append(el('p','Nessuna copertura registrata','small'));
    for(const a of entries){
      const r=el('div',undefined,'border-top py-2 d-flex align-items-center gap-1');r.append(el('span',assignmentText(a),'small flex-grow-1'));
      if(manage&&a.stato!=='automatico'){
        r.append(iconBtn('Modifica assegnazione','pencil',()=>editAssignment(a,d)),iconBtn('Elimina assegnazione','trash',()=>{detail.close();preview({azione:'elimina_assegnazioni',ids:[+a.id],dal:d,al:d});}));
      }body.append(r);
    }
    alerts.forEach(txt=>body.append(el('div',txt,'b-warning small mt-1')));
    detail.showModal();
  }
  function catalog(){
    if(!manage)return;
    $('bChildren').replaceChildren();state.bambini.forEach(x=>{
      const l=el('label',undefined,'d-inline-flex gap-1 me-3');const cb=el('input');cb.type='checkbox';cb.value=x.id;cb.checked=true;l.append(cb,document.createTextNode(x.nome));$('bChildren').append(l);
    });
    $('bWho').replaceChildren();state.responsabili.forEach(x=>{const o=el('option',x.nome);o.value=x.id;$('bWho').append(o);});
    ruleCatalog();schoolCatalog();
    if(!state.bambini.length){$('bAction').value='crea_bambino';formMode();}
  }
  const displayGaps=()=>state.avvisi_visualizzazione?.fasce||state.fasce_non_confermate;
  const displayWarnings=()=>state.avvisi_visualizzazione?.assegnazioni||state.avvisi_assegnazioni;
  const alertNames=a=>(a.id_bambini||[a.id_bambino]).map(bname).join(' e ');
  const syncMessage='Turni Google non aggiornati: aggiornare per verificare la copertura.';
  function render(){
    days.replaceChildren();let lines=state.turni_google_status?.stale?[syncMessage]:[];
    $('bRange').textContent=formatRange(...loadedRange);
    const pbox=$('bPeriods');pbox.replaceChildren(el('div','Periodi da coprire','small fw-semibold'));
    if(!state.periodi.length)pbox.append(el('div','Nessun periodo configurato','small'));
    state.periodi.forEach(p=>{const r=el('div',undefined,'d-flex align-items-center gap-2 py-1');r.append(el('span',p.titolo+' · '+bname(p.id_bambino)+' · '+p.dal+' – '+p.al+' · '+clock(p.minuto_inizio)+'–'+clock(p.minuto_fine),'small flex-grow-1'));if(manage)r.append(iconBtn('Elimina periodo','trash',()=>preview({azione:'elimina_periodi',ids:[+p.id],dal:loadedRange[0],al:loadedRange[1]})));pbox.append(r);});
    for(let d=loadedRange[0];d<=loadedRange[1];d=add(d,1)){
      const rows=state.assegnazioni.filter(x=>x.giorno===d), shifts=state.turni.filter(x=>x.data===d), periods=state.periodi.filter(p=>p.dal<=d&&p.al>=d), missing=displayGaps().filter(x=>x.giorno===d);
      const events=state.eventi.filter(x=>x.data_evento<=d&&(x.data_fine||x.data_evento)>=d);
      const auto=state.coperture_automatiche.filter(x=>x.giorno===d);
      const warnings=displayWarnings().filter(x=>x.giorno===d);
      const required=(state.fasce_richieste||[]).filter(x=>x.giorno===d);
      const school=(state.fasce_scuola||[]).filter(x=>x.giorno===d);
      const changes=(state.variazioni_turni||[]).filter(x=>x.giorno===d);
      const needsCoverage=periods.length>0||required.length>0;
      const box=el('section',undefined,'card bg-dark text-white b-day mb-2 p-2');
      const heading=el('div',undefined,'d-flex flex-wrap align-items-center justify-content-between gap-1');
      heading.append(el('h5',formatDay(d),'h6 mb-0'));
      const alerts=warnings.map(a=>'Verificare accordo: '+alertNames(a)+' · '+who(a.id_responsabile)+' '+a.inizio+'–'+a.fine);
      const syncAlerts=[];
      missing.forEach(m=>{
        const prefix=m.solo_sync?'Disponibilità da verificare dopo la sincronizzazione: ':m.motivo==='orari_scuola_non_configurati'?'Verificare orari scuola e custodia: ':m.motivo==='disponibilita_non_verificata'?'Disponibilità da verificare: ':'Da organizzare: ';
        (m.solo_sync?syncAlerts:alerts).push(prefix+alertNames(m)+' '+m.inizio+'–'+m.fine);
      });
      const reviews=(state.avvisi_coperture_da_rivedere||[]).filter(x=>x.giorno===d).map(a=>'Copertura da rivedere: '+who(a.id_responsabile)+' · '+alertNames(a)+' '+a.inizio+'–'+a.fine+' (potrebbe non essere più necessaria)');
      const detailAlerts=[...alerts,...syncAlerts,...reviews];
      const names=[...new Set([...rows.filter(a=>a.stato==='confermato'),...auto].map(a=>who(a.id_responsabile)))];
      const pending=rows.some(a=>a.stato==='da_confermare');
      if(rows.length||auto.length||needsCoverage||detailAlerts.length){
        const issue=alerts.length>0||syncAlerts.length>0||pending;
        const covered=needsCoverage&&!issue&&names.length>0;
        const badge=btn((issue?'Da verificare':covered?'Coperta':'Responsabili')+(names.length?' · '+names.join(', '):''),()=>showDayDetail(d,rows,auto,detailAlerts),'btn btn-sm b-coverage '+(issue?'btn-warning':covered?'btn-success':'btn-outline-light'));
        badge.title='Visualizza il dettaglio della copertura';heading.append(badge);
      }
      box.append(heading);
      if(periods.length)box.append(el('div',[...new Set(periods.map(x=>x.titolo))].join(', '),'small opacity-75'));
      if(!periods.length&&required.length)box.append(el('div',date(d).getUTCDay()===0||date(d).getUTCDay()===6?'Weekend · copertura automatica':'Orari scolastici · copertura fuori scuola','small opacity-75'));
      school.forEach(a=>box.append(el('div','Scuola: '+bname(a.id_bambino)+' '+clock(a.minuto_inizio)+'–'+clock(a.minuto_fine),'small opacity-75')));
      const fmtShifts=xs=>xs.length?xs.map(x=>x.descrizione+' '+String(x.ora_inizio||'').slice(0,5)+'–'+String(x.ora_fine||'').slice(0,5)).join(' / '):'Nessun turno';
      changes.forEach(c=>{
        const item=el('div',undefined,c.letto_il?'small opacity-75':'b-warning small mt-1');
        item.append(el('div','Variazione turni: '+fmtShifts(c.prima)+' → '+fmtShifts(c.dopo)));
        if(rows.length&&!c.letto_il)item.append(el('div','Accordo di custodia presente: verificare se gli orari sono ancora necessari.'));
        if(manage&&!c.letto_il)item.append(btn('Presa visione',async()=>{
          if(busy)return;busy=true;
          try{await req({azione:'leggi_variazione',id:+c.id});await load();}
          catch(e){status.textContent=e.message;}finally{busy=false;}
        }));
        box.append(item);
      });
      shifts.forEach(x=>{
        const shift=el('div','Turno: '+x.descrizione+' '+(x.ora_inizio||'').slice(0,5)+'–'+(x.ora_fine||'').slice(0,5),'small rounded px-2 py-1 mt-1 align-self-start');
        const hex=c=>typeof c==='string'&&/^#[0-9a-f]{6}$/i.test(c);
        if(hex(x.colore_bg)&&hex(x.colore_testo)){shift.style.backgroundColor=x.colore_bg;shift.style.color=x.colore_testo;}
        box.append(shift);
      });
      events.forEach(x=>{const start=x.data_evento===d&&x.ora_evento?x.ora_evento.slice(0,5)+' · ':'';box.append(el('div',start+x.titolo,'small'));});
      [...alerts,...reviews].forEach(txt=>box.append(el('div',txt,'b-warning small mt-1')));
      if(pending&&!alerts.length)box.append(el('div','Assegnazione da confermare','b-warning small mt-1'));
      lines.push(d,...rows.map(assignmentText),...auto.map(assignmentText),...detailAlerts);
      days.append(box);
    }
    report=lines.join('\n');
  }
  async function load(){
    const seq=++generation,range=[from.value,to.value];status.textContent='Caricamento…';state=null;days.replaceChildren();report='';
    if(manage){$('bPreview').hidden=true;$('bForm').dataset.replace='';}
    try{const data=await req(null,range);if(seq!==generation)return;state=data;loadedRange=range;const count=displayGaps().filter(x=>!x.solo_sync).length,messages=[];if(count)messages.push(count+(count===1?' fascia non confermata':' fasce non confermate'));else if(!state.fasce_non_confermate.length&&(state.periodi.length||(state.fasce_richieste||[]).length))messages.push('Nessuna fascia scoperta');if(state.turni_google_status?.stale)messages.push(syncMessage);if(state.turni_google_status&&state.variazioni_disponibili===false)messages.push('Storico variazioni non attivo');status.textContent=messages.join(' · ');catalog();render();if(manage){$('bStartDate').value=range[0];$('bEndDate').value=range[1];}}
    catch(e){if(seq===generation)status.textContent=e.message;}
  }
  function formMode(){const a=$('bAction').value;$('bNameGroup').hidden=a==='assegna';$('bSchedule').hidden=a==='crea_bambino';$('bCareGroup').hidden=a!=='assegna';$('bAssignment').hidden=a!=='assegna';$('bForm').dataset.replace='';}
  async function preview(p){
    if(busy||!state)return;busy=true;const box=$('bPreview');box.hidden=false;box.replaceChildren(el('p','Caricamento anteprima…'));
    try{
      const data=await req({...p,dry_run:true});box.replaceChildren(el('h5','Anteprima'));
      box.append(el('p',data.operazioni.length+' operazioni · '+data.gia_presenti+' già presenti'));
      function description(o){if(o.tipo==='orario_scuola')return schoolText(o);if(o.tipo==='regola')return who(o.id_responsabile)+' · '+(o.modalita==='fuori_turno'?'fuori turno':'ricorrente')+' · '+ruleDayText(o.giorni_mask)+' · '+clock(o.minuto_inizio)+'–'+clock(o.minuto_fine)+' · dal '+o.valida_dal;if(o.tipo==='eccezione')return who(o.id_responsabile)+' · '+o.disponibilita+' · '+o.dal+'–'+o.al+' · '+clock(o.minuto_inizio)+'–'+clock(o.minuto_fine);return o.tipo==='assegnazione'?o.giorno+' '+clock(o.minuto_inizio)+'–'+clock(o.minuto_fine)+' · '+bname(o.id_bambino)+' · '+who(o.id_responsabile):o.tipo==='periodo'?o.titolo+' · '+bname(o.id_bambino)+' · '+o.dal+'–'+o.al+' '+clock(o.minuto_inizio)+'–'+clock(o.minuto_fine):o.tipo==='bambino'?'Nuovo bambino: '+o.nome:'Rimozione ID '+o.id;}
      const list=el('details');list.append(el('summary','Dettagli operazioni'));data.operazioni.forEach(o=>list.append(el('div',description(o),'small')));box.append(list);
      data.rimozioni.forEach(a=>{if(a.custodia_inizio!==undefined){box.append(el('div','Rimuove orario scolastico: '+schoolText(a),'text-warning'));return;}if(a.id_responsabile&&!a.id_bambino){box.append(el('div','Rimuove disponibilità: '+who(a.id_responsabile)+' · '+(a.valida_dal||a.dal)+' '+clock(a.minuto_inizio)+'–'+clock(a.minuto_fine),'text-warning'));return;}box.append(el('div','Rimuove: '+(a.giorno||a.titolo)+' · '+bname(a.id_bambino)+' '+clock(a.minuto_inizio)+'–'+clock(a.minuto_fine),'text-warning'));});
      (data.avvisi_assegnazioni||[]).forEach(a=>box.append(el('div','Verificare accordo: '+a.giorno+' · '+who(a.id_responsabile)+' '+a.inizio+'–'+a.fine,'text-warning')));
      box.append(el('p','Fasce da verificare dopo la modifica (nel periodo): '+data.fasce_non_confermate_dopo,'small'));
      data.conflitti.forEach(a=>box.append(el('div','Sovrapposizione: '+a.giorno+' '+bname(a.id_bambino)+' · '+who(a.id_responsabile)+' '+clock(a.minuto_inizio)+'–'+clock(a.minuto_fine),'text-warning')));
      if(data.salvabile)box.append(btn('Conferma e salva',async()=>{if(busy)return;busy=true;try{await req({...p,dry_run:false,expected_hash:data.expected_hash});box.hidden=true;await load();}catch(e){box.append(el('p',e.message,'text-warning'));}finally{busy=false;}},'btn btn-primary mt-2'));
      box.append(btn('Annulla',()=>{box.hidden=true;},'btn btn-outline-light mt-2'));box.scrollIntoView();
    }catch(e){box.replaceChildren(el('p',e.message,'text-warning'));}finally{busy=false;}
  }
  const dayLabels=['Lun','Mar','Mer','Gio','Ven','Sab','Dom'];
  function ruleDayText(mask){return dayLabels.filter((n,i)=>Number(mask)&(1<<i)).join(', ');}
  function schoolText(a){return bname(a.id_bambino)+' · '+ruleDayText(a.giorni_mask)+' · '+clock(a.minuto_inizio)+'–'+clock(a.minuto_fine)+' · '+a.dal+'–'+a.al+' · verifica '+clock(a.custodia_inizio)+'–'+clock(a.custodia_fine);}
  function schoolReset(){const form=$('bSchoolForm');form.reset();form.dataset.replace='';form.dataset.oldFrom='';form.dataset.oldTo='';$('bSchoolChild').disabled=false;$('bSchoolDays').querySelectorAll('input').forEach(x=>x.checked=true);}
  function schoolCatalog(){
    const panel=$('bSchoolPanel');panel.hidden=!state.scuola_configurabile;if(panel.hidden)return;
    $('bSchoolChild').replaceChildren();state.bambini.forEach(x=>{const o=el('option',x.nome);o.value=x.id;$('bSchoolChild').append(o);});
    const list=$('bSchoolList');list.replaceChildren();
    if(!state.orari_scuola.length)list.append(el('p','Nessun orario scolastico configurato','small'));
    state.orari_scuola.forEach(a=>{
      const row=el('div',undefined,'border-bottom py-2 d-flex flex-wrap align-items-center gap-2');
      row.append(el('span',schoolText(a),'small flex-grow-1'),iconBtn('Modifica orario','pencil',()=>{
        schoolReset();const form=$('bSchoolForm');form.dataset.replace=a.id;form.dataset.oldFrom=a.dal;form.dataset.oldTo=a.al;
        $('bSchoolChild').value=a.id_bambino;$('bSchoolChild').disabled=true;$('bSchoolFrom').value=a.dal;$('bSchoolTo').value=a.al;$('bSchoolStart').value=clock(a.minuto_inizio);$('bSchoolEnd').value=clock(a.minuto_fine);
        $('bSchoolCareFrom').value=clock(a.custodia_inizio);$('bSchoolCareTo').value=clock(a.custodia_fine);$('bSchoolDays').querySelectorAll('input').forEach(x=>x.checked=!!(Number(a.giorni_mask)&(1<<(+x.value-1))));openPanel('bSchoolPanel');form.scrollIntoView();
      }),iconBtn('Elimina orario','trash',()=>preview({azione:'elimina_orario_scuola',id:+a.id,dal:a.dal,al:a.al})));list.append(row);
    });
    schoolReset();
  }
  function ruleMode(){const kind=$('bRuleKind').value;$('bShiftConfig').hidden=kind!=='fuori_turno';$('bExceptionConfig').hidden=kind!=='eccezione';$('bRuleToGroup').hidden=kind!=='eccezione';$('bRuleDaysGroup').hidden=kind==='eccezione';$('bRuleFromLabel').textContent=kind==='eccezione'?'Dal':'Valida dal';}
  function ruleReset(){
    $('bRuleForm').reset();$('bRuleForm').dataset.replace='';$('bRuleFrom').value=loadedRange?.[0]||from.value;$('bRuleTo').value=loadedRange?.[1]||to.value;
    $('bRuleDays').querySelectorAll('input').forEach(x=>x.checked=true);$('bShiftTypes').querySelectorAll('select').forEach(x=>x.value='');ruleMode();
  }
  function ruleCatalog(){
    const panel=$('bAvailabilityPanel');panel.hidden=!state.disponibilita_configurabile;if(panel.hidden)return;
    $('bRuleWho').replaceChildren();state.responsabili.forEach(x=>{const o=el('option',x.nome);o.value=x.id;$('bRuleWho').append(o);});
    const types=$('bShiftTypes');types.replaceChildren();
    state.tipi_turno.forEach(x=>{const l=el('label',x.descrizione,'d-block small');const select=el('select',undefined,'form-select form-select-sm mb-1');select.dataset.id=x.id;for(const [v,t] of [['','Non classificato'],['lavoro','Lavoro'],['riposo','Riposo']]){const o=el('option',t);o.value=v;select.append(o);}l.append(select);types.append(l);});
    const list=$('bRules');list.replaceChildren();
    if(!state.regole.length)list.append(el('p','Nessuna disponibilità ordinaria configurata','small'));
    state.regole.forEach(r=>{
        const row=el('div',undefined,'border-bottom py-2 d-flex flex-wrap gap-2 align-items-center');
        row.append(el('span',who(r.id_responsabile)+' · '+(r.modalita==='fuori_turno'?'Fuori turno':'Ricorrente')+' · '+ruleDayText(r.giorni_mask)+' · '+clock(r.minuto_inizio)+'–'+clock(r.minuto_fine)+' · dal '+r.valida_dal,'flex-grow-1'));
        row.append(iconBtn('Modifica regola','pencil',()=>{ruleReset();$('bRuleForm').dataset.replace=r.id;$('bRuleKind').value=r.modalita;$('bRuleWho').value=r.id_responsabile;$('bRuleFrom').value=r.valida_dal;$('bRuleStart').value=clock(r.minuto_inizio);$('bRuleEnd').value=clock(r.minuto_fine);$('bRuleDays').querySelectorAll('input').forEach(x=>x.checked=!!(Number(r.giorni_mask)&(1<<(+x.value-1))));$('bBefore').value=r.margine_prima;$('bAfter').value=r.margine_dopo;$('bShiftTypes').querySelectorAll('select').forEach(x=>x.value=String(r.tipi_lavoro).split(',').includes(x.dataset.id)?'lavoro':String(r.tipi_riposo).split(',').includes(x.dataset.id)?'riposo':'');ruleMode();openPanel('bAvailabilityPanel');$('bRuleForm').scrollIntoView();}));
        row.append(iconBtn('Elimina regola','trash',()=>preview({azione:'elimina_regola',id:+r.id,dal:loadedRange[0],al:loadedRange[1]})));list.append(row);
    });
    state.eccezioni.forEach(r=>{const row=el('div',undefined,'border-bottom py-2 d-flex flex-wrap align-items-center gap-2');row.append(el('span',who(r.id_responsabile)+' · '+r.disponibilita+' · '+r.dal+'–'+r.al+' · '+clock(r.minuto_inizio)+'–'+clock(r.minuto_fine)+(r.note?' · '+r.note:''),'flex-grow-1'));row.append(iconBtn('Elimina eccezione','trash',()=>preview({azione:'elimina_eccezione',id:+r.id,dal:loadedRange[0],al:loadedRange[1]})));list.append(row);});
    ruleReset();
  }
  if(manage){
    dayLabels.slice(0,5).forEach((n,i)=>{const c=el('input');c.type='checkbox';c.checked=true;c.value=i+1;const l=el('label',undefined,'d-flex gap-1');l.append(c,document.createTextNode(n));$('bSchoolDays').append(l);});
    $('bSchoolReset').onclick=schoolReset;
    $('bSchoolForm').onsubmit=e=>{e.preventDefault();if(!state)return;
      const form=$('bSchoolForm'),a=$('bSchoolFrom').value,b=$('bSchoolTo').value,p={azione:'crea_orario_scuola',id_bambino:+$('bSchoolChild').value,dal:a,al:b,inizio:$('bSchoolStart').value,fine:$('bSchoolEnd').value,custodia_inizio:$('bSchoolCareFrom').value,custodia_fine:$('bSchoolCareTo').value,giorni_settimana:[...$('bSchoolDays').querySelectorAll('input:checked')].map(x=>+x.value)};
      if(form.dataset.replace)Object.assign(p,{sostituisci_id:+form.dataset.replace,validita_dal:a,validita_al:b,dal:a<form.dataset.oldFrom?a:form.dataset.oldFrom,al:b>form.dataset.oldTo?b:form.dataset.oldTo});
      preview(p);
    };
    dayLabels.forEach((n,i)=>{const c=el('input');c.type='checkbox';c.checked=true;c.value=i+1;const l=el('label',undefined,'d-flex gap-1');l.append(c,document.createTextNode(n));$('bRuleDays').append(l);});
    $('bRuleKind').onchange=()=>{$('bRuleForm').dataset.replace='';ruleMode();};
    $('bRuleReset').onclick=ruleReset;
    $('bRulePresets').onclick=e=>{if(e.target.dataset.range)[$('bRuleStart').value,$('bRuleEnd').value]=e.target.dataset.range.split(',');};
    $('bRuleForm').onsubmit=e=>{e.preventDefault();if(!state)return;const kind=$('bRuleKind').value,p={azione:kind==='eccezione'?'crea_eccezione':'crea_regola',id_responsabile:+$('bRuleWho').value,inizio:$('bRuleStart').value,fine:$('bRuleEnd').value,dal:kind==='eccezione'?$('bRuleFrom').value:loadedRange[0],al:kind==='eccezione'?$('bRuleTo').value:loadedRange[1]};
      if(kind==='eccezione')Object.assign(p,{disponibilita:$('bAvailability').value,note:$('bRuleNote').value});
      else{Object.assign(p,{modalita:kind,valida_dal:$('bRuleFrom').value,giorni_settimana:[...$('bRuleDays').querySelectorAll('input:checked')].map(x=>+x.value)});if($('bRuleForm').dataset.replace)p.sostituisci_id=+$('bRuleForm').dataset.replace;
        if(kind==='fuori_turno')Object.assign(p,{tipi_lavoro:[...$('bShiftTypes').querySelectorAll('select')].filter(x=>x.value==='lavoro').map(x=>+x.dataset.id),tipi_riposo:[...$('bShiftTypes').querySelectorAll('select')].filter(x=>x.value==='riposo').map(x=>+x.dataset.id),margine_prima:+$('bBefore').value,margine_dopo:+$('bAfter').value});}
      preview(p);
    };ruleMode();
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
  $('bLoad').onclick=()=>{$('bFilters').open=false;load();};
  $('bPrev').onclick=()=>{to.value=add(from.value,-1);from.value=add(to.value,-6);load();};
  $('bNext').onclick=()=>{from.value=add(to.value,1);to.value=add(from.value,6);load();};
  $('bCopy').onclick=async()=>{try{if(report)await navigator.clipboard.writeText(report);status.textContent='Riepilogo copiato';}catch(e){status.textContent='Copia non disponibile';}};
  load();
  async function pushRequest(p){
    const res=await fetch('ajax/bambini_push.php',p?{method:'POST',headers:{'Content-Type':'application/json','X-GF-CSRF':app.dataset.csrf},body:JSON.stringify(p)}:{cache:'no-store'});
    const data=await res.json();if(!res.ok||!data.success)throw Error(data.error||'Errore notifiche');return data;
  }
  async function setupPush(){
    if(!('serviceWorker' in navigator)||typeof PushManager==='undefined'||typeof Notification==='undefined')return;
    const cfg=await pushRequest();if(!cfg.abilitato)return;
    $('bPushPanel').hidden=false;
    const output=$('bPushStatus'),on=$('bPushOn'),off=$('bPushOff');
    const run=async fn=>{on.disabled=off.disabled=true;try{await fn();}catch(e){output.textContent=e.message;}finally{on.disabled=off.disabled=false;}};
    const ready=()=>Promise.race([navigator.serviceWorker.ready,new Promise((_,reject)=>setTimeout(()=>reject(Error('Service worker non pronto: ricaricare la pagina')),10000))]);
    on.onclick=()=>run(async()=>{
      if(await Notification.requestPermission()!=='granted')throw Error('Permesso notifiche non concesso');
      const registration=await ready();
      let sub=await registration.pushManager.getSubscription();
      const b64=cfg.publicKey.replace(/-/g,'+').replace(/_/g,'/');
      const key=Uint8Array.from(atob(b64.padEnd(Math.ceil(b64.length/4)*4,'=')),c=>c.charCodeAt(0));
      if(sub?.options?.applicationServerKey){
        const current=new Uint8Array(sub.options.applicationServerKey);
        if(current.length!==key.length||!current.every((v,i)=>v===key[i]))throw Error('Chiave push cambiata: disattivare e riattivare le notifiche.');
      }
      if(!sub)sub=await registration.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:key});
      await pushRequest({azione:'attiva',iscrizione:sub.toJSON()});
      output.textContent='Notifiche attivate su questo dispositivo.';
    });
    off.onclick=()=>run(async()=>{
      const registration=await ready();
      const sub=await registration.pushManager.getSubscription();
      if(sub){const result=await pushRequest({azione:'disattiva',iscrizione:sub.toJSON()});if(result.rimossa)await sub.unsubscribe();}
      output.textContent='Notifiche disattivate per questa famiglia.';
    });
  }
  setupPush().catch(()=>{});
})();
