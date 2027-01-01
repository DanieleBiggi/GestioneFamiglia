<?php
require_once 'includes/session_check.php';
require_once 'includes/db.php';
require_once 'includes/permissions.php';
require_once 'includes/organizzazione_bambini.php';
$f=(int)($_SESSION['id_famiglia_gestione']??0);$uid=(int)($_SESSION['utente_id']??0);
if(!$f||!$uid||!has_permission($conn,'page:turni.php','view')||!gf_b_rows($conn,'SELECT id_u2f FROM utenti2famiglie WHERE id_famiglia=? AND id_utente=?','ii',$f,$uid)){http_response_code(403);exit('Accesso negato');}
require_once __DIR__.'/includes/turni_google_config.php';
$manage=has_permission($conn,'table:turni_calendario','update');
$_SESSION['bambini_csrf']=$_SESSION['bambini_csrf']??bin2hex(random_bytes(32));
header('Cache-Control: no-store');
include 'includes/header.php';
$today=new DateTimeImmutable('today',new DateTimeZone('Europe/Rome'));
$week=isset($_GET['avvisi'])?$today:$today->modify('monday this week');
$end=$week->modify(isset($_GET['avvisi'])?'+60 days':'+6 days');
?>
<style>
#bambiniApp [hidden]{display:none!important}
#bambiniApp .b-toolbar{display:flex;align-items:center;gap:.35rem;flex-wrap:wrap}
#bambiniApp .b-range{flex:1;min-width:0;text-align:center;font-size:.85rem;font-weight:600}
#bambiniApp .b-panel{border:1px solid var(--bs-border-color-translucent);border-radius:.5rem;padding:.4rem .65rem}
#bambiniApp .b-panel>summary{cursor:pointer;font-size:.88rem;font-weight:600}
#bambiniApp .b-date-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.5rem}
#bambiniApp input[type=date]{min-width:0;width:100%}
#bambiniApp .b-icon{width:2.1rem;min-height:2.1rem;padding:.25rem;flex-shrink:0}
#bambiniApp .b-coverage{max-width:100%;white-space:normal;text-align:left;overflow-wrap:anywhere;font-weight:600}
#bambiniApp .b-day{overflow-wrap:anywhere}
#bambiniApp .b-detail{color:var(--text-color);background:var(--bg-color);border:1px solid var(--bs-border-color);border-radius:.75rem;width:min(34rem,calc(100% - 1.5rem));max-height:85vh;overflow:auto;padding:1rem}
#bambiniApp .b-detail::backdrop{background:rgba(0,0,0,.55)}
#bambiniApp .b-detail:focus{outline:none}
#bambiniApp .b-warning{color:var(--text-color);border-left:3px solid #d59a00;padding-left:.5rem}
  #turniNav {flex-wrap:nowrap; gap:.3rem; align-items:center;}
  #turniNav .btn {padding:.25rem .45rem; white-space:nowrap; flex-shrink:0;}
  @media(max-width:380px){#turniNav .btn{font-size:.78rem;padding:.25rem .35rem;}}
</style>
<nav id="turniNav" class="d-flex my-2"><a class="btn btn-sm btn-outline-light" href="turni.php">Turni</a><span class="btn btn-sm btn-light" aria-current="page">Bambini</span></nav>
<div class="container-fluid pb-4" id="bambiniApp" data-csrf="<?= htmlspecialchars($_SESSION['bambini_csrf'],ENT_QUOTES) ?>" data-manage="<?= $manage?'1':'0' ?>">
  <div class="b-toolbar mb-1">
    <button class="btn btn-sm btn-outline-light b-icon" id="bPrev" type="button" aria-label="Settimana precedente" title="Settimana precedente"><i class="bi bi-chevron-left" aria-hidden="true"></i></button>
    <span class="b-range" id="bRange"></span>
    <button class="btn btn-sm btn-outline-light b-icon" id="bNext" type="button" aria-label="Settimana successiva" title="Settimana successiva"><i class="bi bi-chevron-right" aria-hidden="true"></i></button>
  </div>
  <details class="b-panel mb-1" id="bFilters">
    <summary><i class="bi bi-sliders me-1" aria-hidden="true"></i>Filtri e riepilogo</summary>
    <div class="b-date-fields mt-2">
      <div><label class="small" for="bFrom">Dal</label><input class="form-control form-control-sm" type="date" id="bFrom" value="<?= $week->format('Y-m-d') ?>"></div>
      <div><label class="small" for="bTo">Al</label><input class="form-control form-control-sm" type="date" id="bTo" value="<?= $end->format('Y-m-d') ?>"></div>
    </div>
    <div class="d-flex flex-wrap gap-2 mt-2">
      <button class="btn btn-sm btn-outline-light" id="bLoad" type="button">Mostra</button>
      <button class="btn btn-sm btn-outline-light" id="bCopy" type="button">Copia riepilogo</button>
    </div>
    <div id="bPeriods" class="mt-2"></div>
  </details>
  <div id="bStatus" role="status" class="small mb-2"></div>
  <details id="bPushPanel" class="b-panel mb-2" hidden>
    <summary><i class="bi bi-bell me-1" aria-hidden="true"></i>Notifiche sul telefono</summary>
    <div class="d-flex flex-wrap gap-2 mt-2"><button type="button" class="btn btn-sm btn-outline-light" id="bPushOn">Attiva su questo dispositivo</button><button type="button" class="btn btn-sm btn-outline-light" id="bPushOff">Disattiva</button></div>
    <div id="bPushStatus" role="status" class="small mt-1"></div>
  </details>
  <?php if($manage): ?>
  <details class="b-panel mb-2" id="bManage">
    <summary><i class="bi bi-gear me-1" aria-hidden="true"></i>Gestisci pianificazione</summary>
  <details class="b-panel mt-2" id="bPlanPanel">
    <summary><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Aggiungi</summary>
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
  <details class="b-panel mt-2" id="bSchoolPanel" hidden>
    <summary class="fw-semibold">Orari scolastici</summary>
    <div id="bSchoolList" class="mt-2"></div>
    <form id="bSchoolForm" class="mt-3 border-top pt-3">
      <label for="bSchoolChild">Bambino</label><select class="form-select mb-2" id="bSchoolChild" required></select>
      <div class="b-date-fields"><div><label for="bSchoolFrom">Valido dal</label><input type="date" id="bSchoolFrom" class="form-control" required></div><div><label for="bSchoolTo">Al</label><input type="date" id="bSchoolTo" class="form-control" required></div></div>
      <fieldset class="mt-2"><legend class="fs-6">Giorni di scuola</legend><div class="d-flex flex-wrap gap-2" id="bSchoolDays"></div></fieldset>
      <div class="b-date-fields mt-2"><div><label for="bSchoolStart">Ingresso</label><input id="bSchoolStart" type="time" class="form-control" required></div><div><label for="bSchoolEnd">Uscita</label><input id="bSchoolEnd" type="time" class="form-control" required></div></div>
      <p class="small mt-2 mb-1">Verifica custodia prima e dopo la scuola dentro questa fascia. Le chiusure scolastiche registrate prevalgono sugli orari.</p>
      <div class="b-date-fields"><div><label for="bSchoolCareFrom">Dalle</label><input id="bSchoolCareFrom" class="form-control" value="00:00" maxlength="5" required></div><div><label for="bSchoolCareTo">Alle</label><input id="bSchoolCareTo" class="form-control" value="24:00" maxlength="5" required></div></div>
      <div class="d-flex gap-2 mt-3"><button type="submit" class="btn btn-primary">Anteprima</button><button type="button" class="btn btn-outline-light" id="bSchoolReset">Nuovo orario</button></div>
    </form>
  </details>
  <details class="b-panel mt-2" id="bAvailabilityPanel" hidden>
    <summary class="fw-semibold">Disponibilità ordinaria ed eccezioni</summary>
    <div id="bRules" class="mt-2"></div>
    <form id="bRuleForm" class="mt-3 border-top pt-3">
      <label for="bRuleKind">Tipo di disponibilità</label>
      <select class="form-select mb-2" id="bRuleKind"><option value="fissa">Regola ricorrente</option><option value="fuori_turno">Disponibile fuori turno (una persona)</option><option value="eccezione">Eccezione / ferie / indisponibilità</option></select>
      <label for="bRuleWho">Responsabile</label><select class="form-select mb-2" id="bRuleWho"></select>
      <div id="bRuleDates" class="row g-2">
        <div class="col-6"><label for="bRuleFrom" id="bRuleFromLabel">Valida dal</label><input id="bRuleFrom" type="date" class="form-control" required></div>
        <div class="col-6" id="bRuleToGroup" hidden><label for="bRuleTo">Al</label><input id="bRuleTo" type="date" class="form-control"></div>
      </div>
      <div class="d-flex flex-wrap gap-2 my-2" id="bRulePresets"><button type="button" class="btn btn-outline-light btn-sm" data-range="00:00,24:00">Tutto il giorno</button><button type="button" class="btn btn-outline-light btn-sm" data-range="00:00,07:00">Notte</button></div>
      <div class="row g-2"><div class="col-6"><label for="bRuleStart">Inizio</label><input id="bRuleStart" class="form-control" value="00:00" maxlength="5"></div><div class="col-6"><label for="bRuleEnd">Fine</label><input id="bRuleEnd" class="form-control" value="24:00" maxlength="5"></div></div>
      <fieldset id="bRuleDaysGroup" class="mt-2"><legend class="fs-6">Giorni della settimana</legend><div class="d-flex flex-wrap gap-2" id="bRuleDays"></div></fieldset>
      <div id="bShiftConfig" hidden class="mt-2">
        <p class="small">Associa i tipi di turno a lavoro o riposo. Turni mancanti, non classificati o senza orari validi non implicano disponibilità.</p>
        <div id="bShiftTypes"></div>
        <div class="row g-2 mt-1"><div class="col-6"><label for="bBefore">Margine prima (min)</label><input type="number" min="0" max="180" id="bBefore" value="0" class="form-control"></div><div class="col-6"><label for="bAfter">Margine dopo (min)</label><input type="number" min="0" max="180" id="bAfter" value="0" class="form-control"></div></div>
      </div>
      <div id="bExceptionConfig" hidden class="mt-2"><label for="bAvailability">Disponibilità</label><select class="form-select" id="bAvailability"><option value="indisponibile">Indisponibile</option><option value="disponibile">Disponibile</option></select><label for="bRuleNote" class="mt-2">Note</label><input id="bRuleNote" class="form-control" maxlength="500"></div>
      <div class="d-flex gap-2 mt-3"><button type="submit" class="btn btn-primary">Anteprima</button><button type="button" id="bRuleReset" class="btn btn-outline-light">Nuova regola</button></div>
    </form>
  </details>
  </details>
  <div id="bPreview" class="card bg-dark text-white p-3 mb-2" hidden></div>
  <?php endif; ?>
  <div id="bDays"></div>
  <dialog id="bCoverageDetail" class="b-detail" aria-labelledby="bDetailTitle">
    <div class="d-flex align-items-center justify-content-between gap-2 mb-2"><h2 id="bDetailTitle" class="h6 mb-0"></h2><button type="button" id="bDetailClose" class="btn btn-sm btn-outline-light b-icon" aria-label="Chiudi dettaglio"><i class="bi bi-x-lg" aria-hidden="true"></i></button></div>
    <div id="bDetailBody"></div>
  </dialog>
</div>
<script src="js/organizzazione_bambini.js?v=<?= hash_file('sha256',__DIR__.'/js/organizzazione_bambini.js') ?>"></script>
<?php include 'includes/footer.php'; ?>
