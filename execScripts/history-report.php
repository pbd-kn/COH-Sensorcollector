<?php
declare(strict_types=1);

// CLI-Probelauf. Nur Zeitstempel und Sensor-Metadaten, keine Messwerte.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
date_default_timezone_set('Europe/Berlin');
$now = new DateTimeImmutable();
$today = $now->setTime(0, 0);
$limits = [
    $today->modify('-30 days')->getTimestamp(),
    $today->modify('-90 days')->getTimestamp(),
    $today->modify('-365 days')->getTimestamp(),
    $today->modify('-3 years')->getTimestamp(),
];
$nextCutoff = $today->modify('first day of next month')->modify('-3 months');
$stages = ['Original', '15 Minuten', '1 Stunde', '6 Stunden', '1 Tag', 'Geschützt'];
$totals = array_fill(0, count($stages), [0, 0]);
$sql = <<<'SQL'
START TRANSACTION READ ONLY;
SELECT v.sensor,v.tstamp,s.sensorID,s.outputMode,s.isHistory
FROM tl_coh_sensorvalue v LEFT JOIN tl_coh_sensors s ON s.id=v.sensor
ORDER BY v.sensor,v.tstamp;
COMMIT;
SQL;
// Lokale MariaDB-Anmeldung des ausführenden Benutzers, kein Passwort im Skript.
$stream = popen('/usr/bin/mariadb --default-character-set=utf8mb4 -BN --quick co5_solar -e '.escapeshellarg($sql), 'r');
if (!$stream) {
    throw new RuntimeException('MariaDB-Client nicht verfügbar');
}
$sensors = [];
$previous = $previousHour = null;
$nextSavings = 0;
while (($line = fgets($stream)) !== false) {
    $fields = explode("\t", rtrim($line, "\r\n"));
    if (count($fields) !== 5 || !ctype_digit($fields[1])) {
        throw new RuntimeException('Unerwartete Datenbankausgabe');
    }
    [$id, $ts, $name, $mode, $history] = $fields;
    $ts = (int) $ts;
    $reason = match (true) {
        $name === 'NULL' => 'ohne Zuordnung',
        $mode === 'counter' => 'Zähler',
        $history !== '1' => 'aktueller Wert',
        $mode !== 'absolute' => 'Sondermodus',
        default => 'Historie',
    };
    $sensors[$id] ??= [$name, $reason, $ts, $ts, 0, 0];
    $sensors[$id][3] = $ts;
    ++$sensors[$id][4];
    // Vergleich mit dem unveränderten monatlichen Collector-Lauf.
    $hour = [$id, intdiv($ts, 3600)];
    if ($ts < $nextCutoff->getTimestamp() && $hour === $previousHour) {
        ++$nextSavings;
    }
    $previousHour = $hour;
    $stage = match (true) {
        $reason !== 'Historie' => 5,
        $ts >= $limits[0] => 0,
        $ts >= $limits[1] => 1,
        $ts >= $limits[2] => 2,
        $ts >= $limits[3] => 3,
        default => 4,
    };
    // Unixzeit trennt doppelte Herbststunden. Lange Intervalle folgen der Ortszeit.
    $bucket = match ($stage) {
        1 => intdiv($ts, 900),
        2 => intdiv($ts, 3600),
        3 => date('Ymd', $ts).'-'.intdiv((int) date('G', $ts), 6),
        4 => date('Ymd', $ts),
        default => null,
    };
    ++$totals[$stage][0];
    $key = [$id, $stage, $bucket];
    if ($bucket === null || $previous !== $key) {
        ++$sensors[$id][5];
        ++$totals[$stage][1];
    }
    $previous = $key;
}
if (pclose($stream) !== 0) {
    throw new RuntimeException('Datenbankabfrage fehlgeschlagen');
}
echo 'Probelauf ', $now->format('d.m.Y H:i:s T'), " – keine Änderungen\n";
echo "Modell: ein Eintrag pro belegtem Zeitfenster und Sensor, keine Aggregatwerte.\n";
echo "Grenzen ab Mitternacht: 30, 90, 365 Tage und 3 Jahre.\n";
echo "Stufe\tBestand\tModell\tDifferenz\n";
foreach ($totals as $i => [$count, $keep]) {
    echo $stages[$i], "\t$count\t$keep\t", $count - $keep, "\n";
}
$count = array_sum(array_column($totals, 0));
$keep = array_sum(array_column($totals, 1));
printf("Gesamt\t%d\t%d\t%d (%.1f %%)\n", $count, $keep, $count - $keep, 100 * ($count - $keep) / max(1, $count));
echo 'Bestehende Monatsregel vor ', $nextCutoff->format('d.m.Y'), ": $nextSavings entfallende Zeilen\n";
echo "ID\tSensor\tTyp\tErster Wert\tLetzter Wert\tBestand\tModell\tDifferenz\n";
uasort($sensors, static fn ($a, $b) => $b[4] <=> $a[4]);
foreach ($sensors as $id => [$name, $type, $first, $last, $n, $k]) {
    echo implode("\t", [$id, $name, $type, date('d.m.Y H:i:s', $first), date('d.m.Y H:i:s', $last), $n, $k, $n - $k]), "\n";
}
