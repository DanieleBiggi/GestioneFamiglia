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
$c=gf_tgv_diff([$old],[$new],'2026-12-01','2026-12-31',[1,2]);
check(count($c)===1&&$c[0]['tipo_variazione']==='modifica'&&$c[0]['dopo'][0]['ora_fine']==='13:45:00','Cambio tipo e orari con nuovo ID Google');
check(!gf_tgv_diff([$new],[array_replace($new,['google_calendar_eventid'=>'another'])],'2026-12-01','2026-12-31',[1,2]),'Nuovo ID a parità di turno non genera avviso');
check(!gf_tgv_diff([$old],[$new],'2027-01-01','2027-01-31',[1,2]),'Non registra giorni fuori baseline');
check(count(gf_tgv_diff([$new],[],'2026-12-01','2026-12-31',[1,2]))===1,'Rimozione turno');
// Only ordinary, valid timed shifts establish a monthly roster.
$types=[['id'=>6,'descrizione'=>'Matt'],['id'=>7,'descrizione'=>' POME '],['id'=>9,'descrizione'=>'Notte'],['id'=>1,'descrizione'=>'Corso'],['id'=>10,'descrizione'=>'Ferie']];
$ordinary=gf_tgp_ordinary_ids($types);
check($ordinary===[6,7,9],'Classificazione ordinari da anagrafica, non ID fissi');
$jan=shift('jan','2027-01-07',6);
$courseFeb=array_replace(shift('course-feb','2027-02-02',1),['ora_inizio'=>'00:00:00','ora_fine'=>'00:00:00']);
$courseMar=shift('course-mar','2027-03-02',1);
$invalid=array_replace(shift('invalid','2027-03-10',7),['ora_inizio'=>null]);
$night=array_replace(shift('night','2027-04-04',9),['ora_inizio'=>'22:00:00','ora_fine'=>'07:00:00']);
check(gf_tgp_planned_months([$jan,$courseFeb,$courseMar,$invalid,$night],$ordinary)===['2027-01','2027-04'],'Solo turni ordinari validi, incluso notturno, provano mese');
$firstFeb=shift('feb','2027-02-10',7);
$nextFeb=shift('feb2','2027-02-11',6);
$fromDate='2027-01-01';$toDate='2027-03-31';
check(!gf_tgv_diff([$jan,$courseFeb,$courseMar],[$jan,$courseFeb,$courseMar,$firstFeb,$nextFeb],$fromDate,$toDate,$ordinary),'Prima pubblicazione febbraio non genera variazioni anche se corsi preesistenti');
$changedJan=array_replace($jan,['ora_fine'=>'13:45:00']);
$diff=gf_tgv_diff([$jan,$courseFeb],[$changedJan,$courseFeb,$firstFeb],$fromDate,$toDate,$ordinary);
check(count($diff)===1&&$diff[0]['giorno']==='2027-01-07','Prima pubblicazione non nasconde modifiche in mese già pianificato');
$diff=gf_tgv_diff([$courseFeb,$firstFeb],[$courseFeb,$firstFeb,$nextFeb],$fromDate,$toDate,$ordinary);
check(count($diff)===1&&$diff[0]['tipo_variazione']==='inserimento','Aggiunta in giorno libero dopo pubblicazione genera avviso');
$diff=gf_tgv_diff([$courseFeb,$firstFeb],[$courseFeb],$fromDate,$toDate,$ordinary);
check(count($diff)===1&&$diff[0]['tipo_variazione']==='cancellazione','Anche rimozione ultimo turno ordinario genera avviso');
$diff=gf_tgv_diff([$courseFeb,$firstFeb],[array_replace($courseFeb,['ora_fine'=>'17:00:00']),$firstFeb],$fromDate,$toDate,$ordinary);
check(count($diff)===1&&$diff[0]['giorno']==='2027-02-02','Variazione corso dopo pubblicazione rimane segnalata');
// Model a Google single-day all-day event without loading the external client.
class GfTgTestDate {
    public function __construct(private string $day) {}
    public function getDateTime(){return null;}
    public function getDate(){return $this->day;}
}
class GfTgTestEvent {
    public function __construct(private string $id,private string $day,private string $end) {}
    public function getStatus(){return 'confirmed';}
    public function getStart(){return new GfTgTestDate($this->day);}
    public function getEnd(){return new GfTgTestDate($this->end);}
    public function getSummary(){return 'Corso';}
    public function getId(){return $this->id;}
}
$courseType=[2=>['ora_inizio'=>null,'ora_fine'=>null]];
$courseEvent=new GfTgTestEvent('course','2027-01-26','2027-01-27');
$course=gf_tg_row($courseEvent,['corso'=>2],$courseType,$from,$until);
check($course['id_tipo']===2&&$course['ora_inizio']==='00:00:00'&&$course['ora_fine']==='00:00:00','Evento giornata intera con orari NULL');
$oldCourse=local(20,$course)+['default_start'=>null,'default_end'=>null];
check(!array_sum(array_map('count',gf_tg_plan([$oldCourse],[$course]))),'Idempotenza giornata intera');
throws(fn()=>gf_tg_row($courseEvent,['corso'=>2],[2=>['ora_inizio'=>'07:00:00','ora_fine'=>'14:12:00']],$from,$until));
throws(fn()=>gf_tg_row(new GfTgTestEvent('course','2027-01-26','2027-01-28'),['corso'=>2],$courseType,$from,$until));
$schema=getenv('GF_TG_TEST_DB');
if($schema){
    check($schema==='turni_google_test','Usare solo DB test dedicato');
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    $db=new mysqli('127.0.0.1','root','test',$schema,3306);
    check((int)$db->query('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetch_assoc()['n']===0,'Schema deve essere vuoto');
    $dir=__DIR__.'/../config';if(!is_dir($dir))mkdir($dir);
    $file=$dir.'/turni_google.php';check(!file_exists($file),'Non sovrascrivere configurazione esistente');
    file_put_contents($file,"<?php return ['mode'=>'google','family_id'=>1,'calendar_id'=>'test','types'=>['Matt'=>1,'Corso'=>2]];");
    try{
        $db->query("CREATE TABLE turni_tipi (id INT PRIMARY KEY, attivo INT, ora_inizio TIME, ora_fine TIME, descrizione VARCHAR(80))");
        $db->query("INSERT INTO turni_tipi VALUES (1,1,'07:00','14:12','Mattina'),(2,1,NULL,NULL,'Corso')");
        $db->query("CREATE TABLE turni_calendario (id INT AUTO_INCREMENT PRIMARY KEY,id_famiglia INT,data DATE,id_tipo INT,ora_inizio TIME,ora_fine TIME,google_calendar_eventid VARCHAR(255),id_utenti_bambini VARCHAR(255),note TEXT,aggiornato_il DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,data_ultima_sincronizzazione DATETIME) ENGINE=MyISAM");
        $db->multi_query(file_get_contents(__DIR__.'/../sql/migrations/20261227_turni_google.sql'));
        do{if($result=$db->store_result())$result->free();}while($db->more_results()&&$db->next_result());
        $db->multi_query(file_get_contents(__DIR__.'/../sql/migrations/20261229_turni_google_variazioni.sql'));
        do{if($result=$db->store_result())$result->free();}while($db->more_results()&&$db->next_result());
        $db->multi_query(file_get_contents(__DIR__.'/../sql/migrations/20261230_turni_google_avvisi_sync.sql'));
        do{if($result=$db->store_result())$result->free();}while($db->more_results()&&$db->next_result());
        [$f,$u]=gf_tg_window();$day=$f->modify('+3 days')->format('Y-m-d');$day2=$f->modify('+4 days')->format('Y-m-d');
        $db->query("INSERT INTO turni_calendario (id_famiglia,data,id_tipo,ora_inizio,ora_fine,note,id_utenti_bambini) VALUES (1,'$day',1,'07:00','14:12','conserva','2'),(2,'$day',1,'07:00','14:12','altra famiglia','3')");
        $courseDay=$f->modify('+5 days')->format('Y-m-d');$courseEnd=$f->modify('+6 days')->format('Y-m-d');
        $courseRow=gf_tg_row(new GfTgTestEvent('g3',$courseDay,$courseEnd),['corso'=>2],$courseType,$f,$u);
        $remote=[shift('g1',$day),shift('g2',$day2),$courseRow];
        $reader=function()use(&$remote){return $remote;};
        $a=gf_tg_run($db,1,'auto',null,$reader);check($a['preview'],'Prima importazione bloccata');
        check((int)$db->query('SELECT COUNT(*) AS n FROM turni_calendario')->fetch_assoc()['n']===2,'Anteprima senza scritture');
        $a=gf_tg_run($db,1,'preview',null,$reader);
        throws(fn()=>gf_tg_run($db,1,'confirm','invalid',$reader));
        $b=gf_tg_run($db,1,'confirm',$a['hash'],$reader);check($b['success']&&!empty($b['status']['last_success_at']),'Importazione');
        check($db->query("SELECT note FROM turni_calendario WHERE google_calendar_eventid='g1'")->fetch_assoc()['note']==='conserva','Nota mantenuta');
        $savedCourse=$db->query("SELECT ora_inizio,ora_fine FROM turni_calendario WHERE google_calendar_eventid='g3'")->fetch_assoc();
        check($savedCourse['ora_inizio']==='00:00:00'&&$savedCourse['ora_fine']==='00:00:00','Salvataggio giornata intera');
        $b=gf_tg_run($db,1,'auto',null,$reader);check(array_sum($b['summary'])===0,'Idempotenza DB');
        check(!gf_tgv_read($db,1,$day,$day2),'Prima importazione senza avvisi');
        $remote[0]['ora_fine']='13:45:00';
        $b=gf_tg_run($db,1,'auto',null,$reader);check($b['summary']['update']===1,'Aggiornamento orario');
        $changes=gf_tgv_read($db,1,$day,$day2,true);check(count($changes)===1,'Un avviso');
        gf_tg_run($db,1,'auto',null,$reader);check(count(gf_tgv_read($db,1,$day,$day2,true))===1,'Nessun duplicato');
        check(!gf_tgv_ack($db,2,(int)$changes[0]['id']),'Presa visione altra famiglia negata');
        check(gf_tgv_ack($db,1,(int)$changes[0]['id'])&&!gf_tgv_read($db,1,$day,$day2,true),'Presa visione');
        $remote=[shift('g2',$day2),$courseRow];$b=gf_tg_run($db,1,'auto',null,$reader);check($b['summary']['delete']===1,'Rimozione');
        check((int)$db->query('SELECT COUNT(*) n FROM turni_google_archive')->fetch_assoc()['n']===1,'Archivio');
        check((int)$db->query('SELECT COUNT(*) n FROM turni_calendario WHERE id_famiglia=2')->fetch_assoc()['n']===1,'Isolamento famiglia');
        // A course may arrive before the full next month's roster, within the same sync window.
        $nextMonth=$f->modify('+1 month');$nextCourseDay=$nextMonth->modify('+1 day')->format('Y-m-d');
        $nextCourseEnd=$nextMonth->modify('+2 days')->format('Y-m-d');$nextShiftDay=$nextMonth->modify('+4 days')->format('Y-m-d');
        $nextCourse=gf_tg_row(new GfTgTestEvent('next-course',$nextCourseDay,$nextCourseEnd),['corso'=>2],$courseType,$f,$u);
        $remote[]=$nextCourse;gf_tg_run($db,1,'auto',null,$reader);
        check(!gf_tgv_read($db,1,$nextCourseDay,$nextShiftDay),'Corso isolato non apre storico variazioni mensili');
        $remote[]=shift('next-shift',$nextShiftDay);gf_tg_run($db,1,'auto',null,$reader);
        check(!gf_tgv_read($db,1,$nextCourseDay,$nextShiftDay),'Prima pubblicazione mensile senza falsi avvisi in DB');
        $remote[count($remote)-1]['ora_fine']='13:45:00';gf_tg_run($db,1,'auto',null,$reader);
        check(count(gf_tgv_read($db,1,$nextCourseDay,$nextShiftDay,true))===1,'Variazione successiva alla pubblicazione persistita');
        throws(fn()=>gf_tg_run($db,2,'auto',null,$reader));
        $before=gf_turni_google_status($db,1);
        throws(fn()=>gf_tg_run($db,1,'auto',null,fn()=>throw new RuntimeException('Google non disponibile')));
        $after=gf_turni_google_status($db,1);
        check($after['last_success_at']===$before['last_success_at']&&$after['stale']&&$after['error'],'Errore conserva ultimo successo e segnala blocco');
        check(!gf_tga_read($db,2),'Avvisi isolati per famiglia');
        $sent=0;$notify=function($reason,$status)use(&$sent){$sent++;check(str_contains($reason,'Ferie'),'Motivo email');return true;};
        $unknown=fn()=>throw new GfTgUnknownType('Ferie');
        throws(fn()=>gf_tg_run($db,1,'auto',null,$unknown,$notify));
        check($sent===1&&str_contains(gf_turni_google_status($db,1)['error'],'Ferie'),'Prima email e motivo');
        throws(fn()=>gf_tg_run($db,1,'auto',null,$unknown,$notify));
        check($sent===1,'Nessuna email duplicata');
        $db->query("UPDATE turni_google_avvisi_sync SET ultimo_invio=UTC_TIMESTAMP()-INTERVAL 25 HOUR,ultimo_tentativo=UTC_TIMESTAMP()-INTERVAL 25 HOUR WHERE id_famiglia=1");
        throws(fn()=>gf_tg_run($db,1,'auto',null,$unknown,$notify));
        check($sent===2,'Promemoria dopo 24 ore');
        gf_tg_run($db,1,'auto',null,$reader,$notify);
        check(!gf_tga_read($db,1)&&!gf_turni_google_status($db,1)['error'],'Successo cancella avviso');
        throws(fn()=>gf_tg_run($db,1,'auto',null,$unknown,fn()=>false));
        check(!gf_tga_read($db,1)['ultimo_invio'],'SMTP fallito non segnato come inviato');
        throws(fn()=>gf_tg_run($db,1,'auto',null,$unknown,$notify));
        check($sent===2,'Attesa retry SMTP');
        $db->query("UPDATE turni_google_avvisi_sync SET ultimo_tentativo=UTC_TIMESTAMP()-INTERVAL 2 HOUR WHERE id_famiglia=1");
        throws(fn()=>gf_tg_run($db,1,'auto',null,$unknown,$notify));
        check($sent===3,'Retry SMTP riuscito');
        gf_tg_run($db,1,'auto',null,$reader,$notify);
        $remote=[];$b=gf_tg_run($db,1,'auto',null,$reader);check($b['preview'],'Sorgente vuota protetta');
    }finally{unlink($file);}
}
echo "OK turni Google\n";
