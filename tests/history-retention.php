<?php
declare(strict_types=1);

use PbdKn\cohSensorcollector\HistoryRetention;

require __DIR__.'/../sensorCollect/HistoryRetention.php';
function verifyRetention(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

date_default_timezone_set('Europe/Berlin');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli('127.0.0.1', getenv('COH_TEST_DB_USER') ?: 'root', getenv('COH_TEST_DB_PASSWORD') ?: '', '', (int)(getenv('COH_TEST_DB_PORT') ?: 3306));
$name = 'coh_cleanup_test_'.bin2hex(random_bytes(7));
$db->query("CREATE DATABASE $name");
try {
    $db->select_db($name);
    $db->query('CREATE TABLE tl_coh_sensorvalue (id bigint unsigned PRIMARY KEY,sensor int,tstamp int,sensorValue text,einheit int,sensorType int) ENGINE=InnoDB');
    $db->query('CREATE TABLE tl_coh_sensors (id int PRIMARY KEY,isHistory char(1),outputMode varchar(20),sensorID varchar(50)) ENGINE=InnoDB');
    $db->query('CREATE TABLE tl_coh_sensortypen (id int PRIMARY KEY, text varchar(20))');
    $db->query('CREATE TABLE tl_coh_cfgcollect (tstamp int,cfgID varchar(255),beschreibung varchar(255),cfgValue varchar(255))');
    foreach (explode(';', file_get_contents(__DIR__.'/../docs/history-retention.sql')) as $sql) {
        if (trim($sql) !== '') $db->query($sql);
    }
    $db->query("INSERT INTO tl_coh_sensors VALUES (1,1,'absolute','Temperature'),(2,1,'counter','Meter'),(3,0,'absolute','Current')");
    $db->query("INSERT INTO tl_coh_sensortypen VALUES (1,'float'),(2,'json')");
    $a = strtotime('2026-10-25 02:00:00 +0200');
    $b = $a + 3600;
    $now = new DateTimeImmutable('2026-12-01');
    $fresh = strtotime('2026-11-01');
    $db->query("INSERT INTO tl_coh_sensorvalue VALUES
        (1,1,$a,1,1,1),(2,1,$a,4,1,1),(3,1,$a+50,10,1,1),(4,1,$a+950,5,1,1),
        (5,1,$b,99,1,1),(6,1,$fresh,1,1,1),(7,1,$fresh,2,1,1),
        (8,2,$a,33,1,1),(9,2,$a,0,1,1),(10,3,$a,2,1,1),(11,3,$a,3,1,1),
        (12,1,$a,2,2,1),(13,1,$a,'{}',1,2),(14,1,$a,'{}',1,2),(15,9,$a,1,1,1),(16,9,$a,2,1,1)");
    $job = new HistoryRetention();
    $ok = static fn () => 'test-only';
    verifyRetention($job->run($db,null,$now)['removable'] === 2, 'preview');
    try {
        $job->run($db,static fn () => '',$now);
        throw new LogicException('missing backup accepted');
    } catch (RuntimeException $e) {
        verifyRetention($e->getMessage() === 'Sicherung fehlt','backup');
    }
    $db->query("CREATE TRIGGER stop_test BEFORE INSERT ON tl_coh_history_cleanup FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='stop'");
    try {
        $job->run($db,$ok,$now);
        throw new LogicException('missing rollback');
    } catch (mysqli_sql_exception $e) {
        verifyRetention($e->getMessage() === 'stop','trigger');
    }
    $db->query('DROP TRIGGER stop_test');
    verifyRetention($job->run($db,$ok,$now)['removable'] === 2,'rollback and retry');
    $report = json_decode($db->query('SELECT report_json FROM tl_coh_history_cleanup')->fetch_row()[0], true, 512, JSON_THROW_ON_ERROR);
    verifyRetention($report === ['groups'=>1,'sensors'=>[['sensor'=>'Temperature','deleted'=>2,'groups'=>1]]], 'completed run only');
    verifyRetention($job->run($db,$ok,$now)['status'] === 'already_done','monthly');
    $job->run($db,$ok,new DateTimeImmutable('2027-03-01'));
    $row = $db->query('SELECT * FROM tl_coh_history_stats WHERE value_id=4')->fetch_assoc();
    verifyRetention((int)$row['sample_count']===4 && (float)$row['sample_sum']===20.0 && (int)$row['sample_min']===1 && (int)$row['sample_max']===10, 'weighted rollup');
    verifyRetention((int)$db->query('SELECT COUNT(*) FROM tl_coh_sensorvalue WHERE id IN (5,7,8,9,10,11,12,13,14,15,16)')->fetch_row()[0]===11,'winter time, ties and protected rows');
    $job->run($db,$ok,new DateTimeImmutable('2031-02-01'));
    verifyRetention((int)$db->query('SELECT sample_count FROM tl_coh_history_stats WHERE value_id=5')->fetch_row()[0]===5,'local day');
    echo "History retention OK\n";
} finally {
    $db->query("DROP DATABASE $name");
}
