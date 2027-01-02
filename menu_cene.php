<?php include 'includes/session_check.php'; ?>
<?php
require_once 'includes/db.php';
require_once 'includes/permissions.php';
if (!has_permission($conn, 'page:menu_cene.php', 'view')) { http_response_code(403); exit('Accesso negato'); }
if (empty($_SESSION['menu_config_csrf'])) $_SESSION['menu_config_csrf']=bin2hex(random_bytes(32));
include 'includes/header.php';

$canEdit = has_permission($conn, 'ajax:update_menu_cena', 'update');
$canImport = has_permission($conn, 'ajax:import_menu_cene', 'insert');
?>
<div class="mb-3">
  <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
    <h4 class="mb-0 fs-5">Menù settimanale</h4>
    <div class="d-flex align-items-center gap-1">
      <a href="lista_spesa.php" class="btn btn-outline-light btn-sm text-nowrap py-2">Lista della spesa</a>
      <div class="dropdown">
        <button type="button" class="btn btn-outline-light btn-sm py-2" data-bs-toggle="dropdown" aria-label="Altre azioni"><i class="bi bi-three-dots-vertical"></i></button>
        <ul class="dropdown-menu dropdown-menu-end dropdown-menu-dark">
          <?php if ($canImport): ?>
          <li><button type="button" class="dropdown-item" onclick="openImportMenuModal()">Importa cene feriali</button></li>
          <?php endif; ?>
          <li><button type="button" class="dropdown-item" id="exportMenuBtn">Esporta menù</button></li>
        </ul>
      </div>
    </div>
  </div>
  <div class="d-flex align-items-center justify-content-center gap-2 mb-2">
    <button class="btn btn-outline-light px-3 py-2" type="button" id="prevWeekBtn" aria-label="Settimana precedente"><i class="bi bi-chevron-left"></i></button>
    <div class="position-relative flex-grow-1 text-center" style="max-width:260px;min-height:44px">
      <span class="d-flex justify-content-center align-items-center fw-semibold small" id="weekInfo" style="min-height:44px" aria-live="polite"></span>
      <input type="week" class="position-absolute top-0 start-0 w-100 h-100 opacity-0" id="weekPicker" aria-label="Seleziona settimana">
    </div>
    <button class="btn btn-outline-light px-3 py-2" type="button" id="nextWeekBtn" aria-label="Settimana successiva"><i class="bi bi-chevron-right"></i></button>
  </div>
  <div class="d-flex gap-1" role="group" aria-label="Filtra pasti">
    <?php foreach (['cena'=>'Cene','pranzo'=>'Pranzi','colazione'=>'Colazioni','tutti'=>'Tutti'] as $meal=>$label): ?>
      <button type="button" data-meal-filter="<?= $meal ?>" class="btn btn-sm flex-fill px-1 py-2 <?= $meal==='cena'?'btn-light':'btn-outline-light' ?>" aria-pressed="<?= $meal==='cena'?'true':'false' ?>"><?= $label ?></button>
    <?php endforeach; ?>
  </div>
  <?php if ($canEdit): ?>
  <div id="breakfastActions" class="mt-2" hidden>
    <button id="generateBreakfastBtn" type="button" class="btn btn-outline-light btn-sm w-100 py-2">Genera colazioni dal master</button>
    <div id="breakfastStatus" class="small mt-1" role="status"></div>
  </div>
  <?php endif; ?>
</div>

<div id="menuGrid" class="weekly-grid"></div>

<?php if ($canEdit): ?>
<div class="modal fade" id="editMenuModal" tabindex="-1">
  <div class="modal-dialog">
    <form class="modal-content bg-dark text-white" id="editMenuForm">
      <div class="modal-header">
        <h5 class="modal-title">Modifica pasto</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="id">
        <input type="hidden" name="revision">
        <input type="hidden" name="week_start">
        <input type="hidden" name="giorno_slot">
        <input type="hidden" name="pasto">
        <div class="mb-3">
          <label class="form-label">Giorno</label>
          <input type="text" name="giorno" class="form-control bg-secondary text-white" readonly>
        </div>
        <div class="mb-3">
          <label class="form-label">Piatto</label>
          <input type="hidden" name="piatto">
          <div id="weekMainPicker"></div>
          <label class="form-label mt-2">Contorni</label>
          <div id="weekSidePicker"></div>
        </div>
        <div class="mb-3" id="weekNoteGroup" hidden>
          <label for="weekDayNote" class="form-label">Note del pasto</label>
          <textarea id="weekDayNote" name="note" class="form-control" rows="2" maxlength="1000" disabled placeholder="Es. cena fuori, ospiti, preparazione in anticipo"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-primary w-100">Salva</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<?php if ($canImport): ?>
<div class="modal fade" id="importMenuModal" tabindex="-1">
  <div class="modal-dialog">
    <form class="modal-content bg-dark text-white" id="importMenuForm">
      <div class="modal-header">
        <h5 class="modal-title">Importa menù</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label">Cene feriali (una per riga in ordine da Lunedì a Venerdì)</label>
          <textarea name="items" class="form-control bg-secondary text-white" rows="5" placeholder="Incolla l'output di ChatGPT"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-primary w-100">Importa</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<script>
  const MENU_BREAKFAST_CSRF = <?= json_encode($_SESSION['menu_config_csrf']) ?>;
  const MENU_CENE_CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;
  const MENU_CENE_CAN_IMPORT = <?= $canImport ? 'true' : 'false' ?>;
</script>
<script src="js/menu_week_shared.js?v=<?= hash_file('sha256', __DIR__ . '/js/menu_week_shared.js') ?>"></script>
<script src="js/menu_autocomplete.js"></script>
<script src="js/menu_cene.js?v=<?= hash_file('sha256', __DIR__ . '/js/menu_cene.js') ?>"></script>
<?php include 'includes/footer.php'; ?>
