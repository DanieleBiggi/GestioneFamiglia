<?php
require_once __DIR__.'/../includes/turni_google_sync.php';
function check($condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function shift(string $id,string $date,int $type=1):array{return ['google_calendar_eventid'=>$id,'data'=>$date,'id_tipo'=>$type,'ora_inizio'=>'07:00:00','ora_fine'=>'14:12:00'];}
function local(int $id,array $r):array{return ['id'=>$id,'note'=>'nota','id_utenti_bambini'=>'2']+$r;}
function throws(callable $fn):void{$failed=false;try{$fn();}catch(Throwable $e){$failed=true;}check($failed,'Attesa eccezione');}
[$from,$until]=gf_tg_window(new DateTimeImmutable('2026-12-27T18:00:00+01:00'));
check($from->format('Y-m-d')==='2026-12-01'&&$until->format('Y-m-d')==='2027-03-01','Finestra');
$r=shift('google1','2026-12-30');$l=local(5,shift('','2026-12-30'));
$p=gf_tg_plan([$l],[$r]);check(count($p['update'])===1&&!$p['insert']&&!$p['delete'],'Adotta esistente');
check($p['update'][0]['before']['note']==='nota','Preserva nota');
$p=gf_tg_plan([local(5,$r)],[$r]);check(!$p['insert']&&!$p['update']&&!$p['delete'],'Idempotenza');
$p=gf_tg_plan([local(5,$r)],[shift('google1','2027-01-03')]);check(count($p['update'])===1&&!$p['insert']&&!$p['delete'],'Spostamento');
$p=gf_tg_plan([local(5,$r)],[]);check(count($p['delete'])===1,'Cancellazione');
throws(fn()=>gf_tg_plan([$l,local(6,shift('','2026-12-30'))],[$r]));
throws(fn()=>gf_tg_plan([local(5,$r),local(6,$r)],[$r]));
throws(fn()=>gf_tg_plan([],[$r,$r]));
$old=shift('old','2026-12-30',2);$old['ora_inizio']='12:30:00';$old['ora_fine']='19:42:00';
$new=shift('new','2026-12-30',1);$new['ora_fine']='13:45:00';
$c=gf_tgv_diff([$old],[$new],'2026-12-01','2026-12-31');
check(count($c)===1&&$c[0]['tipo_variazione']==='modifica'&&$c[0]['dopo'][0]['ora_fine']==='13:45:00','Cambio tipo e orari con nuovo ID Google');
check(!gf_tgv_diff([$new],[array_replace($new,['google_calendar_eventid'=>'another'])],'2026-12-01','2026-12-31'),'Nuovo ID a parità di turno non genera avviso');
check(!gf_tgv_diff([$old],[$new],'2027-01-01','2027-01-31'),'Non registra giorni fuori baseline');
check(count(gf_tgv_diff([$new],[],'2026-12-01','2026-12-31'))===1,'Rimozione turno');
$schema=getenv('GF_TG_TEST_DB');
if($schema){
    check($schema==='turni_google_test','Usare solo DB test dedicato');
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    $db=new mysqli('127.0.0.1','root','test',$schema,3306);
    check((int)$db->query('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetch_assoc()['n']===0,'Schema deve essere vuoto');
    $dir=__DIR__.'/../config';if(!is_dir($dir))mkdir($dir);
    $file=$dir.'/turni_google.php';check(!file_exists($file),'Non sovrascrivere configurazione esistente');
    file_put_contents($file,"<?php return ['mode'=>'google','family_id'=>1,'calendar_id'=>'test','types'=>['Matt'=>1]];");
    try{
        $db->query("CREATE TABLE turni_tipi (id INT PRIMARY KEY, attivo INT, ora_inizio TIME, ora_fine TIME, descrizione VARCHAR(80))");
        $db->query("INSERT INTO turni_tipi VALUES (1,1,'07:00','14:12','Mattina')");
        $db->query("CREATE TABLE turni_calendario (id INT AUTO_INCREMENT PRIMARY KEY,id_famiglia INT,data DATE,id_tipo INT,ora_inizio TIME,ora_fine TIME,google_calendar_eventid VARCHAR(255),id_utenti_bambini VARCHAR(255),note TEXT,aggiornato_il DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,data_ultima_sincronizzazione DATETIME) ENGINE=MyISAM");
        $db->multi_query(file_get_contents(__DIR__.'/../sql/migrations/20261227_turni_google.sql'));
        do{if($result=$db->store_result())$result->free();}while($db->more_results()&&$db->next_result());
        $db->multi_query(file_get_contents(__DIR__.'/../sql/migrations/20261229_turni_google_variazioni.sql'));
        do{if($result=$db->store_result())$result->free();}while($db->more_results()&&$db->next_result());
        [$f,$u]=gf_tg_window();$day=$f->modify('+3 days')->format('Y-m-d');$day2=$f->modify('+4 days')->format('Y-m-d');
        $db->query("INSERT INTO turni_calendario (id_famiglia,data,id_tipo,ora_inizio,ora_fine,note,id_utenti_bambini) VALUES (1,'$day',1,'07:00','14:12','conserva','2'),(2,'$day',1,'07:00','14:12','altra famiglia','3')");
        $remote=[shift('g1',$day),shift('g2',$day2)];
        $reader=function()use(&$remote){return $remote;};
        $a=gf_tg_run($db,1,'auto',null,$reader);check($a['preview'],'Prima importazione bloccata');
        check((int)$db->query('SELECT COUNT(*) AS n FROM turni_calendario')->fetch_assoc()['n']===2,'Anteprima senza scritture');
        $a=gf_tg_run($db,1,'preview',null,$reader);
        throws(fn()=>gf_tg_run($db,1,'confirm','invalid',$reader));
        $b=gf_tg_run($db,1,'confirm',$a['hash'],$reader);check($b['success']&&!empty($b['status']['last_success_at']),'Importazione');
        check($db->query("SELECT note FROM turni_calendario WHERE google_calendar_eventid='g1'")->fetch_assoc()['note']==='conserva','Nota mantenuta');
        $b=gf_tg_run($db,1,'auto',null,$reader);check(array_sum($b['summary'])===0,'Idempotenza DB');
        check(!gf_tgv_read($db,1,$day,$day2),'Prima importazione senza avvisi');
        $remote[0]['ora_fine']='13:45:00';
        $b=gf_tg_run($db,1,'auto',null,$reader);check($b['summary']['update']===1,'Aggiornamento orario');
        $changes=gf_tgv_read($db,1,$day,$day2,true);check(count($changes)===1,'Un avviso');
        gf_tg_run($db,1,'auto',null,$reader);check(count(gf_tgv_read($db,1,$day,$day2,true))===1,'Nessun duplicato');
        check(!gf_tgv_ack($db,2,(int)$changes[0]['id']),'Presa visione altra famiglia negata');
        check(gf_tgv_ack($db,1,(int)$changes[0]['id'])&&!gf_tgv_read($db,1,$day,$day2,true),'Presa visione');
        $remote=[shift('g2',$day2)];$b=gf_tg_run($db,1,'auto',null,$reader);check($b['summary']['delete']===1,'Rimozione');
        check((int)$db->query('SELECT COUNT(*) n FROM turni_google_archive')->fetch_assoc()['n']===1,'Archivio');
        check((int)$db->query('SELECT COUNT(*) n FROM turni_calendario WHERE id_famiglia=2')->fetch_assoc()['n']===1,'Isolamento famiglia');
        throws(fn()=>gf_tg_run($db,2,'auto',null,$reader));
        $before=gf_turni_google_status($db,1);
        throws(fn()=>gf_tg_run($db,1,'auto',null,fn()=>throw new RuntimeException('Google non disponibile')));
        check(gf_turni_google_status($db,1)===$before,'Errore conserva stato');
        $remote=[];$b=gf_tg_run($db,1,'auto',null,$reader);check($b['preview'],'Sorgente vuota protetta');
    }finally{unlink($file);}
}
echo "OK turni Google\n";
