<?php
declare(strict_types=1);

namespace PbdKn\cohSensorcollector;

final class SensorValueStore
{
    private static function getSensorReference(mysql_dialog $db, string $sensorID): array
    {
        $stmt = $db->prepare('SELECT id, isHistory, history FROM tl_coh_sensors WHERE sensorID = ? LIMIT 1');
        if (!$stmt) throw new \RuntimeException('prepare(sensor reference) failed');
        $stmt->bind_param('s', $sensorID);
        $stmt->execute();
        $stmt->bind_result($id, $isHistory, $history);
        if (!$stmt->fetch()) {
            $stmt->close();
            throw new \RuntimeException("Unbekannter Sensor '$sensorID'");
        }
        $stmt->close();
        return ['id' => (int) $id, 'isHistory' => (string) $isHistory === '1', 'history' => (int) $history];
    }

    private static function getLookupReference(mysql_dialog $db, string $table, string $text): int
    {
        if (!in_array($table, ['tl_coh_sensoreinheiten', 'tl_coh_sensortypen'], true)) {
            throw new \InvalidArgumentException('Ungueltige Nachschlagetabelle');
        }
        static $cache = [];
        $key = $table . "\0" . $text;
        if (isset($cache[$key])) return $cache[$key];
        // Vorhandene Eintraege zuerst lesen: INSERT ... ON DUPLICATE KEY
        // verbraucht auch bei Treffern AUTO_INCREMENT-IDs (hier TINYINT).
        $lookup = $db->prepare("SELECT id FROM `$table` WHERE `text` = ? LIMIT 1");
        if (!$lookup) throw new \RuntimeException("prepare lookup $table failed");
        $lookup->bind_param('s', $text);
        $lookup->execute();
        $lookup->bind_result($existingId);
        $found = $lookup->fetch();
        $lookup->close();
        if ($found) return $cache[$key] = (int) $existingId;
        $stmt = $db->prepare("INSERT INTO `$table` (`text`) VALUES (?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)");
        if (!$stmt) throw new \RuntimeException("prepare lookup $table failed");
        $stmt->bind_param('s', $text);
        $stmt->execute();
        $id = (int)$stmt->insert_id;
        $stmt->close();
        return $cache[$key] = $id;
    }

    private static function insertOrTouchHistory(
        mysql_dialog $db,
        int $sensor,
        int $tstamp,
        string $sensorValue,
        int $einheit,
        int $sensorType,
        Logger $logger,
        bool $alwaysUpdate = false,
        int $checkpointSeconds = 0
    ): void {
        $db->begin_transaction();

        try {
            // Letzten Eintrag holen & sperren
            $sqlLast = "SELECT id,
                           tstamp,
                           TRIM(sensorValue)       AS v,
                           einheit,
                           sensorType
                      FROM tl_coh_sensorvalue
                     WHERE sensor = ?
                     ORDER BY id DESC
                     LIMIT 1
                     FOR UPDATE";

            $stmt = $db->prepare($sqlLast);
            if (!$stmt) {
                $logger->Error("Skip history insert: empty value for sensorID=$sensorID");
                $db->commit();
                return;
            }

            $stmt->bind_param('i', $sensor);
            $stmt->execute();
            $stmt->bind_result($lastId, $lastTstamp, $lastVal, $lastEinheit, $lastType);
            $hasLast = $stmt->fetch();
            $stmt->close();

            $curVal      = trim($sensorValue);

            if ($curVal === '') {
                //$logger->debugMe("Skip history insert: empty value for sensorID=$sensorID");
                $logger->Info("Skip insert: empty value fuer Sensorindex $sensor");
                $db->commit();
                return;
            }

            // Vergleich: jetzt ALLES berücksichtigen
            $isSame =
                $hasLast &&
                $lastVal      === $curVal &&
                (int)$lastEinheit === $einheit &&
                (int)$lastType === $sensorType;

            if ($alwaysUpdate && $hasLast) {
                // JSON-Sammelsensoren sind aktuelle Snapshots: auch bei geaendertem
                // Inhalt die bestehende Zeile aktualisieren, statt Historie anzulegen.
                $upd = "UPDATE tl_coh_sensorvalue
                       SET tstamp = ?, sensorValue = ?, einheit = ?, sensorType = ?
                     WHERE id = ?";
                $stmtU = $db->prepare($upd);
                if (!$stmtU) {
                    $logger->Error("prepare(update touch) failed: " . $db->error);
                    $db->commit();
                    return;
                }

                $stmtU->bind_param('isiii', $tstamp, $sensorValue, $einheit, $sensorType, $lastId);

                if (!$stmtU->execute()) {
                    $logger->Error("exec(update touch) failed: " . $stmtU->error);
                    $db->commit();
                    return;
                }

                $stmtU->close();
                //$logger->debugMe("Touch history: id=$lastId, sensorID=$sensorID, tstamp=$tstamp");
                $logger->debugMe("Touch insert: id=$lastId, sensor=$sensor, tstamp=$tstamp");
            } elseif (!$isSame || ($checkpointSeconds > 0 && $tstamp - (int) $lastTstamp >= $checkpointSeconds)) {
                // INSERT (auch wenn nur Einheit geändert wurde!)
                $ins = "INSERT INTO tl_coh_sensorvalue
                       (tstamp, sensor, sensorValue, einheit, sensorType)
                    VALUES (?, ?, ?, ?, ?)";

                $stmtI = $db->prepare($ins);
                if (!$stmtI) {
                    $logger->Error("prepare(insert hist) failed: " . $db->error);
                    $db->commit();
                    return;
                }

                $stmtI->bind_param('iisii', $tstamp, $sensor, $sensorValue, $einheit, $sensorType);

                if (!$stmtI->execute()) {
                    $logger->Error("exec(insert hist) failed: " . $stmtI->error);
                    $db->commit();
                    $stmtI->close();
                    return;
                }

                $stmtI->close();

                $logger->debugMe(
                    "Insert history: sensor=$sensor, tstamp=$tstamp, value=[" .
                    var_export($sensorValue, true) . "], einheit=$einheit"
                );
            } else {
                // Gleicher History-Wert innerhalb des Kontrollintervalls: weder
                // neuen Datensatz anlegen noch den Zeitpunkt des Messpunkts ändern.
                $logger->debugMe("Skip unchanged history: sensor=$sensor, lastTstamp=$lastTstamp");
            }

            $db->commit();

        } catch (\Throwable $e) {
            $db->rollback();
            $logger->Error($e->getMessage());
            throw $e;
        }
    }

    /** Speichert die Ergebnisse eines Abfragelaufs. */
    public static function saveSensors(mysql_dialog $db, Logger $logger, array $arrResults ): int
    {
        //$logger->Info("saveSensors len " . count($arrResults));

        $now = time();
        $anz = 0;
        foreach ($arrResults as $result) {
            // Normalisieren
            $sensorID        = trim((string)($result['sensorID']        ?? ''));
            $rawSensorValue  = $result['sensorValue'] ?? '';
            $sensorValue     = is_array($rawSensorValue) || is_object($rawSensorValue)
                ? (string)json_encode($rawSensorValue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : (string)$rawSensorValue;
            $sensorEinheit   = (string)($result['sensorEinheit']        ?? '');
            $sensorValueType = (string)($result['sensorValueType']      ?? '');
            $tstamp          = time();
            if ($sensorID === '') {
                $logger->Error("Leere sensorID in fetchAll()-Result – Eintrag wird uebersprungen ($anz)");
                continue;
            }
            // History-Flag holen (kein JOIN mit tl_coh_sensorvalue!)
            try {
                $sensorReference = self::getSensorReference($db, $sensorID);
                $isHistoryActive = $sensorReference['isHistory'];
                $history = $sensorReference['history'];
            } catch (\Throwable $e) {
                $logger->Error("history lookup failed for sensorID='$sensorID': " . $e->getMessage());
                continue;
            }

            // Logging für versteckte Unterschiede
            $logger->debugMe(sprintf( 'SID raw="%s" len=%d hex=%s', $sensorID, strlen($sensorID), bin2hex($sensorID)));

            try {
                $isJson = SensorValueNormalizer::isJsonSensorValue($sensorValue);
                if ($isJson) {
                    $sensorValue = SensorValueNormalizer::normalizeJsonSensorValue($sensorValue) ?? $sensorValue;
                    $sensorEinheit = 'json';
                    $sensorValueType = 'json';
                } else {
                    [$sensorValue, $sensorEinheit] = SensorValueNormalizer::normalizePowerEnergyUnit($sensorValue, $sensorEinheit);
                }
                $einheitReference = self::getLookupReference($db, 'tl_coh_sensoreinheiten', trim($sensorEinheit));
                $typeReference = self::getLookupReference($db, 'tl_coh_sensortypen', trim($sensorValueType));
                // Ohne History sowie bei JSON-Sammelsensoren wird genau eine aktuelle
                // Zeile gepflegt. History-Sensoren speichern jede Aenderung; je nach
                // Auswahl kommt bei konstantem Wert ein Kontrollpunkt hinzu.
                $alwaysUpdate = $isJson || !$isHistoryActive;
                $checkpointSeconds = $isHistoryActive ? match ($history) {
                    2 => 3600,
                    3 => 86400,
                    4 => 604800,
                    5 => 2592000,
                    default => 0,
                } : 0;
                self::insertOrTouchHistory(
                    $db,
                    $sensorReference['id'],
                    $tstamp,
                    $sensorValue,
                    $einheitReference,
                    $typeReference,
                    $logger,
                    $alwaysUpdate,
                    $checkpointSeconds
                );
            } catch (\Throwable $e) {
                // Fehler pro Sensor protokollieren, weiter mit dem nächsten
                $logger->Error("processing failed for sensorID='$sensorID': " . $e->getMessage());
            }
            $anz++;
        }
        //$logger->Info("saveSensors geschrieben $anz " . count($arrResults));
        return $anz;
    }
}
