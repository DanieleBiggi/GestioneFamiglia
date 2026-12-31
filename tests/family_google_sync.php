<?php
require_once __DIR__.'/../includes/family_google_sync.php';
function fg_check($value,string $message):void{if(!$value)throw new RuntimeException($message);}
class FgDate{
    function __construct(private array $data){}
    function getDateTime(){return $this->data['dateTime']??null;}
    function getDate(){return $this->data['date']??null;}
}
class FgCreator{function getEmail(){return 'test@example.invalid';}}
class FgProps{function __construct(private array $p){} function getPrivate(){return $this->p;}}
class FgEvent{
    function __construct(public array $data){}
    function getId(){return $this->data['id'];}
    function getStatus(){return $this->data['status']??'confirmed';}
    function getStart(){return new FgDate($this->data['start']);}
    function getEnd(){return new FgDate($this->data['end']);}
    function getSummary(){return $this->data['summary'];}
    function getDescription(){return $this->data['description']??null;}
    function getCreator(){return new FgCreator();}
    function getExtendedProperties(){return new FgProps($this->data['extendedProperties']['private']??[]);}
}
class FgPage{
    function __construct(private array $items,private ?string $token){}
    function getItems(){return $this->items;}
    function getNextPageToken(){return $this->token;}
}
class FgEvents{
    public array $events=[];public int $exports=0;public bool $fail=false;
    function listEvents($calendar,$params){
        fg_check($calendar===GF_FAMILY_GOOGLE_CALENDAR,'Solo calendario Famiglia');
        if($this->fail)throw new RuntimeException('Google non disponibile');
        $all=array_values($this->events);return empty($params['pageToken'])?new FgPage(array_slice($all,0,1),count($all)>1?'page2':null):new FgPage(array_slice($all,1),null);
    }
    function insert($calendar,$event){
        fg_check($calendar===GF_FAMILY_GOOGLE_CALENDAR,'Export solo famiglia');
        $id=$event->getId();if(isset($this->events[$id]))throw new RuntimeException('Duplicate',409);
        $this->exports++;return $this->events[$id]=$event;
    }
    function get($calendar,$id){return $this->events[$id];}
}
function fe(string $id,string $day,string $title):FgEvent{
    return new FgEvent(['id'=>$id,'summary'=>$title,'start'=>['date'=>$day],'end'=>['date'=>(new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d')]]);
}
fg_check(gf_fg_window(new DateTimeImmutable('2026-12-31T12:00:00+01:00'))===['2026-12-01','2027-02-28'],'Finestra tre mesi');
$jobs=gf_fg_run_jobs(fn()=>throw new RuntimeException('Turni bloccati'),fn()=>['success'=>true]);
fg_check(!$jobs['turni']['success']&&$jobs['eventi']['success'],'Indipendenza dagli errori turni');
$jobs=gf_fg_run_jobs(fn()=>['success'=>true,'preview'=>true],fn()=>throw new RuntimeException('Eventi bloccati'));
fg_check($jobs['turni']['preview']&&!$jobs['eventi']['success'],'Indipendenza dagli errori eventi');
if(getenv('GF_TG_TEST_DB')){
    fg_check(getenv('GF_TG_TEST_DB')==='turni_google_test','DB dedicato');
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    $db=new mysqli('127.0.0.1','root','test','turni_google_test',3306);
    $db->query("CREATE TABLE eventi (id INT AUTO_INCREMENT PRIMARY KEY,titolo VARCHAR(100),data_evento DATE,ora_evento VARCHAR(10),data_fine DATE,ora_fine TIME,descrizione VARCHAR(100),id_tipo_evento INT,google_calendar_eventid VARCHAR(180),creator_email VARCHAR(255)) ENGINE=InnoDB");
    $db->query("CREATE TABLE eventi_eventi2famiglie (id_evento INT,id_famiglia INT) ENGINE=InnoDB");
    $db->query("CREATE TABLE eventi_eventi2invitati (id_evento INT,id_invitato INT) ENGINE=InnoDB");
    $db->query("CREATE TABLE eventi_google_rules (id INT PRIMARY KEY,creator_email VARCHAR(255),description_keyword VARCHAR(100),id_tipo_evento INT,attiva INT) ENGINE=InnoDB");
    $db->query("CREATE TABLE eventi_google_rules_invitati (id_rule INT,id_invitato INT) ENGINE=InnoDB");
    $db->query("CREATE TABLE turni_sync_google_log (id_evento INT,azione VARCHAR(50),esito VARCHAR(20),messaggio TEXT) ENGINE=InnoDB");
    $db->query("INSERT INTO eventi_google_rules VALUES (1,'test@example.invalid','Visita',5,1)");
    $db->query("INSERT INTO eventi_google_rules_invitati VALUES (1,9)");
    $db->query("INSERT INTO eventi (id,titolo,data_evento,google_calendar_eventid,id_tipo_evento) VALUES (1,'Spostato','2026-11-18','moved',3),(2,'Locale','2026-12-15',NULL,NULL),(3,'Altra famiglia','2026-12-15','other',NULL)");
    $db->query("INSERT INTO eventi_eventi2famiglie VALUES (1,1),(2,1),(3,2)");
    $events=new FgEvents();$events->events=['moved'=>fe('moved','2026-12-10','Visita spostata'),'new'=>fe('new','2026-12-20','Visita nuova')];
    $service=(object)['events'=>$events];$factory=fn($p)=>new FgEvent($p);
    $run=fn()=>gf_fg_sync($db,1,'2026-12-01','2026-12-31',$service,$factory);
    $r=$run();fg_check($r['success']&&$r['summary']['export']===1&&$r['summary']['insert']===1,'Import e export');
    $m=$db->query("SELECT * FROM eventi WHERE id=1")->fetch_assoc();
    fg_check($m['data_evento']==='2026-12-10'&&(int)$m['id_tipo_evento']===3,'Spostamento senza duplicato e tipo preservato');
    $new=$db->query("SELECT * FROM eventi WHERE google_calendar_eventid='new'")->fetch_assoc();
    fg_check((int)$new['id_tipo_evento']===5,'Regola tipo');
    fg_check((int)$db->query('SELECT COUNT(*) n FROM eventi_eventi2invitati')->fetch_assoc()['n']===2,'Regole invitati');
    $r=$run();fg_check($r['success']&&array_sum($r['summary'])===0&&$events->exports===1,'Ripetizione idempotente');
    // Simulate interruption after Google creation, before the local ID was saved.
    $db->query('UPDATE eventi SET google_calendar_eventid=NULL WHERE id=2');
    $r=$run();fg_check($r['success']&&$events->exports===1,'Recupero export senza duplicati');
    $events->events['other']=fe('other','2026-12-25','Non deve cambiare');
    $r=$run();fg_check(!$r['success']&&$db->query('SELECT titolo FROM eventi WHERE id=3')->fetch_assoc()['titolo']==='Altra famiglia','Isolamento famiglia');
    unset($events->events['other'],$events->events['new']);
    $r=$run();fg_check($r['success']&&(int)$db->query("SELECT COUNT(*) n FROM eventi WHERE google_calendar_eventid='new'")->fetch_assoc()['n']===1,'Nessuna cancellazione automatica');
    $events->fail=true;
    $before=$db->query('SELECT COUNT(*) n FROM eventi')->fetch_assoc()['n'];
    try{$run();throw new LogicException('Errore atteso');}catch(RuntimeException $e){fg_check($e->getMessage()==='Google non disponibile','Errore API');}
    fg_check($db->query('SELECT COUNT(*) n FROM eventi')->fetch_assoc()['n']===$before,'Errore conserva dati');
}
echo "OK eventi Famiglia Google\n";
