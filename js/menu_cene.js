document.addEventListener('DOMContentLoaded', () => {
  const grid = document.getElementById('menuGrid');
  const editForm = document.getElementById('editMenuForm');
  const importForm = document.getElementById('importMenuForm');
  const weekInfo = document.getElementById('weekInfo');
  const weekPicker = document.getElementById('weekPicker');
  const prevWeekBtn = document.getElementById('prevWeekBtn');
  const nextWeekBtn = document.getElementById('nextWeekBtn');
  const promptBtn = document.getElementById('generatePromptBtn');
  const exportMenuBtn = document.getElementById('exportMenuBtn');
  const promptModalEl = document.getElementById('promptModal');
  const promptTextarea = document.getElementById('generatedPrompt');
  const copyPromptBtn = document.getElementById('copyPromptBtn');
  const weeks = window.GestioneMenuWeek;
  let lastPayload = null;
  let loadSequence = 0;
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
    grid.innerHTML = '';
    items.forEach(item => {
      const card = document.createElement('div');
      card.className = 'menu-card d-flex flex-column';
      card.dataset.id = item.id;
      card.dataset.giorno = item.giorno;
      card.dataset.piatto = item.piatto || '';

      const header = document.createElement('div');
      header.className = 'd-flex justify-content-between align-items-start mb-2';
      const title = document.createElement('div');
      title.className = 'fw-semibold text-uppercase small';
      const dayNumber = item.data ? Number(item.data.slice(8, 10)) : '';
      title.textContent = `${item.giorno}${dayNumber !== '' ? ` ${dayNumber}` : ''}`;
      header.appendChild(title);

      if (MENU_CENE_CAN_EDIT) {
        const editBtn = document.createElement('button');
        editBtn.type = 'button';
        editBtn.className = 'btn btn-sm btn-outline-light p-1 edit-day-btn';
        editBtn.dataset.id = item.id;
        editBtn.dataset.giorno = item.giorno;
        editBtn.dataset.piatto = item.piatto || '';
        editBtn.innerHTML = '<i class="bi bi-pencil"></i>';
        header.appendChild(editBtn);
      }

      const body = document.createElement('div');
      body.className = 'flex-grow-1 text-break small';
      body.style.whiteSpace = 'pre-line';
      body.textContent = item.piatto || 'Nessun piatto';
      if (!item.piatto) body.classList.add('text-muted');

      const meta = document.createElement('div');
      meta.className = 'mt-2 d-flex flex-column gap-1';

      if (item.note?.trim()) {
        const note = document.createElement('div');
        note.className = 'small text-break border-top pt-1';
        note.style.whiteSpace = 'pre-wrap';
        const label = document.createElement('span');
        label.className = 'fw-semibold';
        label.textContent = 'Nota: ';
        note.append(label, document.createTextNode(item.note));
        meta.appendChild(note);
      }

      if (item.turni?.length) {
        const turniBlock = document.createElement('div');
        turniBlock.className = 'small';
        const title = document.createElement('div');
        title.className = 'text-warning fw-semibold';
        title.textContent = 'Turni (18-22)';
        turniBlock.appendChild(title);
        item.turni.forEach(t => {
          const row = document.createElement('div');
          row.textContent = `${formatTimeRange(t.ora_inizio, t.ora_fine)} - ${t.descrizione}`;
          turniBlock.appendChild(row);
        });
        meta.appendChild(turniBlock);
      }

      if (item.eventi?.length) {
        const eventiBlock = document.createElement('div');
        eventiBlock.className = 'small';
        const title = document.createElement('div');
        title.className = 'text-info fw-semibold';
        title.textContent = 'Eventi (18-22)';
        eventiBlock.appendChild(title);
        item.eventi.forEach(ev => {
          const row = document.createElement('div');
          row.textContent = `${formatTimeRange(ev.ora_evento, ev.ora_fine)} - ${ev.titolo}`;
          eventiBlock.appendChild(row);
        });
        meta.appendChild(eventiBlock);
      }

      card.appendChild(header);
      card.appendChild(body);
      if (meta.childElementCount) card.appendChild(meta);
      grid.appendChild(card);
    });
  }

  async function refreshMenu() {
    const sequence = ++loadSequence;
    const weekStart = getSelectedWeekStart();
    weeks.set(weekStart);
    if (weekPicker) weekPicker.value = weeks.dateToWeek(weekStart);
    lastPayload = null;
    if (grid) grid.textContent = 'Caricamento menù…';
    const url = new URL('ajax/get_menu_cene.php', window.location.href);
    url.searchParams.set('week_start', weekStart);
    try {
      const response = await fetch(url);
      const res = await response.json();
      if (sequence !== loadSequence) return;
      if (!response.ok || !res.success) throw new Error(res.error || 'Caricamento non riuscito');
      if (res.week?.start !== weekStart) throw new Error('Il server ha restituito una settimana diversa da quella richiesta');
      lastPayload = res;
      render(res.items);
      updateWeekInfo(res.week);
    } catch (error) {
      if (sequence !== loadSequence) return;
      if (grid) grid.textContent = 'Impossibile caricare il menù: ' + error.message;
    }
  }

  function updateWeekInfo(week) {
    if (!week) return;
    const formatter = new Intl.DateTimeFormat('it-IT', { day: '2-digit', month: '2-digit', timeZone: 'UTC' });
    if (weekInfo) weekInfo.textContent = `Settimana ${week.number} (${formatter.format(new Date(week.start))} - ${formatter.format(new Date(week.end))})`;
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

  function buildPrompt() {
    if (!lastPayload) return '';
    const week = lastPayload.week;
    const nextWeek = lastPayload.nextWeek;
    const menuText = lastPayload.items.map(item => `${item.giorno.toLowerCase()}: ${item.piatto || 'nessun piatto indicato'}`).join(', ');
    const formatter = new Intl.DateTimeFormat('it-IT', { day: '2-digit', month: '2-digit', timeZone: 'UTC' });
    const weekLabel = week ? `${week.number}ª settimana (${formatter.format(new Date(week.start))} - ${formatter.format(new Date(week.end))})` : '';
    const nextWeekLabel = nextWeek ? `${nextWeek.number}ª settimana (${formatter.format(new Date(nextWeek.start))} - ${formatter.format(new Date(nextWeek.end))})` : '';
    const turniRilevanti = [];
    if (nextWeek?.turni) {
      Object.values(nextWeek.turni).forEach(dayTurni => dayTurni.forEach(t => {
        const time = formatTimeRange(t.ora_inizio, t.ora_fine);
        turniRilevanti.push(`${t.giorno} ${formatter.format(new Date(t.data))}: ${time} (${t.descrizione})`);
      }));
    }
    const regole = 'quando c\'è un turno che finisce tra le 18 e le 21 serve un piatto preparabile in anticipo o veloce (es. frittata o pollo ai ferri) e quando c\'è un turno che comincia tra le 18 e le 22 serve un piatto adatto anche all\'asporto (es. pizza, frittata, torta salata).';
    return `genera il menù considerando che nella settimana selezionata ${weekLabel} ho mangiato ${menuText}. ` +
      `Considera i turni della prossima settimana ${nextWeekLabel} e applica queste regole: ${regole} ` +
      `Turni rilevanti: ${turniRilevanti.length ? turniRilevanti.join('; ') : 'nessun turno tra le fasce orarie indicate.'}`;
  }

  async function exportMenu() {
    if (!lastPayload?.items?.length) { alert('Nessun menù disponibile da esportare'); return; }
    try {
      const weekStart = lastPayload.week?.start || getSelectedWeekStart();
      const response = await fetch('ajax/export_menu_spesa.php?week_start=' + encodeURIComponent(weekStart));
      const data = await response.json();
      if (!response.ok || !data.success) throw new Error(data.error || 'Esportazione non riuscita');
      const rows = data.menu.filter(item => (item.piatto || '').trim() !== '').map(item =>
        item.piatto.replace(/\n+/g, ' ').trim() + ' -' + (item.giorno || '').toLocaleLowerCase('it-IT').trim() + '-'
      );
      const recipes = (data.ricette || []).filter(r => (r.istruzioni || '').trim()).map(r =>
        '- ' + r.nome + ': ' + r.istruzioni
      );
      const missing = (data.non_associati || []).map(x => x.giorno + ': ' + x.piatto);
      const output = rows.join('\n') + (recipes.length ? '\n\nPreferenze familiari da rispettare per la lista della spesa:\n' + recipes.join('\n') : '') +
        (missing.length ? '\n\nPiatti senza ricetta configurata (usa ingredienti standard, senza inventare preferenze):\n' + missing.join('\n') : '');
      const targetData=(data.targets||[]).map(t=>({key:t.key,giorno:t.giorno,piatto:t.nome_piatto,tipo:t.tipo}));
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
      const item = lastPayload?.items.find(entry => String(entry.id) === btn.dataset.id);
      if (!item) return;
      openEditMenuModal(item, lastPayload.note_configurabili === true);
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

  promptBtn?.addEventListener('click', () => {
    if (!promptTextarea || !promptModalEl) return;
    promptTextarea.value = buildPrompt();
    new bootstrap.Modal(promptModalEl).show();
  });
  exportMenuBtn?.addEventListener('click', exportMenu);
  copyPromptBtn?.addEventListener('click', async () => {
    if (!promptTextarea?.value) return;
    try {
      await navigator.clipboard.writeText(promptTextarea.value);
      copyPromptBtn.textContent = 'Copiato!';
      setTimeout(() => { copyPromptBtn.textContent = 'Copia prompt'; }, 1500);
    } catch (_) { alert('Impossibile copiare il prompt negli appunti'); }
  });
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

function openEditMenuModal(item, notesEnabled = false) {
  const form = document.getElementById('editMenuForm');
  const modalEl = document.getElementById('editMenuModal');
  if (form && modalEl) {
    form.reset();
    form.querySelector('[name="id"]').value = item?.id || '';
    form.querySelector('[name="revision"]').value = item?.revision || '';
    form.querySelector('[name="giorno"]').value = item?.giorno || '';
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
