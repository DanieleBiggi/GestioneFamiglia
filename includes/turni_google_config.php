<?php
require_once __DIR__.'/turni_google_avvisi_sync.php';
// The deployment-specific configuration is ignored by Git (config/*).
function gf_turni_google_config(): array {
    $file = __DIR__.'/../config/turni_google.php';
    if (!is_file($file)) return [];
    $config = require $file;
    if (!is_array($config)) throw new RuntimeException('Configurazione turni non valida');
    return $config;
}
function gf_turni_google_enabled(int $family): bool {
    $config = gf_turni_google_config();
    return ($config['mode'] ?? 'manual') === 'google' && $family > 0 && (int)($config['family_id'] ?? 0) === $family;
}
function gf_turni_google_status(mysqli $db, int $family): array {
    $incident=gf_tga_read($db,$family);
    $empty = ['last_success_at'=>null,'label'=>'Mai','from'=>null,'to'=>null,'stale'=>true,'error'=>$incident['motivo']??null];
    try {
        $q = $db->prepare('SELECT last_success_at, period_from, period_to, source_hash FROM turni_google_state WHERE id_famiglia=?');
        $q->bind_param('i',$family); $q->execute(); $row=$q->get_result()->fetch_assoc(); $q->close();
        if (!$row || !$row['last_success_at']) return $empty;
        $utc=new DateTimeImmutable($row['last_success_at'],new DateTimeZone('UTC'));
        return ['last_success_at'=>$utc->format(DATE_ATOM),
            'label'=>$utc->setTimezone(new DateTimeZone('Europe/Rome'))->format('d/m H:i'),
            'from'=>$row['period_from'],'to'=>$row['period_to'],
            'error'=>$incident['motivo']??null,
            'stale'=>$incident!==null || time()-$utc->getTimestamp()>3600 || $row['source_hash']!==hash('sha256',json_encode([gf_turni_google_config()['calendar_id']??'',gf_turni_google_config()['types']??[]],JSON_THROW_ON_ERROR))];
    } catch (Throwable $e) { return $empty; }
}
