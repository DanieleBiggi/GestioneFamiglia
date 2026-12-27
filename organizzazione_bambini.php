<?php
require_once 'includes/session_check.php';
require_once 'includes/db.php';
require_once 'includes/permissions.php';
require_once 'includes/organizzazione_bambini.php';
$f=(int)($_SESSION['id_famiglia_gestione']??0);$uid=(int)($_SESSION['utente_id']??0);
if(!$f||!$uid||!has_permission($conn,'page:turni.php','view')||!gf_b_rows($conn,'SELECT id_u2f FROM utenti2famiglie WHERE id_famiglia=? AND id_utente=?','ii',$f,$uid)){http_response_code(403);exit('Accesso negato');}
$manage=has_permission($conn,'table:turni_calendario','update');
$_SESSION['bambini_csrf']=$_SESSION['bambini_csrf']??bin2hex(random_bytes(32));
header('Cache-Control: no-store');
include 'includes/header.php';
$today=new DateTimeImmutable('today',new DateTimeZone('Europe/Rome'));
$week=$today->modify('monday this week');
?>
<style>#bambiniApp [hidden]{display:none!important}</style>
<div class="container-fluid pb-4" id="bambiniApp" data-csrf="<?= htmlspecialchars($_SESSION['bambini_csrf'],ENT_QUOTES) ?>" data-manage="<?= $manage?'1':'0' ?>">
  <nav class="d-flex gap-2 my-3"><a class="btn btn-outline-light" href="turni.php">Turni</a><span class="btn btn-light" aria-current="page">Bambini</span></nav>
  <h4>Organizzazione bambini</h4>
  <div class="d-flex flex-wrap gap-2 align-items-end mb-3">
    <div><label for="bFrom">Dal</label><input class="form-control" type="date" id="bFrom" value="<?= $week->format('Y-m-d') ?>"></div>
    <div><label for="bTo">Al</label><input class="form-control" type="date" id="bTo" value="<?= $week->modify('+6 days')->format('Y-m-d') ?>"></div>
    <button class="btn btn-outline-light" id="bLoad">Mostra</button><button class="btn btn-outline-light" id="bNext">Settimana successiva</button>
    <button class="btn btn-outline-light" id="bCopy">Copia riepilogo</button>
  </div>
  <div id="bStatus" role="status" class="mb-2"></div>
  <?php if($manage): ?>
  <details class="card bg-dark text-white p-3 mb-3">
    <summary class="fw-semibold">Aggiungi alla pianificazione</summary>
    <form id="bForm" class="mt-3">
      <label for="bAction">Operazione</label>
      <select class="form-select mb-2" id="bAction"><option value="assegna">Assegna responsabile</option><option value="crea_periodo">Chiusura scolastica / periodo da coprire</option><option value="crea_bambino">Configura nuovo bambino</option></select>
      <div id="bNameGroup" hidden><label for="bName">Nome / titolo</label><input class="form-control mb-2" id="bName" maxlength="100"></div>
      <div id="bSchedule">
        <fieldset><legend class="fs-6">Bambini</legend><div id="bChildren"></div></fieldset>
        <div id="bCareGroup"><label for="bWho">Responsabile</label><select class="form-select mb-2" id="bWho"></select>
        <small>Responsabili configurati con il flag Disponibile per bambini.</small></div>
        <div class="row g-2 mt-1"><div class="col-6"><label for="bStartDate">Dal</label><input type="date" class="form-control" id="bStartDate"></div><div class="col-6"><label for="bEndDate">Al</label><input type="date" class="form-control" id="bEndDate"></div></div>
        <div class="d-flex flex-wrap gap-2 my-2" id="bPresets"><button type="button" class="btn btn-outline-light btn-sm" data-range="00:00,24:00">Tutto il giorno</button><button type="button" class="btn btn-outline-light btn-sm" data-range="07:00,14:00">Mattina</button><button type="button" class="btn btn-outline-light btn-sm" data-range="14:00,20:00">Pomeriggio</button></div>
        <div class="row g-2"><div class="col-6"><label for="bStart">Inizio (HH:MM)</label><input class="form-control" id="bStart" value="00:00" maxlength="5"></div><div class="col-6"><label for="bEnd">Fine (anche 24:00)</label><input class="form-control" id="bEnd" value="24:00" maxlength="5"></div></div>
        <div id="bAssignment"><label for="bState" class="mt-2">Stato</label><select class="form-select" id="bState"><option value="confermato">Confermato</option><option value="da_confermare">Da confermare</option></select>
        <label for="bNotes" class="mt-2">Note</label><textarea class="form-control" id="bNotes" maxlength="500"></textarea>
        <label for="bExclude" class="mt-2">Escludi date (YYYY-MM-DD separate da virgola)</label><input id="bExclude" class="form-control">
        <fieldset class="mt-2"><legend class="fs-6">Giorni della settimana</legend><div id="bWeekdays" class="d-flex flex-wrap gap-2"></div></fieldset></div>
      </div>
      <button class="btn btn-primary mt-3" type="submit">Anteprima</button>
    </form>
  </details>
  <div id="bPreview" class="card bg-dark text-white p-3 mb-3" hidden></div>
  <?php endif; ?>
  <div id="bDays"></div>
</div>
<script src="js/organizzazione_bambini.js?v=<?= hash_file('sha256',__DIR__.'/js/organizzazione_bambini.js') ?>"></script>
<?php include 'includes/footer.php'; ?>
