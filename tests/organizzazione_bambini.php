<?php
declare(strict_types=1);
require __DIR__.'/../includes/organizzazione_bambini.php';
function check($ok,string $msg):void{if(!$ok)throw new RuntimeException($msg);}
function throws(callable $fn):void{try{$fn();}catch(InvalidArgumentException|RuntimeException $e){return;}throw new RuntimeException('Eccezione attesa');}
$state=['bambini'=>[['id'=>1],['id'=>2]],'responsabili'=>[['id'=>11],['id'=>12]],'periodi'=>[],'assegnazioni'=>[]];
$p=['azione'=>'assegna','dal'=>'2027-07-12','al'=>'2027-07-25','id_responsabile'=>11];
$r=gf_b_normalize($p,$state);check(count($r['operazioni'])===28,'14 giorni per 2 figli');
check($r['operazioni'][0]['minuto_inizio']===0&&$r['operazioni'][0]['minuto_fine']===1440,'Giornata intera');
$r=gf_b_normalize($p+['escludi'=>['2027-07-12'],'giorni_settimana'=>[1,2,3,4,5]],$state);check(count($r['operazioni'])===18,'Esclusioni e ricorrenza');
throws(fn()=>gf_b_days('2027-02-30','2027-03-01'));
throws(fn()=>gf_b_range(['inizio'=>'20:00','fine'=>'18:00']));
throws(fn()=>gf_b_normalize(array_replace($p,['bambini'=>[999]]),$state));
throws(fn()=>gf_b_normalize(array_replace($p,['id_responsabile'=>999]),$state));
$state['periodi']=[['id_bambino'=>1,'dal'=>'2027-07-12','al'=>'2027-07-12','minuto_inizio'=>420,'minuto_fine'=>1200]];
$a=['id'=>1,'id_bambino'=>1,'id_responsabile'=>11,'giorno'=>'2027-07-12','minuto_inizio'=>420,'minuto_fine'=>1080,'stato'=>'confermato','note'=>''];
$state['assegnazioni']=[$a];
$g=gf_b_coverage($state,'2027-07-12','2027-07-12');check(count($g)===1&&$g[0]['inizio']==='18:00'&&$g[0]['fine']==='20:00','Buco serale');
$p=array_replace($p,['al'=>'2027-07-12','bambini'=>[1],'inizio'=>'18:00','fine'=>'20:00','id_responsabile'=>12]);
$r=gf_b_normalize($p,$state);check(count($r['operazioni'])===1&&!$r['conflitti'],'Cambio alle 18 senza sovrapposizione');
$state['assegnazioni'][]=array_replace($r['operazioni'][0],['id'=>2]);check(!gf_b_coverage($state,'2027-07-12','2027-07-12'),'Copertura completa');
$r=gf_b_normalize($p,$state);check($r['gia_presenti']===1&&!$r['operazioni'],'Duplicato identico');
$r=gf_b_normalize(array_replace($p,['inizio'=>'17:59']),$state);check(count($r['conflitti'])===2,'Conflitti');
$inactive=$state; $inactive['responsabili']=[['id'=>11]]; check(count(gf_b_coverage($inactive,'2027-07-12','2027-07-12'))===1,'Responsabile non più disponibile richiede verifica');
$state['assegnazioni'][1]['stato']='da_confermare';check(count(gf_b_coverage($state,'2027-07-12','2027-07-12'))===1,'Provvisorio non copre');
// Automatic availability: 28 December 2026 (Monday), actual 07:00–14:12 shift.
$day='2026-12-28';
$rule=function(int $id,string $mode,int $mask,int $start,int $end):array{return ['id'=>$id,'id_responsabile'=>$id,'modalita'=>$mode,'valida_dal'=>'2026-12-01','giorni_mask'=>$mask,'minuto_inizio'=>$start,'minuto_fine'=>$end,'tipi_lavoro'=>'1','tipi_riposo'=>'2','margine_prima'=>0,'margine_dopo'=>0];};
$scenario=['bambini'=>[['id'=>1],['id'=>2]],'responsabili'=>[['id'=>11],['id'=>12],['id'=>13]],'regole'=>[$rule(11,'fissa',127,0,420),$rule(11,'fissa',96,0,1440),$rule(12,'fuori_turno',127,0,1440)],'eccezioni'=>[],
 'turni_disponibilita'=>[['data'=>$day,'id_tipo'=>1,'ora_inizio'=>'07:00:00','ora_fine'=>'14:12:00']],
 'periodi'=>[['id_bambino'=>1,'dal'=>$day,'al'=>$day,'minuto_inizio'=>0,'minuto_fine'=>1440]],
 'assegnazioni'=>[['id'=>1,'giorno'=>$day,'id_bambino'=>1,'id_responsabile'=>13,'minuto_inizio'=>420,'minuto_fine'=>840,'stato'=>'confermato','note'=>'']]];
$r=gf_b_resolved($scenario,$day,$day);
check(count($r['fasce_non_confermate'])===1&&$r['fasce_non_confermate'][0]['inizio']==='14:00'&&$r['fasce_non_confermate'][0]['fine']==='14:12','Solo 12 minuti scoperti');
check(count($r['coperture_automatiche'])===2,'Notte e pomeriggio automatici');
$scenario['regole'][2]['margine_dopo']=30;$r=gf_b_resolved($scenario,$day,$day);check($r['fasce_non_confermate'][0]['fine']==='14:42','Margine rientro');
$scenario['turni_disponibilita']=[];$r=gf_b_resolved($scenario,$day,$day);check($r['fasce_non_confermate'][0]['motivo']==='disponibilita_non_verificata','Turno assente non è riposo');
$scenario['turni_disponibilita']=[['data'=>$day,'id_tipo'=>1,'ora_inizio'=>null,'ora_fine'=>null]];$r=gf_b_resolved($scenario,$day,$day);check($r['fasce_non_confermate'][0]['motivo']==='disponibilita_non_verificata','Turno lavorativo senza orario non è riposo');
$scenario['turni_disponibilita']=[['data'=>$day,'id_tipo'=>2]];check(!gf_b_resolved($scenario,$day,$day)['fasce_non_confermate'],'Riposo esplicito');
$scenario['bambini']=[['id'=>1]];
$weekend='2027-01-16';$scenario['periodi'][0]['dal']=$scenario['periodi'][0]['al']=$weekend;$scenario['assegnazioni']=[];$scenario['turni_disponibilita']=[];
check(!gf_b_resolved($scenario,$weekend,$weekend)['fasce_non_confermate'],'Sabato ordinario');
$scenario['eccezioni']=[['id_responsabile'=>11,'dal'=>$weekend,'al'=>'2027-01-17','minuto_inizio'=>0,'minuto_fine'=>1440,'disponibilita'=>'indisponibile']];
$r=gf_b_resolved($scenario,$weekend,$weekend);check(count($r['fasce_non_confermate'])===1&&!$r['coperture_automatiche'],'Weekend sci escluso');
$scenario['turni_disponibilita']=[['data'=>$weekend,'id_tipo'=>2],['data'=>'2027-01-15','id_tipo'=>1,'ora_inizio'=>'22:00:00','ora_fine'=>'07:00:00']];
$r=gf_b_resolved($scenario,$weekend,$weekend);check($r['fasce_non_confermate'][0]['fine']==='07:30','Notturno giorno precedente e rientro');
$scenario['assegnazioni']=[['id'=>22,'giorno'=>$weekend,'id_bambino'=>1,'id_responsabile'=>11,'minuto_inizio'=>0,'minuto_fine'=>1440,'stato'=>'confermato']];
$r=gf_b_resolved($scenario,$weekend,$weekend);check(count($r['avvisi_assegnazioni'])===1&&!$r['coperture_automatiche'],'Assegnazione incompatibile conservata e segnalata');
// Real regressions: no explicitly configured weekend period, two children.
$week=['bambini'=>[['id'=>1],['id'=>2]],'responsabili'=>[['id'=>11],['id'=>12],['id'=>13]],'regole'=>[$rule(11,'fissa',96,0,1440),$rule(12,'fuori_turno',127,0,1440)],'eccezioni'=>[['id_responsabile'=>11,'dal'=>'2027-01-15','al'=>'2027-01-17','minuto_inizio'=>0,'minuto_fine'=>1440,'disponibilita'=>'indisponibile']],'periodi'=>[],'assegnazioni'=>[],
 'turni_disponibilita'=>[['data'=>'2027-01-15','id_tipo'=>1,'ora_inizio'=>'13:30:00','ora_fine'=>'19:45:00'],['data'=>'2027-01-16','id_tipo'=>1,'ora_inizio'=>'07:00:00','ora_fine'=>'13:45:00'],['data'=>'2027-01-16','id_tipo'=>1,'ora_inizio'=>'13:30:00','ora_fine'=>'19:45:00'],['data'=>'2027-01-17','id_tipo'=>1,'ora_inizio'=>'07:00:00','ora_fine'=>'13:45:00']]];
$r=gf_b_resolved($week,'2027-01-15','2027-01-17');
check(count($r['fasce_non_confermate'])===6,'Due figli, tre giornate senza periodo');
check($r['fasce_non_confermate'][0]['motivo']==='orari_scuola_non_configurati','Venerdì: possibile scopertura, non dato scolastico inventato');
check($r['fasce_non_confermate'][2]['inizio']==='07:00'&&$r['fasce_non_confermate'][2]['fine']==='19:45','Unione turni sabato');
check($r['fasce_non_confermate'][4]['fine']==='13:45','Domenica mattina');
foreach(['2027-01-15','2027-01-16','2027-01-17'] as $d)foreach([1,2] as $child)$week['assegnazioni'][]=['id_bambino'=>$child,'giorno'=>$d,'id_responsabile'=>13,'minuto_inizio'=>0,'minuto_fine'=>1440,'stato'=>'confermato'];
check(!gf_b_resolved($week,'2027-01-15','2027-01-17')['fasce_non_confermate'],'Nico risolve tutte le fasce');
$week['assegnazioni']=[];$week['eccezioni']=[];
check(!gf_b_resolved($week,'2027-01-16','2027-01-17')['fasce_non_confermate'],'Weekend ordinario con papà');
check(!gf_b_resolved($week,'2027-01-15','2027-01-15')['fasce_non_confermate'],'Feriale senza periodo/eccezione');
$d='2026-12-30';$week['periodi']=[];$week['assegnazioni']=[];
foreach([1,2] as $child){
    $week['periodi'][]=['id_bambino'=>$child,'dal'=>$d,'al'=>$d,'minuto_inizio'=>0,'minuto_fine'=>1440];
    $week['assegnazioni'][]=['id_bambino'=>$child,'giorno'=>$d,'id_responsabile'=>13,'minuto_inizio'=>750,'minuto_fine'=>1182,'stato'=>'confermato'];
}
$week['turni_disponibilita']=[['data'=>$d,'id_tipo'=>1,'ora_inizio'=>'07:00:00','ora_fine'=>'13:45:00']];
$r=gf_b_resolved($week,$d,$d);
check(count($r['fasce_non_confermate'])===2&&$r['fasce_non_confermate'][0]['inizio']==='07:00'&&$r['fasce_non_confermate'][0]['fine']==='12:30','Cambio turno del 30 dicembre, accordi preservati');
echo "Test modello bambini OK\n";

if(!getenv('GF_B_TEST_DB'))exit;
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$db=new mysqli('127.0.0.1','root','test',getenv('GF_B_TEST_DB'),3306);$db->set_charset('utf8mb4');
$db->query("CREATE TABLE utenti (id INT PRIMARY KEY,nome VARCHAR(80),cognome VARCHAR(80),soprannome VARCHAR(80),disponibile_per_soso INT,attivo INT)");
$db->query("CREATE TABLE utenti2famiglie (id_u2f INT PRIMARY KEY,id_utente INT,id_famiglia INT)");
$db->query("INSERT INTO utenti VALUES (11,'Nonna','','',1,1),(12,'Mamma','','',1,1),(99,'Altra famiglia','','',1,1)");
$db->query("INSERT INTO utenti2famiglie VALUES (1,11,1),(2,12,1),(3,99,2)");
$db->multi_query(file_get_contents(__DIR__.'/../sql/migrations/20261227_organizzazione_bambini.sql'));
while($db->more_results())$db->next_result();
$save=function(array $p,int $family=1)use($db){$a=gf_b_preview($db,$family,$p);check($a['salvabile'],'Piano salvabile');return gf_b_apply($db,$family,$p+['expected_hash'=>$a['expected_hash']]);};
$base=['dal'=>'2027-07-12','al'=>'2027-07-25'];
$save($base+['azione'=>'crea_bambino','nome'=>'A']);$save($base+['azione'=>'crea_bambino','nome'=>'B']);
$save($base+['azione'=>'crea_bambino','nome'=>'C'],2);
$save($base+['azione'=>'crea_periodo','titolo'=>'Estate','inizio'=>'07:00','fine'=>'20:00']);
$p=$base+['azione'=>'assegna','id_responsabile'=>11,'inizio'=>'07:00','fine'=>'18:00'];
$preview=gf_b_preview($db,1,$p);check(count($preview['operazioni'])===28,'Anteprima massiva');
check(!gf_b_state($db,1,$base['dal'],$base['al'])['assegnazioni'],'Anteprima non scrive');
gf_b_apply($db,1,$p+['expected_hash'=>$preview['expected_hash']]);
throws(fn()=>gf_b_apply($db,1,$p+['expected_hash'=>$preview['expected_hash']]));
$save($base+['azione'=>'assegna','id_responsabile'=>12,'inizio'=>'18:00','fine'=>'20:00']);
$s=gf_b_state($db,1,$base['dal'],$base['al']);check(count($s['assegnazioni'])===56,'56 righe');
$db->query("CREATE TABLE turni_calendario (id INT PRIMARY KEY,data DATE,id_famiglia INT)");
$db->query("INSERT INTO turni_calendario VALUES (1,'2027-07-12',1)");
$db->query("DELETE FROM turni_calendario WHERE id_famiglia=1");
check(count(gf_b_state($db,1,$base['dal'],$base['al'])['assegnazioni'])===56,'Import turni non tocca assegnazioni');
check(!gf_b_coverage($s,$base['dal'],$base['al']),'Coperto tutto');
check(!gf_b_state($db,2,$base['dal'],$base['al'])['assegnazioni'],'Separazione famiglia');
throws(fn()=>gf_b_preview($db,2,$base+['azione'=>'elimina_assegnazioni','ids'=>[(int)$s['assegnazioni'][0]['id']]]));
throws(fn()=>gf_b_preview($db,1,$base+['azione'=>'assegna','id_responsabile'=>99]));
$save($base+['azione'=>'elimina_assegnazioni','ids'=>[(int)$s['assegnazioni'][0]['id']]]);
check(count(gf_b_coverage(gf_b_state($db,1,$base['dal'],$base['al']),$base['dal'],$base['al']))===1,'Rimozione esplicita');
echo "Test database bambini OK\n";

// Supplementary migration and persistence in the real MySQL test database.
$db->query("ALTER TABLE turni_calendario ADD id_tipo INT, ADD ora_inizio TIME, ADD ora_fine TIME");
$db->query("CREATE TABLE turni_tipi (id INT PRIMARY KEY,descrizione VARCHAR(80),attivo INT,ora_inizio TIME,ora_fine TIME,colore_bg VARCHAR(7),colore_testo VARCHAR(7))");
$db->query("INSERT INTO turni_tipi VALUES (1,'Mattino',1,'07:00:00','14:12:00','#123456','#ffffff'),(2,'Riposo',1,NULL,NULL,'#ffffff','#123456')");
$db->multi_query(file_get_contents(__DIR__.'/../sql/migrations/20261228_bambini_disponibilita.sql'));while($db->more_results())$db->next_result();
$rulePayload=$base+['azione'=>'crea_regola','id_responsabile'=>11,'modalita'=>'fissa','valida_dal'=>'2027-07-12','giorni_settimana'=>[6,7]];
$pre=gf_b_preview($db,1,$rulePayload);check(!gf_b_state($db,1,$base['dal'],$base['al'])['regole'],'Anteprima regola non scrive');
$save($rulePayload);
$save($base+['azione'=>'crea_regola','id_responsabile'=>12,'modalita'=>'fuori_turno','valida_dal'=>'2027-07-12','tipi_lavoro'=>[1],'tipi_riposo'=>[2],'margine_dopo'=>30]);
$save($base+['azione'=>'crea_eccezione','id_responsabile'=>11,'disponibilita'=>'indisponibile','note'=>'sci']);
$state=gf_b_state($db,1,$base['dal'],$base['al']);check(count($state['regole'])===2&&count($state['eccezioni'])===1,'Persistenza regole ed eccezioni');
check(!gf_b_state($db,2,$base['dal'],$base['al'])['regole'],'Regole isolate');
throws(fn()=>gf_b_preview($db,2,$base+['azione'=>'elimina_regola','id'=>(int)$state['regole'][0]['id']]));
throws(fn()=>gf_b_preview($db,1,$base+['azione'=>'crea_regola','id_responsabile'=>99,'modalita'=>'fissa','valida_dal'=>'2027-07-12']));
$save($base+['azione'=>'elimina_eccezione','id'=>(int)$state['eccezioni'][0]['id']]);
check(!gf_b_state($db,1,$base['dal'],$base['al'])['eccezioni'],'Eliminazione eccezione');
check(count(gf_b_state($db,1,$base['dal'],$base['al'])['assegnazioni'])===55,'Assegnazioni esistenti conservate');
$db->query("CREATE TABLE eventi (id INT PRIMARY KEY,titolo VARCHAR(80),data_evento DATE,ora_evento TIME,data_fine DATE,ora_fine TIME)");
$db->query("CREATE TABLE eventi_eventi2famiglie (id_evento INT,id_famiglia INT)");
$db->query("INSERT INTO turni_calendario (id,data,id_famiglia,id_tipo,ora_inizio,ora_fine) VALUES (10,'2027-07-12',1,1,'00:00:00','00:00:00')");
$calendar=gf_b_calendar($db,1,'2027-07-12','2027-07-12');
check(count($calendar['turni'])===1&&$calendar['turni'][0]['colore_bg']==='#123456'&&$calendar['turni'][0]['colore_testo']==='#ffffff','Colori turno come calendario');
echo "Test disponibilità automatica OK\n";
