<?php
// Aruba scheduled PHP script. No public HTTP entry point, session or user input.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../includes/turni_google_sync.php';
try{
    $config=gf_turni_google_config();
    $family=(int)($config['family_id']??0);
    if(!gf_turni_google_enabled($family)){echo "Modalità Google disattivata\n";exit(0);}
    require_once __DIR__.'/../includes/db.php';
    $result=gf_tg_run($conn,$family);
    if(!empty($result['preview'])){fwrite(STDERR,"Anteprima da confermare dalla pagina Turni\n");exit(2);}
    echo json_encode($result,JSON_THROW_ON_ERROR)."\n";
}catch(Throwable $e){fwrite(STDERR,"Sincronizzazione turni non riuscita: ".$e->getMessage()."\n");exit(1);}
