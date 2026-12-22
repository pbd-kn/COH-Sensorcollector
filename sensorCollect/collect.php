<?php
declare(strict_types=1);

namespace PbdKn\cohSensorcollector;

// Autoloader
require_once __DIR__ . '/autoload.php';

use PbdKn\cohSensorcollector\mysql_dialog;
use PbdKn\cohSensorcollector\Sensor\SensorFetcherInterface;
use PbdKn\cohSensorcollector\FetcherRegistry;
use PbdKn\cohSensorcollector\Logger;
//use mysqli;

// ---------------------------------------------------------
// Setup
// ---------------------------------------------------------
date_default_timezone_set('Europe/Berlin');
$logger = Logger::getInstance('/home/peter/coh/logs/sensor-collect.log');
// DB-Verbindung
$db = new mysql_dialog();
if (!$db->connect('localhost', 'peter', 'sql666sql', 'co5_solar')) { 
    $logger->Error("DB connect failed: " . $db->errors);
    exit(1);
}

// Read-only maintenance preview: no sensor fetching or regular writes.
if (PHP_SAPI === 'cli' && in_array('--cleanup-dry-run', $argv ?? [], true)) {
    try {
        $result = (new SensorHistoryCleanup())->run($db->getConnection(), true);
        echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).PHP_EOL;
        exit(($result['status'] ?? '') === 'dry_run' ? 0 : 1);
    } catch (\Throwable $e) {
        fwrite(STDERR, $e->getMessage().PHP_EOL);
        exit(1);
    }
}
$historyCleanup = new SensorHistoryCleanup();

// ---------------------------------------------------------
// Registry & Fetcher laden
// ---------------------------------------------------------
$registry = new FetcherRegistry();
foreach (glob(__DIR__ . '/Sensor/*.php') as $file) {
    require_once $file;
}

$httpClient = new SimpleHttpClient();
foreach (get_declared_classes() as $class) {
    if (is_subclass_of($class, SensorFetcherInterface::class)) {
        $fetcher = new $class($db, $logger, $httpClient);
        $registry->registerFetcher('sensor.fetcher', $fetcher);
    }
}

$fetchers = $registry->getFetchersByTag('sensor.fetcher');

// SensorManager
$manager = new SensorManager($db,$logger,$fetchers);

// Ein systemd-Service verwendet ebenfalls PHP_SAPI=cli, besitzt aber kein
// interaktives Terminal. Nur bei einem echten TTY wird der Dialog gestartet.
// Mit --console kann er bei Bedarf ausdruecklich erzwungen werden.
$isCli = PHP_SAPI === 'cli';
$forceConsole = $isCli && in_array('--console', $argv ?? [], true);
$hasInteractiveTerminal = false;
if ($isCli) {
    if (function_exists('stream_isatty')) {
        $hasInteractiveTerminal = stream_isatty(STDIN);
    } elseif (function_exists('posix_isatty')) {
        $hasInteractiveTerminal = posix_isatty(STDIN);
    }
}
$consoleMode = $isCli && ($hasInteractiveTerminal || $forceConsole);

if ($consoleMode) {
    try {
        CollectorSettings::loadCollectorConfiguration($db, $logger);
    } catch (\Throwable $e) {
        $logger->Error($e->getMessage());
        fwrite(STDERR, 'Konfiguration konnte nicht geladen werden: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}
if ($consoleMode && !CollectorConsole::runConsoleTest($manager, $db, $logger)) {
    exit(0);
}

$iteration = 0;
$logger->Info("Restart: " . date('d.m.Y H:i:s'));

$scheduler = new PollScheduler();
while (true) {
    try {
        $pollTime = CollectorSettings::loadCollectorConfiguration($db, $logger);
        $arrResults = $manager->fetchDue($scheduler, $pollTime);
    } catch (\Throwable $e) {
        $logger->Error('Konfiguration oder Sensorliste nicht verfügbar: ' . get_class($e));
        sleep(60);
        if (!$db->connect('localhost', 'peter', 'sql666sql', 'co5_solar')) {
            $logger->Error('DB reconnect fehlgeschlagen.');
        }
        continue;
    }

    if ($manager->pollLines()) {
        $iteration++;
        foreach ($manager->pollLines() as $line) {
            $logger->Info("Abruf #$iteration | $line");
        }
    }
    if (!$arrResults) {
        sleep($scheduler->sleepSeconds(new \DateTimeImmutable()));
        continue;
    }

    SensorValueStore::saveSensors($db, $logger, $arrResults);
    // First active run of each month, including catch-up after downtime.
    try {
        $cleanupResult = $historyCleanup->run($db->getConnection());
        if ($cleanupResult['status'] === 'completed') {
            $logger->Info('History cleanup: '.json_encode($cleanupResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    } catch (\Throwable $e) {
        // No completion marker on failure: the next iteration retries safely.
        $logger->Error($e->getMessage());
    }
    $sleepSeconds = $scheduler->sleepSeconds(new \DateTimeImmutable());
    sleep($sleepSeconds);
}
