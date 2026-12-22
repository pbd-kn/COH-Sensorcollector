<?php
declare(strict_types=1);

use PbdKn\cohSensorcollector\{Logger, mysql_dialog, PollScheduler, SensorManager};

require __DIR__ . '/../sensorCollect/autoload.php';
date_default_timezone_set('Europe/Berlin');

function checkPoll(bool $ok, string $case): void
{
    if (!$ok) {
        throw new RuntimeException($case);
    }
}

$log = Logger::getInstance();
$plan = new PollScheduler();
$now = new DateTimeImmutable('2026-12-22 21:59:00');
$a = ['geraeteID' => 'A', 'pollInterval' => 60];
$b = ['geraeteID' => 'B', 'pollInterval' => 0];
$plan->refresh([$a, $b], 10, $log);
checkPoll($plan->isDue('A', $now), 'new device');
$plan->markStarted('A', $now);
$plan->markStarted('B', $now);
checkPoll(!$plan->isDue('A', $now->modify('+59 seconds')), 'early');
checkPoll($plan->sleepSeconds($now->modify('+58 seconds')) === 2, 'sleep');
checkPoll($plan->isDue('A', $now->modify('+60 seconds')), 'interval');
checkPoll(!$plan->isDue('B', $now->modify('+599 seconds')), 'global minutes');
checkPoll($plan->isDue('B', $now->modify('+600 seconds')), 'fallback');

$a['pollInterval'] = 30;
$plan->refresh([$a], 10, $log);
checkPoll(!$plan->isDue('B', $now) && $plan->isDue('A', $now->modify('+30 seconds')), 'reload');
$a += ['pollQuietTime' => '1', 'pollQuietFrom' => '22:00', 'pollQuietTo' => '06:00'];
$plan->refresh([$a], 10, $log);
checkPoll(!$plan->isDue('A', $now->modify('+1 minute')), 'quiet start');
checkPoll(!$plan->isDue('A', $now->modify('tomorrow 05:59')), 'overnight');
checkPoll($plan->isDue('A', $now->modify('tomorrow 06:00')), 'quiet end');
foreach (['2027-10-31T02:30:00+02:00', '2027-10-31T02:30:00+01:00'] as $time) {
    checkPoll(!$plan->isDue('A', (new DateTimeImmutable($time))->setTimezone($now->getTimezone())), 'DST');
}
$a['pollQuietFrom'] = '09:00';
$a['pollQuietTo'] = '11:00';
$plan->refresh([$a], 10, $log);
checkPoll(!$plan->isDue('A', $now->modify('tomorrow 10:00')), 'daytime');

$db = new class extends mysql_dialog {
    public array $fixtureRows = [];
    public function query($sql = false) {
        return new class($this->fixtureRows) {
            public function __construct(private array $fixtureRows) {}
            public function fetch_assoc() { return array_shift($this->fixtureRows); }
            public function free(): void {}
        };
    }
};
$fetcher = new class {
    public array $calls = [];
    public function supports($sensor): bool { return true; }
    public function fetchArr($sensors): array {
        $this->calls[] = array_column($sensors, 'sensorID');
        return $sensors;
    }
};
$manager = new SensorManager($db, $log, [$fetcher]);
$plan = new PollScheduler();
$db->fixtureRows = [$b + ['sensorID' => 'one'], $b + ['sensorID' => 'two'],
    $b + ['sensorID' => 'inactive', 'sensorActive' => '0']];
$manager->fetchDue($plan, 10);
$manager->fetchDue($plan, 10);
$db->fixtureRows[] = ['geraeteID' => 'new', 'sensorID' => 'three'];
$manager->fetchDue($plan, 10);
$manager->fetchSensors(['two']);
checkPoll($fetcher->calls === [['one', 'two'], ['three'], ['two']], 'dispatch and console');
$broken = new class {
    public function supports($sensor): bool { return $sensor['sensorID'] === 'one'; }
    public function fetchArr($sensors): array { throw new RuntimeException('test'); }
};
$plan = new PollScheduler();
$manager = new SensorManager($db, $log, [$broken, $fetcher]);
ob_start();
$results = $manager->fetchDue($plan, 10);
checkPoll(str_contains(ob_get_clean(), 'Abfrage fehlgeschlagen'), 'error logged');
checkPoll(count($results) === 3, 'remaining services run');
$a['pollQuietTo'] = $a['pollQuietFrom'];
ob_start();
$plan->refresh([$a], 10, $log);
$plan->refresh([$a], 10, $log);
checkPoll(substr_count(ob_get_clean(), 'Ruhezeit') === 1 && !$plan->isDue('A', $now), 'invalid time');
$db->fixtureRows = [
    $b + ['sensorID' => 'host', 'sensorLokalId' => 'raspberry.all', 'sensorValue' => ['system' => ['collectorConfig' => ['pollTime' => 10]]]],
    $b + ['sensorID' => 'zero', 'sensorValue' => 0],
    $b + ['sensorID' => 'empty', 'sensorValue' => ''],
];
$manager = new SensorManager($db, $log, [$fetcher]);
$results = $manager->fetchDue(new PollScheduler(), 10);
$config = $results[0]['sensorValue']['system']['collectorConfig'];
$row = $config['pollReport']['devices'][0];
checkPoll($config['pollTime'] === 10 && $row['next'] - $row['start'] === 600, 'interval in report');
checkPoll($row['received'] === 2 && $row['expected'] === 3 && $row['status'] === 'Unvollständig', 'partial report');
checkPoll(str_contains($manager->pollLines()[0], '2/3 Werte'), 'log counts');
$report = new PbdKn\cohSensorcollector\PollReport();
for ($i = 0; $i < 20; ++$i) {
    $report->record('B', $now->getTimestamp(), $i, 1, 1, 'OK');
}
$snapshot = $report->snapshot(['B' => ['interval' => 600, 'from' => '22:00', 'to' => '06:00']], $now);
checkPoll(!array_key_exists('recent', $snapshot) && count($snapshot['devices']) === 1
    && $snapshot['devices'][0]['durationMs'] === 19, 'only latest reading per device');
checkPoll($snapshot['devices'][0]['next'] === $now->modify('tomorrow 06:00')->getTimestamp(), 'next start after quiet hours');
checkPoll($snapshot['devices'][0]['quiet'] === '22:00–06:00', 'quiet period display');
echo "PollScheduler OK\n";
