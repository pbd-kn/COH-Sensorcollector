<?php
declare(strict_types=1);

use PbdKn\cohSensorcollector\HistoryRetention;

if (PHP_SAPI !== 'cli') exit(1);
require_once (is_dir(__DIR__.'/../sensorcollect') ? __DIR__.'/../sensorcollect' : __DIR__.'/../sensorCollect').'/HistoryRetention.php';

function backupHistory(): string
{
    $dir = getenv('HOME').'/coh/backups/history';
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) throw new RuntimeException('Sicherungsverzeichnis fehlt');
    $file = $dir.'/history-'.date('Ymd-His').'-'.bin2hex(random_bytes(4)).'.sql.gz';
    $dump = '/usr/bin/mariadb-dump --single-transaction --quick --skip-lock-tables --hex-blob co5_solar'
        .' tl_coh_sensorvalue tl_coh_history_stats tl_coh_history_cleanup tl_coh_sensoreinheiten tl_coh_sensortypen';
    $command = $dump.' | /usr/bin/gzip -c > '.escapeshellarg($file.'.part')
        .' && /usr/bin/gzip -t '.escapeshellarg($file.'.part');
    exec('/bin/bash -o pipefail -c '.escapeshellarg($command), $unused, $status);
    if ($status !== 0 || !rename($file.'.part', $file)) throw new RuntimeException('Sicherung fehlgeschlagen');
    return $file;
}

umask(0077);
date_default_timezone_set('Europe/Berlin');
try {
    $mode = $argv[1] ?? '--dry-run';
    if (!in_array($mode, ['--dry-run', '--preview-next', '--monthly', '--backup-only'], true) || $argc > 2) {
        throw new RuntimeException('Erwartet --dry-run, --preview-next, --monthly oder --backup-only');
    }
    if ($mode === '--backup-only') {
        echo backupHistory().PHP_EOL;
        exit(0);
    }
    $client = parse_ini_file(getenv('HOME').'/.my.cnf', true, INI_SCANNER_RAW)['client'] ?? [];
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli('localhost', $client['user'], $client['password'], 'co5_solar');
    $db->set_charset('utf8mb4');
    $db->query('SET SESSION innodb_lock_wait_timeout=10');
    $next = $mode === '--preview-next' ? new DateTimeImmutable('first day of next month') : null;
    $result = (new HistoryRetention())->run($db, $mode === '--monthly' ? 'backupHistory' : null, $next);
    if ($result['status'] !== 'already_done') {
        echo date('c').' '.json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
    }
} catch (Throwable $e) {
    fwrite(STDERR, date('c').' '.get_class($e).' '.$e->getMessage().PHP_EOL);
    exit(1);
}
