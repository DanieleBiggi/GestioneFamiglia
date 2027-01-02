<?php include 'includes/session_check.php'; ?>
<?php
include 'includes/db.php';
require_once 'includes/permissions.php';
if (!has_permission($conn, 'page:index.php', 'view')) { http_response_code(403); exit('Accesso negato'); }
require_once 'includes/home_dashboard.php';
include 'includes/header.php';

$idFamiglia = (int)($_SESSION['id_famiglia_gestione'] ?? 0);
$today = new DateTimeImmutable('today', new DateTimeZone('Europe/Rome'));
$canCalendar = has_permission($conn, 'page:turni.php', 'view');
$canEvents = has_permission($conn, 'page:eventi.php', 'view');
$canDinner = has_permission($conn, 'page:menu_cene.php', 'view') && has_permission($conn, 'ajax:get_menu_cene', 'view');
$canShoppingCount = has_permission($conn, 'page:lista_spesa.php', 'view') && has_permission($conn, 'ajax:get_lista_spesa', 'view');
$agenda = [];
$childcare = null;
$shiftSyncError = null;
$agendaUnavailable = false;
$dinner = ['text' => '', 'source' => 'none', 'note' => ''];
$pendingShopping = null;
// Un errore in un singolo servizio non deve rendere la home inutilizzabile.
if ($idFamiglia > 0) {
    if ($canEvents || $canCalendar) {
        try { $agenda = home_dashboard_events($conn, $idFamiglia, $today); }
        catch (Throwable $e) { $agendaUnavailable = true; error_log('Home eventi: ' . $e->getMessage()); }
    }
    if ($canCalendar) {
        try {
            require_once __DIR__.'/includes/turni_google_config.php';
            if(gf_turni_google_enabled($idFamiglia))$shiftSyncError=gf_turni_google_status($conn,$idFamiglia)['error'];
        }catch(Throwable $e){error_log('Home stato turni: '.get_class($e));}
        try { $agenda = array_merge($agenda, home_dashboard_shifts($conn, $idFamiglia, $today)); }
        catch (Throwable $e) { $agendaUnavailable = true; error_log('Home turni: ' . $e->getMessage()); }
    }
    if ($canCalendar) {
        try {
            require_once __DIR__.'/includes/organizzazione_bambini.php';
            if(gf_b_rows($conn,'SELECT id_u2f FROM utenti2famiglie WHERE id_famiglia=? AND id_utente=?','ii',$idFamiglia,(int)($_SESSION['utente_id']??0)))
                $childcare=home_dashboard_childcare($conn,$idFamiglia,$today);
        } catch(Throwable $e) { error_log('Home organizzazione bambini: '.get_class($e)); }
    }
    $agenda = home_dashboard_sort($agenda);
    if ($canDinner) {
        try { $dinner = home_dashboard_dinner($conn, $idFamiglia, $today); }
        catch (Throwable $e) { $dinner['source'] = 'error'; error_log('Home menu: ' . $e->getMessage()); }
    }
    if ($canShoppingCount) {
        try { $pendingShopping = home_dashboard_pending_shopping($conn, $idFamiglia); }
        catch (Throwable $e) { error_log('Home spesa: ' . $e->getMessage()); }
    }
}
$calendarHref = $canCalendar ? 'turni.php' : 'eventi.php';
$menuWeek = menu_cene_week_start((int)$today->format('N') > 5 && $dinner['source']!=='saved' ? $today->modify('next monday') : $today)->format('Y-m-d');


$utilityServices = [
    [
        'href' => 'aggiungi_compensazione.php',
        'icon' => 'bi-arrow-down-circle',
        'label' => 'Aggiungi compensazione',
        'permission' => 'page:index.php-movimenti',
        'show_in_modal' => false,
    ],
    [
        'href' => 'turni.php',
        'icon' => 'bi-calendar-week',
        'label' => 'Turni',
        'permission' => 'page:turni.php',
        'show_in_modal' => true,
        'always_show_in_modal' => true,
    ],
    [
        'href' => 'upload_movimenti.php',
        'icon' => 'bi-cloud-upload',
        'label' => 'Carica file',
        'permission' => 'page:index.php-movimenti',
        'show_in_modal' => true,
    ],
    [
        'href' => 'tutti_movimenti.php',
        'desktop_href' => 'tutti_movimenti_gestione.php',
        'icon' => 'bi-list-ul',
        'label' => 'Movimenti bancari',
        'permission' => 'page:index.php-movimenti',
        'show_in_modal' => true,
    ],
    [
        'href' => 'aggiungi_uscita.php',
        'icon' => 'bi-arrow-up-circle',
        'label' => 'Aggiungi uscita',
        'permission' => 'page:aggiungi_uscita.php',
        'show_in_modal' => true,
    ],
    [
        'href' => 'password.php',
        'icon' => 'bi-shield-lock',
        'label' => 'Siti e password',
        'permission' => 'page:password.php',
        'show_in_modal' => true,
    ],
    [
        'href' => 'budget_dashboard.php',
        'icon' => 'bi-wallet2',
        'label' => 'Budget',
        'permission' => 'page:budget.php',
        'show_in_modal' => true,
    ],
    [
        'href' => 'mezzi.php',
        'icon' => 'bi-truck',
        'label' => 'Mezzi',
        'permission' => 'page:mezzi.php',
        'show_in_modal' => true,
    ],
    [
        'href' => 'eventi.php',
        'icon' => 'bi-calendar-event',
        'label' => 'Eventi',
        'permission' => 'page:eventi.php',
        'show_in_modal' => true,
    ],
    [
        'href' => 'menu_cene.php',
        'icon' => 'bi-egg-fried',
        'label' => 'Menù settimanale',
        'permission' => 'page:menu_cene.php',
        'show_in_modal' => true,
    ],
    [
        'href' => 'lista_spesa.php',
        'icon' => 'bi-cart',
        'label' => 'Lista spesa',
        'permission' => 'page:lista_spesa.php',
        'show_in_modal' => true,
    ],
    [
        'href' => 'storia.php',
        'icon' => 'bi-clock-history',
        'label' => 'Storia',
        'permission' => 'page:storia.php',
        'show_in_modal' => true,
    ],
    [
        'href' => 'film.php',
        'icon' => 'bi-film',
        'label' => 'Film',
        'permission' => 'page:film.php',
        'show_in_modal' => true,
    ],
    [
        'href' => 'vacanze_lista.php',
        'icon' => 'bi-airplane',
        'label' => 'Vacanze',
        'permission' => 'page:vacanze.php',
        'show_in_modal' => true,
    ],
    [
        'href' => 'ocr_caricamenti_scontrini.php',
        'icon' => 'bi-receipt',
        'label' => 'Scontrini',
        'permission' => 'page:ocr_caricamenti_scontrini.php',
        'show_in_modal' => true,
    ],
    [
        'href' => 'upload.php',
        'icon' => 'bi-cloud-upload',
        'label' => 'Upload',
        'permission' => 'page:upload.php',
        'show_in_modal' => true,
    ],
    [
        'href' => 'etichette_lista.php',
        'icon' => 'bi-tags',
        'label' => 'Etichette',
        'permission' => 'page:etichette_lista.php',
        'show_in_modal' => true,
        'condition' => function () use ($idFamiglia) {
            return (int) $idFamiglia === 1;
        },
    ],
];

$availableUtilities = array_values(array_filter($utilityServices, function ($utility) use ($conn) {
    if (isset($utility['condition']) && is_callable($utility['condition']) && !$utility['condition']()) {
        return false;
    }

    if (!empty($utility['permission']) && !has_permission($conn, $utility['permission'], 'view')) {
        return false;
    }

    return true;
}));

// Funzioni più usate: manteniamo un ordine esplicito, indipendente dall'ordine
// dell'elenco completo, così la home può evolvere senza alterare il menu "Altro".
$homeUtilityHrefs = [
    'aggiungi_compensazione.php',
    'menu_cene.php',
    'lista_spesa.php',
    'budget_dashboard.php',
    'password.php',
    'film.php',
];

$utilitiesByHref = [];
foreach ($availableUtilities as $utility) {
    $utilitiesByHref[$utility['href']] = $utility;
}

$firstUtilities = [];
foreach ($homeUtilityHrefs as $href) {
    if (isset($utilitiesByHref[$href])) {
        $firstUtilities[] = $utilitiesByHref[$href];
    }
}

$firstUtilityHrefs = array_column($firstUtilities, 'href');
$remainingUtilities = array_values(array_filter($availableUtilities, function ($utility) use ($firstUtilityHrefs) {
    if (!($utility['show_in_modal'] ?? true)) {
        return false;
    }

    if (!empty($utility['always_show_in_modal'])) {
        return true;
    }

    return !in_array($utility['href'], $firstUtilityHrefs, true);
}));

$hasAdditionalUtilities = !empty($remainingUtilities);

$renderUtilityGrid = function () use ($firstUtilities, $hasAdditionalUtilities, $pendingShopping) {
    if (empty($firstUtilities) && !$hasAdditionalUtilities) {
        return;
    }
    ?>
    <div class="row text-center g-3 mb-2">
      <?php foreach ($firstUtilities as $utility): ?>
        <div class="col-4 col-md-2">
          <a href="<?= htmlspecialchars($utility['href'], ENT_QUOTES, 'UTF-8') ?>" class="text-decoration-none text-white">
            <div class="badge-etichetta rounded-circle d-flex align-items-center justify-content-center mx-auto mb-1 position-relative"
                 style="width:50px;height:50px">
              <i class="bi <?= htmlspecialchars($utility['icon'], ENT_QUOTES, 'UTF-8') ?> fs-4" aria-hidden="true"></i>
              <?php if ($utility['href'] === 'lista_spesa.php' && $pendingShopping !== null && $pendingShopping > 0): ?>
                <span id="homeShoppingCount" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-primary">
                  <?= $pendingShopping ?><span class="visually-hidden"> prodotti da acquistare</span>
                </span>
              <?php endif; ?>
            </div>
            <div class="small"><?= htmlspecialchars($utility['label'], ENT_QUOTES, 'UTF-8') ?></div>
          </a>
        </div>
      <?php endforeach; ?>
    </div>
    <?php if ($hasAdditionalUtilities): ?>
      <div class="text-center mb-3">
        <button type="button" class="btn btn-sm btn-outline-light" data-bs-toggle="modal" data-bs-target="#altroModal">
          <i class="bi bi-three-dots me-1"></i>Altre funzioni
        </button>
      </div>
    <?php endif; ?>
    <?php
};

?>
<style>
  .home-dashboard-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: .75rem;
    align-items: stretch;
  }
  .home-dashboard-card { min-width: 0; overflow-wrap: anywhere; }
  .home-dashboard-title { font-size: 1rem; line-height: 1.25; }
  .home-dashboard-entry + .home-dashboard-entry { border-top: 1px solid var(--bs-border-color-translucent); }
  .home-dashboard-dinner { white-space: pre-line; }
  .home-dashboard-card a.home-dashboard-link { color: inherit; text-decoration: underline; text-underline-offset: .15em; }
  @media (max-width: 340px) {
    .home-dashboard-grid { grid-template-columns: minmax(0,1fr); }
  }
  @media (min-width: 341px) {
    .home-dashboard-grid > :only-child { grid-column: 1 / -1; }
  }
</style>
<?php if ($idFamiglia > 0 && ($canCalendar || $canEvents || $canDinner)): ?>
<section id="homeDashboard" class="mb-4" aria-labelledby="homeToday">
  <h1 id="homeToday" class="h5 mb-3"><?= htmlspecialchars(home_dashboard_day_label($today), ENT_QUOTES, 'UTF-8') ?></h1>
  <?php if($shiftSyncError): ?><div class="alert alert-warning py-2 small" role="status"><strong>Sincronizzazione turni bloccata.</strong> <?= htmlspecialchars($shiftSyncError,ENT_QUOTES,'UTF-8') ?> <a href="turni.php" class="alert-link">Apri Turni</a></div><?php endif; ?>
  <div class="home-dashboard-grid">
    <?php if ($canCalendar || $canEvents): ?>
      <section id="homeAgenda" class="home-dashboard-card card bg-dark text-white border-secondary rounded-3">
        <div class="card-body p-2 p-sm-3 d-flex flex-column">
          <h2 class="home-dashboard-title fw-semibold mb-2"><i class="bi bi-calendar-event me-1" aria-hidden="true"></i>Impegni di oggi</h2>
          <?php if (!$agenda && !$agendaUnavailable): ?>
            <p class="small mb-2">Nessun impegno in programma.</p>
          <?php endif; ?>
          <?php foreach (array_slice($agenda, 0, 5) as $entry): ?>
            <div class="home-dashboard-entry py-2">
              <div class="small opacity-75"><?= htmlspecialchars($entry['time'], ENT_QUOTES, 'UTF-8') ?></div>
              <div class="small fw-semibold">
                <?php if ($entry['kind'] === 'shift'): ?><i class="bi bi-clock me-1" aria-label="Turno"></i><?php endif; ?>
                <?= htmlspecialchars($entry['title'], ENT_QUOTES, 'UTF-8') ?>
              </div>
            </div>
          <?php endforeach; ?>
          <?php if (count($agenda) > 5): ?><p class="small mb-2">+<?= count($agenda) - 5 ?> altri impegni</p><?php endif; ?>
          <?php if ($agendaUnavailable): ?><p class="small mb-2">Alcuni impegni non disponibili.</p><?php endif; ?>
          <?php if ($childcare && ($childcare['oggi'] || $childcare['periodi'] || $childcare['prossima'] || $childcare['avvisi'] || $childcare['coperture_da_rivedere'] || $childcare['variazioni'] || $childcare['sync_stale'])): ?>
            <div class="border-top mt-2 pt-2">
              <h3 class="h6">Bambini</h3>
              <?php foreach($childcare['periodi'] as $period): ?><div class="small opacity-75"><?= htmlspecialchars($period,ENT_QUOTES,'UTF-8') ?></div><?php endforeach; ?>
              <?php
                $careConfirmed = array_values(array_unique(array_column(array_filter($childcare['oggi'], static fn($a) => $a['stato'] !== 'da_confermare'), 'responsabile')));
                $carePending = (bool)array_filter($childcare['oggi'], static fn($a) => $a['stato'] === 'da_confermare');
                $careGapToday = $childcare['gap_today'];
                $careCovered = $childcare['periodi'] && !$careGapToday && !$carePending && !array_filter($childcare['avvisi'],fn($a)=>$a['giorno']===$today->format('Y-m-d')) && $careConfirmed;
              ?>
              <?php if ($careConfirmed): ?>
                <div class="small py-1"><span class="<?= $careCovered ? 'badge text-bg-success text-wrap' : '' ?>"><?= htmlspecialchars(implode(', ', $careConfirmed), ENT_QUOTES, 'UTF-8') ?></span></div>
              <?php endif; ?>
              <?php if ($carePending): ?><div class="small">Assegnazione da confermare</div><?php endif; ?>
              <?php foreach(array_slice($childcare['avvisi'],0,2) as $avviso): ?><div class="small text-warning">Assegnazione da verificare: <?= htmlspecialchars(home_dashboard_short_date($avviso['giorno']).' · '.$avviso['nome'].' '.$avviso['inizio'].'–'.$avviso['fine'],ENT_QUOTES,'UTF-8') ?></div><?php endforeach; ?>
              <?php if($childcare['prossima']): $gap=$childcare['prossima']; ?>
                <div class="small text-warning"><?= $gap['motivo']==='orari_scuola_non_configurati'?'Verificare orari scuola:':($gap['motivo']==='disponibilita_non_verificata'?'Disponibilità da verificare:':'Da organizzare:') ?> <?= htmlspecialchars(home_dashboard_short_date($gap['giorno']).' · '.$gap['nome'].' '.$gap['inizio'].'–'.$gap['fine'],ENT_QUOTES,'UTF-8') ?></div>
              <?php endif; ?>
              <?php if($childcare['gap_count']>1): ?><div class="small text-warning"><?= (int)$childcare['gap_count'] ?> fasce da verificare nei prossimi 60 giorni</div><?php endif; ?>
              <?php foreach(array_slice($childcare['coperture_da_rivedere'],0,2) as $review): ?><div class="small text-warning">Copertura da rivedere: <?= htmlspecialchars(home_dashboard_short_date($review['giorno']).' · '.$review['responsabile'].' · '.$review['nome'].' '.$review['inizio'].'–'.$review['fine'],ENT_QUOTES,'UTF-8') ?></div><?php endforeach; ?>
              <?php if($childcare['variazioni']): ?><div class="small text-warning"><?= count($childcare['variazioni']) ?> variazioni turni da leggere</div><?php endif; ?>
              <?php if($childcare['sync_stale']&&!$shiftSyncError): ?><div class="small text-warning">Turni Google non aggiornati: aggiornare per verificare la copertura.</div><?php endif; ?>
              <a class="small home-dashboard-link" href="organizzazione_bambini.php?avvisi=1">Apri organizzazione bambini</a>
            </div>
          <?php endif; ?>
          <a class="small mt-auto pt-2 home-dashboard-link" href="<?= $calendarHref ?>">Apri calendario <i class="bi bi-chevron-right" aria-hidden="true"></i></a>
        </div>
      </section>
    <?php endif; ?>
    <?php if ($canDinner): ?>
      <section id="homeDinner" class="home-dashboard-card card bg-dark text-white border-secondary rounded-3">
        <div class="card-body p-2 p-sm-3 d-flex flex-column">
          <h2 class="home-dashboard-title fw-semibold mb-2"><i class="bi bi-egg-fried me-1" aria-hidden="true"></i>A tavola</h2>
          <div class="small opacity-75 mb-1">Cena</div>
          <?php if ($dinner['text'] !== ''): ?>
            <div class="home-dashboard-dinner fw-semibold mb-2"><?= htmlspecialchars($dinner['text'], ENT_QUOTES, 'UTF-8') ?></div>
            <?php if ($dinner['source'] === 'master'): ?><p class="small opacity-75 mb-2">Prevista dal master</p><?php endif; ?>
          <?php elseif ($dinner['source'] === 'error'): ?>
            <p class="small mb-2">Menù non disponibile.</p>
          <?php else: ?>
            <p class="small mb-2">Nessuna cena programmata per oggi.</p>
          <?php endif; ?>
          <?php if ($dinner['note'] !== ''): ?>
            <div class="small border-top pt-2 mb-2 home-dashboard-dinner"><strong>Nota:</strong> <?= htmlspecialchars($dinner['note'], ENT_QUOTES, 'UTF-8') ?></div>
          <?php endif; ?>
          <a class="small mt-auto pt-2 home-dashboard-link" href="menu_cene.php" data-week-start="<?= $menuWeek ?>" onclick="window.GestioneMenuWeek?.set(this.dataset.weekStart)">Apri menù <i class="bi bi-chevron-right" aria-hidden="true"></i></a>
        </div>
      </section>
    <?php endif; ?>
  </div>
</section>
<?php if ($canDinner): ?>
<script src="js/menu_week_shared.js?v=<?= hash_file('sha256', __DIR__ . '/js/menu_week_shared.js') ?>"></script>
<?php endif; ?>
<?php endif; ?>

<?php $renderUtilityGrid(); ?>
<?php if (empty($firstUtilities) && !$hasAdditionalUtilities): ?>
  <p class="text-center text-muted">Nessun servizio disponibile.</p>
<?php endif; ?>

<?php if (!empty($remainingUtilities) && $hasAdditionalUtilities): ?>
<div class="modal fade" id="altroModal" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content bg-dark text-white">
      <div class="modal-header">
        <h5 class="modal-title">Altre funzioni</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="d-grid gap-2">
          <?php foreach ($remainingUtilities as $utility): ?>
          <?php if (isset($utility['desktop_href'])): ?>
            <?php foreach ([[$utility['href'], 'd-flex d-md-none'], [$utility['desktop_href'], 'd-none d-md-flex']] as [$href, $visibility]): ?>
              <a href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline-light w-100 text-start align-items-center <?= $visibility ?>">
                <i class="bi <?= htmlspecialchars($utility['icon'], ENT_QUOTES, 'UTF-8') ?> me-2" aria-hidden="true"></i><?= htmlspecialchars($utility['label'], ENT_QUOTES, 'UTF-8') ?>
              </a>
            <?php endforeach; ?>
          <?php else: ?>
            <a href="<?= htmlspecialchars($utility['href'], ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline-light w-100 text-start d-flex align-items-center">
              <i class="bi <?= htmlspecialchars($utility['icon'], ENT_QUOTES, 'UTF-8') ?> me-2" aria-hidden="true"></i><?= htmlspecialchars($utility['label'], ENT_QUOTES, 'UTF-8') ?>
            </a>
          <?php endif; ?>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Chiudi</button>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<?php include 'includes/footer.php'; ?>
