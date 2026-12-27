<?php include 'includes/session_check.php'; ?>
<?php
require_once 'includes/db.php';
require_once 'includes/permissions.php';
if (!has_permission($conn, 'page:turni.php', 'view')) { http_response_code(403); exit('Accesso negato'); }
include 'includes/header.php';
require_once __DIR__ . '/includes/date_it.php';

$idFamiglia = $_SESSION['id_famiglia_gestione'] ?? 0;
$tipiRes = $conn->query("SELECT id, descrizione, colore_bg, colore_testo FROM turni_tipi WHERE attivo = 1 ORDER BY descrizione");
$tipi = $tipiRes ? $tipiRes->fetch_all(MYSQLI_ASSOC) : [];
$bambiniRes = $conn->query("SELECT u.id, COALESCE(NULLIF(u.soprannome,''), CONCAT(u.nome,' ',u.cognome)) AS nome FROM utenti u JOIN utenti2famiglie uf ON u.id = uf.id_utente WHERE disponibile_per_soso=1 AND uf.id_famiglia = $idFamiglia ORDER BY nome");
$bambini = $bambiniRes ? $bambiniRes->fetch_all(MYSQLI_ASSOC) : [];
$syncRes = $conn->query("SELECT DISTINCT DATE_FORMAT(data, '%Y-%m') AS ym FROM turni_calendario WHERE id_famiglia = $idFamiglia AND (data_ultima_sincronizzazione IS NULL OR aggiornato_il > data_ultima_sincronizzazione) ORDER BY ym");
$canInsertEvento = has_permission($conn, 'table:eventi', 'insert');
$eventTipiRes = $conn->query('SELECT id, tipo_evento FROM eventi_tipi_eventi ORDER BY tipo_evento');
$eventTipi = $eventTipiRes ? $eventTipiRes->fetch_all(MYSQLI_ASSOC) : [];
$famRes = $conn->query('SELECT id_famiglia, nome_famiglia FROM famiglie ORDER BY nome_famiglia');
$famiglie = $famRes ? $famRes->fetch_all(MYSQLI_ASSOC) : [];
$famigliaDefault = $idFamiglia;
$unsyncedMonths = [];
if ($syncRes) {
    while ($row = $syncRes->fetch_assoc()) {
        $timestamp = strtotime($row['ym'] . '-01');
        $unsyncedMonths[] = ucfirst(gf_month_it($timestamp) . ' ' . date('Y', $timestamp));
    }
}
$needSync = !empty($unsyncedMonths);
$canManageTurni = has_permission($conn, 'table:turni_calendario', 'update');
?>
<style>
  #calendarContainer .col {height: 100px; min-width:0; overflow:hidden;}
  #calendarContainer .day-cell {display:flex; flex-direction:column; padding:0;}
  #calendarContainer .date-label {position:absolute; top:0; left:0; z-index:2; font-size:.8rem; padding:2px;}
  #calendarContainer .turni-container {flex:1; display:flex; flex-direction:column; margin-top:20px;}
  #calendarContainer .week-row.multi-events .turni-container {margin-top:40px;}
  #calendarContainer .turno {flex:1; display:flex; align-items:center; justify-content:center; font-size:.8rem; position:relative; overflow:hidden;}
  #calendarContainer .turno.event a {color:inherit; text-decoration:none; width:100%; display:block; white-space:nowrap; text-overflow:ellipsis; overflow:hidden;}
  #calendarContainer .turno .bambini {position:absolute; bottom:0; right:0; font-size:.6rem; padding:0 2px;}
  #pillContainer .pill.active {outline:2px solid #fff;}
  #calendarContainer .day-cell.multi-selected {outline:2px solid #0d6efd;}
  #calendarContainer .week-row {position:relative;}
  #calendarContainer .multi-event {position:absolute; top:20px; height:20px; display:flex; align-items:center; justify-content:center; font-size:.8rem; overflow:hidden; border-radius:4px;}
  #calendarContainer .multi-event a {color:inherit; text-decoration:none; width:100%; display:block; white-space:nowrap; text-overflow:ellipsis; overflow:hidden;}
  #calendarContainer.hide-events .turno.event,
  #calendarContainer.hide-events .multi-event {display:none !important;}
</style>
<nav class="d-flex gap-2 my-2"><span class="btn btn-light" aria-current="page">Turni</span><a class="btn btn-outline-light" href="organizzazione_bambini.php">Bambini</a></nav>
<div id="shifter" class="d-flex flex-column min-vh-100 p-0">
  <div class="bg-dark text-white p-3 position-sticky top-0">
    <div class="d-flex justify-content-center align-items-center">
      <div class="d-flex align-items-center">
        <i class="bi bi-chevron-left me-2" id="prevMonth" role="button"></i>
        <span id="monthLabel" class="mx-2 text-uppercase"></span>
        <i class="bi bi-chevron-right ms-2" id="nextMonth" role="button"></i>
      </div>
    </div>
  </div>
  <div class="flex-grow-1 overflow-auto" id="calendarContainer"></div>
  <?php if ($needSync): ?>
<div class="alert alert-warning text-center m-0">Alcuni turni non sono sincronizzati con Google Calendar. Mesi non sincronizzati: <?= htmlspecialchars(implode(', ', $unsyncedMonths)) ?>.</div>
<?php endif; ?>
  <div id="bottomBar" class="bg-dark text-white p-2 position-sticky bottom-0">
    <div id="stateA" class="d-flex justify-content-around">
      <button class="btn btn-outline-light flex-fill mx-1" id="btnSingolo">SINGOLA</button>
      <button class="btn btn-outline-light flex-fill mx-1" id="btnMultipla">MULTIPLA</button>
      <?php if ($canManageTurni): ?>
      <button class="btn btn-outline-light flex-fill mx-1" id="btnImporta">IMPORTA</button>
      <?php endif; ?>
      <button class="btn btn-outline-light flex-fill mx-1" id="btnGoogle">GOOGLE</button>
    </div>
    <div id="stateB" class="d-none">
      <div class="d-flex align-items-center">
        <i class="bi bi-chevron-down me-2" id="closeStateB" role="button"></i>
        <div class="flex-grow-1 overflow-auto">
          <div class="d-flex flex-nowrap" id="pillContainer">
            <button class="btn btn-sm btn-outline-light me-2 pill" data-type="delete">Eliminare</button>
            <?php foreach ($tipi as $t): ?>
            <button class="btn btn-sm me-2 pill" data-type="<?= (int)$t['id'] ?>" style="background: <?= htmlspecialchars($t['colore_bg']) ?>;color: <?= htmlspecialchars($t['colore_testo']) ?>"><?= htmlspecialchars($t['descrizione']) ?></button>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>
<div class="modal fade" id="turnoModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content bg-dark text-white">
      <div class="modal-header">
        <h5 class="modal-title">Dettaglio turno</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <form id="turnoForm">
          <input type="hidden" id="turnoId" name="id">
          <div class="mb-3">
            <label class="form-label">Data</label>
            <div id="turnoDate" class="form-control bg-dark text-white border-secondary" readonly></div>
          </div>
          <div class="mb-3">
            <label for="turnoTipo" class="form-label">Tipo</label>
            <select class="form-select bg-dark text-white border-secondary" id="turnoTipo" name="id_tipo" required>
              <?php foreach ($tipi as $t): ?>
              <option value="<?= (int)$t['id'] ?>"><?= htmlspecialchars($t['descrizione']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="mb-3">
            <label for="turnoOraInizio" class="form-label">Ora inizio</label>
            <input type="time" class="form-control bg-dark text-white border-secondary" id="turnoOraInizio" name="ora_inizio" required>
          </div>
          <div class="mb-3">
            <label for="turnoOraFine" class="form-label">Ora fine</label>
            <input type="time" class="form-control bg-dark text-white border-secondary" id="turnoOraFine" name="ora_fine" required>
          </div>
          <div class="mb-3">
            <label class="form-label">Chi tiene i Bambini (campo storico del turno) <i class="bi bi-info-circle" title="Utente collegato a famiglia attuale in gestione e con flag Disponibile per bambini a si"></i></label>
            <div id="turnoBambini">
              <?php foreach ($bambini as $b): ?>
              <div class="form-check form-check-inline">
                <input class="form-check-input" type="checkbox" id="bambino<?= (int)$b['id'] ?>" value="<?= (int)$b['id'] ?>">
                <label class="form-check-label" for="bambino<?= (int)$b['id'] ?>"><?= htmlspecialchars($b['nome']) ?></label>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
          <div class="mb-3">
            <label for="turnoNote" class="form-label">Note</label>
            <textarea class="form-control bg-dark text-white border-secondary" id="turnoNote" name="note"></textarea>
          </div>
        </form>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Chiudi</button>
        <button type="button" class="btn btn-primary" id="saveTurno">Salva</button>
      </div>
</div>
</div>
</div>
<?php if ($canManageTurni): ?>
<div class="modal fade" id="importTurniModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form class="modal-content bg-dark text-white" id="importTurniForm">
      <div class="modal-header">
        <h5 class="modal-title">Importa turni</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Chiudi"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label for="turniImportJson" class="form-label">JSON dei turni</label>
          <textarea class="form-control bg-dark text-white border-secondary" id="turniImportJson" name="items" rows="12" placeholder='[
  { "data": "2026-04-01", "tipo_turno": "P" },
  { "data": "2026-04-02", "tipo_turno": "M" }
]' required></textarea>
        </div>
        <div class="small text-muted">
          L'import sostituisce tutti i turni già presenti nei mesi inclusi nel JSON e crea i nuovi turni usando il tipo indicato in <code>tipo_turno</code>.
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
        <button type="submit" class="btn btn-primary">Importa</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>
<?php if ($canInsertEvento): ?>
<div class="modal fade" id="eventoModal" tabindex="-1">
  <div class="modal-dialog">
    <form class="modal-content bg-dark text-white" id="eventoForm">
      <div class="modal-header">
        <h5 class="modal-title">Nuovo evento</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label">Titolo</label>
          <input type="text" name="titolo" class="form-control bg-secondary text-white" required>
        </div>
        <div class="mb-3">
          <label class="form-label">Descrizione</label>
          <textarea name="descrizione" class="form-control bg-secondary text-white"></textarea>
        </div>
        <div class="mb-3">
          <label class="form-label">Data</label>
          <input type="date" name="data_evento" class="form-control bg-secondary text-white">
        </div>
        <div class="mb-3">
          <label class="form-label">Ora</label>
          <input type="time" name="ora_evento" class="form-control bg-secondary text-white">
        </div>
        <div class="mb-3">
          <label class="form-label">Data fine</label>
          <input type="date" name="data_fine" class="form-control bg-secondary text-white">
        </div>
        <div class="mb-3">
          <label class="form-label">Ora fine</label>
          <input type="time" name="ora_fine" class="form-control bg-secondary text-white">
        </div>
        <div class="mb-3">
          <label class="form-label">Tipo evento</label>
          <select name="id_tipo_evento" class="form-select bg-secondary text-white">
            <option value="">-- nessuno --</option>
            <?php foreach ($eventTipi as $tipo): ?>
              <option value="<?= (int)$tipo['id'] ?>"><?= htmlspecialchars($tipo['tipo_evento']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label">Famiglie</label>
          <?php foreach ($famiglie as $fam): ?>
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="famiglie[]" id="fam<?= (int)$fam['id_famiglia'] ?>" value="<?= (int)$fam['id_famiglia'] ?>" <?= $fam['id_famiglia'] == $famigliaDefault ? 'checked' : '' ?>>
              <label class="form-check-label" for="fam<?= (int)$fam['id_famiglia'] ?>"><?= htmlspecialchars($fam['nome_famiglia']) ?></label>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-primary w-100">Salva</button>
      </div>
    </form>
</div>
</div>
<?php endif; ?>
<div class="modal fade" id="loadingModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content bg-dark text-white">
      <div class="modal-body text-center">
        <div class="spinner-border text-light" role="status">
          <span class="visually-hidden">Caricamento...</span>
        </div>
        <div class="mt-2">Sincronizzazione in corso...</div>
      </div>
    </div>
  </div>
</div>
<script>
  const turniTipi = <?= json_encode($tipi) ?>;
  const TURNI_CAN_MANAGE = <?= $canManageTurni ? 'true' : 'false' ?>;
</script>
<script src="js/turni20260914.js"></script>
<?php if ($canInsertEvento): ?>
<script src="js/eventi.js"></script>
<?php endif; ?>
<?php include 'includes/footer.php'; ?>
