<?php include 'includes/session_check.php'; ?>
<?php
require_once 'includes/db.php';
require_once 'includes/permissions.php';
if (!has_permission($conn, 'page:lista_spesa.php', 'view')) { http_response_code(403); exit('Accesso negato'); }
require_once 'includes/render_lista_spesa.php';
include 'includes/header.php';

$idFamiglia = $_SESSION['id_famiglia_gestione'] ?? 0;
$stmt = $conn->prepare("SELECT id, nome, quantita, note, checked FROM lista_spesa WHERE id_famiglia = ? ORDER BY checked ASC, created_at DESC");
$stmt->bind_param('i', $idFamiglia);
$stmt->execute();
$res = $stmt->get_result();
$canAdd = has_permission($conn, 'ajax:add_lista_spesa', 'insert');
$canEdit = has_permission($conn, 'ajax:update_lista_spesa', 'update');
$canDelete = has_permission($conn, 'ajax:delete_lista_spesa', 'delete');
$canVerify = has_permission($conn, 'ajax:get_menu_cene', 'view');
if(empty($_SESSION['spesa_csrf'])) $_SESSION['spesa_csrf']=bin2hex(random_bytes(32));
?>
<div class="d-flex mb-3 justify-content-between">
  <h4>Lista spesa</h4>
  <?php if ($canAdd): ?>
  <div>
    <button type="button" class="btn btn-outline-light btn-sm me-2" onclick="openImportModal()">Importa</button>
    <button type="button" class="btn btn-outline-light btn-sm me-2" id="clearListaBtn">Svuota lista</button>
    <button type="button" class="btn btn-outline-light btn-sm" onclick="openListaModal()">Aggiungi nuovo</button>
    <button type="button" class="btn btn-outline-light btn-sm" onclick="location.href='menu_cene.php'">Menu</button>
  </div>
  <?php endif; ?>
</div>
<ul class="nav nav-tabs mb-3" role="tablist">
  <li class="nav-item"><button class="nav-link active" id="listaSpesaTab" data-bs-toggle="tab" data-bs-target="#listaSpesaPane" type="button" role="tab">Lista della spesa</button></li>
  <li class="nav-item"><button class="nav-link" id="verificaMenuTab" data-bs-toggle="tab" data-bs-target="#verificaMenuPane" type="button" role="tab">Verifica menù</button></li>
</ul>
<div class="tab-content"><div class="tab-pane fade show active" id="listaSpesaPane" role="tabpanel">
<div id="listaSpesaList">
<?php while ($row = $res->fetch_assoc()): ?>
  <?php render_lista_spesa($row, $canEdit, $canDelete); ?>
<?php endwhile; ?>
</div>
</div>
<div class="tab-pane fade" id="verificaMenuPane" role="tabpanel"><div class="input-group input-group-sm mb-3" style="max-width: 230px;"><button class="btn btn-outline-light" type="button" id="verificaPrevWeekBtn" aria-label="Settimana precedente"><i class="bi bi-chevron-left"></i></button><input type="week" class="form-control bg-dark text-white" id="verificaWeekPicker" aria-label="Seleziona settimana"><button class="btn btn-outline-light" type="button" id="verificaNextWeekBtn" aria-label="Settimana successiva"><i class="bi bi-chevron-right"></i></button></div><div id="verificaMenuContent"></div></div>
</div>
<?php if ($canAdd || $canEdit): ?>
<div class="modal fade" id="listaModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-scrollable">
    <form class="modal-content bg-dark text-white" id="listaForm">
      <div class="modal-header py-2">
        <h5 class="modal-title">Nuovo elemento</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body py-2">
        <input type="hidden" name="id">
        <div class="row g-2 mb-2">
          <div class="col-7">
            <label class="form-label mb-1" for="spesaNome">Nome</label>
            <input id="spesaNome" type="text" name="nome" class="form-control bg-secondary text-white" required>
          </div>
          <div class="col-5">
            <label class="form-label mb-1" for="spesaQuantita">Quantit&agrave;</label>
            <input id="spesaQuantita" type="text" name="quantita" class="form-control bg-secondary text-white">
          </div>
        </div>
        <div class="mb-2">
          <label class="form-label mb-1" for="spesaNote">Note</label>
          <textarea id="spesaNote" name="note" class="form-control bg-secondary text-white" rows="2"></textarea>
        </div>
        <?php if ($canVerify): ?>
        <div class="border-top pt-2">
          <label class="form-label mb-1" for="spesaAssociationWeek">Associa ai piatti della settimana</label>
          <input id="spesaAssociationWeek" type="week" class="form-control form-control-sm bg-dark text-white mb-2">
          <div id="spesaAssociationChoices" class="small"></div>
        </div>
        <?php endif; ?>
      </div>
      <div class="modal-footer py-2">
        <button type="submit" class="btn btn-primary w-100">Salva</button>
      </div>
    </form>
  </div>
</div>

<div class="modal fade" id="importModal" tabindex="-1">
  <div class="modal-dialog">
    <form class="modal-content bg-dark text-white" id="importForm">
      <div class="modal-header">
        <h5 class="modal-title">Importa elementi</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label">Incolla il JSON generato dal plugin Lista della spesa (versione 1 o 2). È supportato anche il formato precedente, un ingrediente per riga.</label>
          <textarea name="items" class="form-control bg-secondary text-white" rows="5"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-primary w-100">Importa</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>
<script>window.GFShoppingPermissions=<?= json_encode(['add'=>$canAdd,'edit'=>$canEdit,'delete'=>$canDelete,'verify'=>$canVerify,'csrf'=>$_SESSION['spesa_csrf']]) ?>;</script>
<?php foreach (['menu_week_shared.js', 'lista_spesa.js', 'verifica_menu_spesa.js'] as $spesaScript):
    // A changed file must have a new URL even when the browser cached the previous release.
    $spesaVersion = hash_file('sha256', __DIR__ . '/js/' . $spesaScript);
?>
<script src="js/<?= $spesaScript ?>?v=<?= $spesaVersion ?>"></script>
<?php endforeach; ?>
<?php include 'includes/footer.php'; ?>
