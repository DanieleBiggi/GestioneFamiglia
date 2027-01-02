<?php
include 'includes/session_check.php';
require_once 'includes/db.php';
require_once 'includes/permissions.php';
if (!has_permission($conn, 'page:menu_cene_config.php', 'view')) { http_response_code(403); exit('Accesso negato'); }
$canSave = has_permission($conn, 'page:menu_cene_config.php', 'update');
if (empty($_SESSION['menu_config_csrf'])) $_SESSION['menu_config_csrf'] = bin2hex(random_bytes(32));
include 'includes/header.php';
?>
<h4 id="menuConfigTitle">Configurazione · Menù</h4>
<p class="text-secondary">Configurazioni della famiglia selezionata. I menù settimanali già generati non vengono modificati.</p>
<div id="menuConfigAlert" role="status"></div>
<nav class="d-flex flex-wrap gap-2 mb-3">
  <a class="btn btn-outline-light" href="?section=piatti">Catalogo piatti</a>
  <a class="btn btn-outline-light" href="?section=ricette">Ricettario</a>
  <a class="btn btn-outline-light" href="?section=master">Master cene</a>
  <a class="btn btn-outline-light" href="?section=colazioni">Master colazioni</a>
</nav>
<section id="catalogEditor" hidden><div id="catalogContent"></div></section>
<section id="masterEditor" hidden>
  <div id="cfgCycleFields" class="row g-2 mb-3">
    <div class="col-md-4"><label class="form-label">Anno scolastico</label><input id="cfgYear" class="form-control bg-dark text-white"></div>
    <div class="col-md-4"><label class="form-label">Lunedì di riferimento del ciclo</label><input id="cfgAnchor" type="date" class="form-control bg-dark text-white"></div>
    <div class="col-md-4"><label class="form-label">Settimana del ciclo alla data indicata</label><select id="cfgAnchorWeek" class="form-select bg-dark text-white"><option>1</option><option>2</option><option>3</option><option>4</option></select></div>
  </div>
  <div class="row g-2 mb-3">
    <div class="col-md-6"><label class="form-label">Stagione</label><select id="cfgSeason" class="form-select bg-dark text-white"><option>Estivo</option><option>Invernale</option></select></div>
    <div class="col-md-6"><label class="form-label">Settimana del ciclo</label><select id="cfgWeek" class="form-select bg-dark text-white"><option>1</option><option>2</option><option>3</option><option>4</option></select></div>
  </div>
  <p id="cfgBreakfastHint" class="small text-secondary" hidden>Le colazioni seguono lo stesso ciclo e le stagioni delle cene. I giorni configurati vengono generati automaticamente; lascia vuoti quelli non previsti.</p>
  <div id="cfgDays"></div>
</section>
<section id="recipesEditor" hidden>
  <p class="small text-secondary">Seleziona un piatto dal master e specifica come lo preparate. Le indicazioni saranno incluse nell'esportazione del menù per la lista della spesa.</p>
  <div id="cfgRecipes"></div>
  <?php if ($canSave): ?><button id="cfgAddRecipe" type="button" class="btn btn-outline-light btn-sm mb-3">+ Aggiungi ricetta</button><?php endif; ?>
</section>
<div id="configActions" class="d-flex flex-wrap gap-2 my-3">
  <?php if ($canSave): ?><button id="cfgSave" class="btn btn-primary" type="button">Salva modifiche</button><?php endif; ?>
  <button id="cfgExport" class="btn btn-outline-light" type="button">Scarica JSON</button>
</div>
<p class="small text-secondary">Le modifiche diventano disponibili dopo l’attivazione della migrazione. Le settimane già generate rimangono invariate.</p>
<?php if ($canSave && (int)$_SESSION['userlevelid'] === -1): ?>
<a class="btn btn-outline-light mb-3" href="menu_cene_migrazione.php">Migrazione iniziale</a>
<?php endif; ?>
<script>window.MENU_CONFIG_CAN_SAVE = <?= $canSave ? 'true' : 'false' ?>; window.MENU_CONFIG_CSRF = <?= json_encode($_SESSION['menu_config_csrf']) ?>;</script>
<script src="js/menu_autocomplete.js"></script>
<script src="js/menu_catalogo.js"></script>
<script src="js/menu_cene_config.js"></script>
<?php include 'includes/footer.php'; ?>


