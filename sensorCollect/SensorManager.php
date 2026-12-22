<?php

namespace PbdKn\cohSensorcollector;
use Sensor\SensorFetcherInterface;
use PbdKn\cohSensorcollector\Logger;

class SensorManager
{
    private PollReport $report;

    public function __construct( private mysql_dialog $db, private Logger $logger, private array $fetchers) {
        $this->report = new PollReport();
    }

    public function fetchAll(): array
    {
        return $this->fetchSensors([], true);
    }

    /**
     * Verarbeitet nur die angegebenen sensorIDs bzw. Sensornamen.
     * Bei leerer Auswahl werden alle Sensoren verarbeitet.
     */
    public function fetchSensors(array $selection = [], bool $updateHistoryCounters = false): array
    {
        return $this->dispatch($this->readSensors($selection));
    }

    public function fetchDue(PollScheduler $scheduler, int $globalMinutes): array
    {
        $sensors = $this->readSensors([], true);
        $scheduler->refresh($sensors, $globalMinutes, $this->logger);
        $now = new \DateTimeImmutable();
        $due = array_filter($sensors, static fn (array $row): bool =>
            $scheduler->isDue($row['geraeteID'], $now)
        );

        $this->report->begin($sensors);
        if (!$due) {
            return [];
        }

        return $this->dispatch($due, $scheduler);
    }

    private function readSensors(array $selection, bool $scheduled = false): array
    {
        $sql = "SELECT sensor.*, geraet.* FROM tl_coh_sensors AS sensor
                LEFT JOIN tl_coh_geraete AS geraet ON sensor.sensorSource = geraet.geraeteID";
        if ($scheduled) {
            $sql .= " WHERE geraet.geraeteID IS NOT NULL";
        }
        $res = $this->db->query($sql . " ORDER BY geraet.geraeteID");
        if (!$res) {
            throw new \RuntimeException('Sensor- und Geräteliste konnte nicht geladen werden.');
        }
        $sensors = [];
        while ($row = $res->fetch_assoc()) {
            if ($scheduled && (string) ($row['sensorActive'] ?? '1') !== '1') {
                continue;
            }
            if ($this->isSelected($row, $selection)) {
                $sensors[] = $row;
            }
        }
        $res->free();
        return $sensors;
    }

    private function dispatch(array $sensors, ?PollScheduler $scheduler = null): array
    {
        $allData = [];
        $started = $elapsed = $failed = [];
        foreach ($this->fetchers as $fetcher) {
            // Ein vorheriger Service kann bis in die Ruhezeit hinein laufen.
            $now = new \DateTimeImmutable();
            $supported = [];
            foreach ($sensors as $sensor) {
                if ($scheduler && !$scheduler->isDue($sensor['geraeteID'], $now)) {
                    continue;
                }
                if ($fetcher->supports($sensor)) {
                    $supported[] = $sensor;
                    if ($scheduler) {
                        $started[$sensor['geraeteID']] ??= $now;
                    }
                }
            }
            if (!$supported) {
                continue;
            }

            $before = hrtime(true);
            try {
                $data = $fetcher->fetchArr($supported);
                if (is_array($data)) {
                    $allData = array_merge($allData, $this->applyOutputModes($data, $supported));
                }
            } catch (\Throwable $e) {
                if (!$scheduler) {
                    throw $e;
                }
                foreach ($supported as $sensor) {
                    $failed[$sensor['geraeteID']] = true;
                }
                $this->logger->Error('Abfrage fehlgeschlagen: ' . get_class($fetcher) . ' (' . get_class($e) . ')');
            }
            $ms = (int) round((hrtime(true) - $before) / 1e6);
            foreach (array_unique(array_column($supported, 'geraeteID')) as $id) {
                $elapsed[$id] = ($elapsed[$id] ?? 0) + $ms;
            }
        }

        if ($scheduler) {
            $received = [];
            foreach ($allData as $key => $result) {
                $value = $result['sensorValue'] ?? null;
                if ($value !== null && $value !== false && (!is_string($value) || trim($value) !== '')) {
                    $received[$result['sensorID'] ?? $key] = true;
                }
            }
            $groups = $systemSnapshots = [];
            foreach ($sensors as $sensor) {
                $groups[$sensor['geraeteID']][$sensor['sensorID']] = true;
                if (strcasecmp(trim($sensor['sensorLokalId'] ?? ''), 'raspberry.all') === 0) {
                    $systemSnapshots[$sensor['sensorID']] = true;
                }
            }
            $now = new \DateTimeImmutable();
            foreach ($groups as $id => $ids) {
                $count = count(array_intersect_key($ids, $received));
                $status = isset($failed[$id]) ? 'Fehler' : ($count === count($ids) ? 'OK' : 'Unvollständig');
                if (!isset($started[$id])) {
                    if (!$scheduler->isDue((string) $id, $now)) {
                        continue;
                    }
                    $this->logger->Error("Kein Sensorservice für $id gefunden.");
                    $started[$id] = $now;
                    $status = 'Kein Service';
                }
                $scheduler->markStarted((string) $id, $started[$id]);
                $this->report->record((string) $id, $started[$id]->getTimestamp(),
                    $elapsed[$id] ?? 0, $count, count($ids), $status);
            }

            $snapshot = $this->report->snapshot($scheduler->deviceSettings(), $now);
            foreach ($snapshot['devices'] as $row) {
                if (isset($started[$row['id']])) {
                    $this->report->addLine($row);
                }
            }
            foreach ($allData as &$result) {
                if (isset($systemSnapshots[$result['sensorID'] ?? ''])
                    && is_array($result['sensorValue']['system'] ?? null)) {
                    $result['sensorValue']['system']['collectorConfig']['pollReport'] = $snapshot;
                }
            }
            unset($result);
        }
        return $allData;
    }

    public function pollLines(): array
    {
        return $this->report->lines();
    }

    /** Wertet outputMode einheitlich für die Ergebnisse aller Fetcher aus. */
    private function applyOutputModes(array $data, array $sensors): array
    {
        $configById = [];
        foreach ($sensors as $sensor) {
            $configById[(string) $sensor['sensorID']] = $sensor;
        }

        foreach ($data as $key => &$result) {
            if (!is_array($result)) {
                continue;
            }
            $sensorID = (string) ($result['sensorID'] ?? $key);
            $sensor = $configById[$sensorID] ?? null;
            $value = $result['sensorValue'] ?? null;
            if ($sensor === null || !is_numeric($value)) {
                continue;
            }

            $outputMode = strtolower(trim((string) ($sensor['outputMode'] ?? 'absolute')));
            // Zählerdifferenzen werden erst beim Abruf des History-Charts berechnet.
            if ($outputMode === '' || $outputMode === 'absolute' || $outputMode === 'counter') {
                continue;
            }

            $start = new \DateTimeImmutable('today midnight');
            $startTimestamp = match ($outputMode) {
                'daily' => $start->getTimestamp(),
                'woche' => $start->modify('-7 days')->getTimestamp(),
                'monat' => $start->modify('-30 days')->getTimestamp(),
                'jahr' => $start->modify('-365 days')->getTimestamp(),
                default => null,
            };
            if ($startTimestamp === null) {
                $this->logger->Info("Unbekannter outputMode '$outputMode' fuer Sensor $sensorID; Wert bleibt absolut.");
                continue;
            }

            $firstValue = $this->getFirstNumericValueSince((int) $sensor['id'], $startTimestamp);
            if ($firstValue === null) {
                // Erster Messwert der Periode: als Basis unverändert zurückgeben und speichern.
                continue;
            }

            $currentValue = (float) $value;
            $result['sensorValue'] = $currentValue >= $firstValue
                ? $currentValue - $firstValue
                : $currentValue; // Zählerrücksetzung
        }
        unset($result);

        return $data;
    }

    private function getFirstNumericValueSince(int $sensor, int $start): ?float
    {
        $stmt = $this->db->prepare(
            'SELECT sensorValue
               FROM tl_coh_sensorvalue
              WHERE sensor = ? AND tstamp >= ?
              ORDER BY tstamp ASC, id ASC
              LIMIT 1'
        );
        if (!$stmt) {
            throw new \RuntimeException('prepare(first outputMode value) failed: ' . $this->db->error);
        }
        $stmt->bind_param('ii', $sensor, $start);
        $stmt->execute();
        $stmt->bind_result($value);
        $found = $stmt->fetch();
        $stmt->close();

        return $found && is_numeric($value) ? (float) $value : null;
    }

    /**
     * Liefert die konfigurierten Sensoren fuer die Konsolen-Auswahl.
     * Die Quelle kann vollstaendig oder als Teiltext angegeben werden.
     */
    public function getSensorOverview(?string $source = null): array
    {
        $sql = "SELECT sensor.sensorID, sensor.sensorLokalId, sensor.sensorTitle, sensor.sensorSource
                  FROM tl_coh_sensors AS sensor
              ORDER BY sensor.sensorSource, sensor.sensorTitle, sensor.sensorID";
        $res = $this->db->query($sql);
        if (!$res) {
            throw new \RuntimeException('Sensorliste konnte nicht gelesen werden: ' . $this->db->error);
        }

        $source = $source !== null ? strtolower(trim($source)) : null;
        $sensors = [];
        while ($row = $res->fetch_assoc()) {
            $sourceId = trim((string) ($row['sensorSource'] ?? ''));
            if ($source !== null && $source !== ''
                && strpos(strtolower($sourceId), $source) === false) {
                continue;
            }
            $sensors[] = [
                'sensorID' => (string) ($row['sensorID'] ?? ''),
                'sensorLokalId' => (string) ($row['sensorLokalId'] ?? ''),
                'sensorTitle' => (string) ($row['sensorTitle'] ?? ''),
                'source' => $sourceId,
            ];
        }
        $res->free();
        return $sensors;
    }

    /** Liefert die vollstaendige Sensor-Konfiguration ohne verknuepfte Geraetedaten. */
    public function getSensorDetails(array $selection): array
    {
        $res = $this->db->query("SELECT * FROM tl_coh_sensors ORDER BY sensorSource, sensorTitle, sensorID");
        if (!$res) {
            throw new \RuntimeException('Sensordetails konnten nicht gelesen werden: ' . $this->db->error);
        }

        $details = [];
        while ($sensor = $res->fetch_assoc()) {
            if (!$this->isSelected($sensor, $selection)) {
                continue;
            }
            $details[(string) ($sensor['sensorID'] ?? count($details))] = $sensor;
        }
        $res->free();
        return $details;
    }

    private function isSelected(array $sensor, array $selection): bool
    {
        if ($selection === []) {
            return true;
        }

        $wanted = array_map(static fn ($value): string => strtolower(trim((string) $value)), $selection);
        $candidates = [
            strtolower(trim((string) ($sensor['sensorID'] ?? ''))),
            strtolower(trim((string) ($sensor['sensorTitle'] ?? ''))),
        ];

        return array_intersect($wanted, $candidates) !== [];
    }
}
?>
