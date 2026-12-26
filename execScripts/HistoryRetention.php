<?php
declare(strict_types=1);

namespace PbdKn\cohSensorcollector;

use DateTimeImmutable;
use DateTimeZone;
use mysqli;
use RuntimeException;

final class HistoryRetention
{
    private const KEYS = ['historyEnabled', 'historyRawDays', 'historyQuarterDays', 'historyHourlyDays', 'historySixHourYears'];

    private function settings(mysqli $db): array
    {
        $cfg = [];
        $result = $db->query("SELECT cfgID,cfgValue FROM tl_coh_cfgcollect WHERE cfgID IN ('".implode("','", self::KEYS)."')");
        foreach ($result as $row) {
            $name = $row['cfgID'];
            if (isset($cfg[$name]) || !preg_match('/^\d{1,5}$/D', $row['cfgValue'])) {
                throw new RuntimeException("Ungültige oder doppelte Einstellung: $name");
            }
            $cfg[$name] = (int) $row['cfgValue'];
        }
        if (array_diff(self::KEYS, array_keys($cfg))) {
            throw new RuntimeException('Historieneinstellungen unvollständig');
        }
        $a = $cfg['historyRawDays'];
        $b = $cfg['historyQuarterDays'];
        $c = $cfg['historyHourlyDays'];
        $y = $cfg['historySixHourYears'];
        if ($cfg['historyEnabled'] > 1 || $a < 1 || $a >= $b || $b >= $c || $c >= 365 * $y || $y > 100) {
            throw new RuntimeException('Erwartet: 0/1 und 0 < Rohdaten < Viertelstunden < Stunden < Jahre × 365');
        }
        return $cfg;
    }

    public function run(mysqli $db, ?callable $backup = null, ?DateTimeImmutable $now = null): array
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $zone = new DateTimeZone('Europe/Berlin');
        $now = ($now ?? new DateTimeImmutable())->setTimezone($zone);
        $month = $now->format('Y-m');
        $date = $now->modify('first day of this month')->setTime(0, 0);
        $name = $db->query('SELECT DATABASE()')->fetch_row()[0];
        $lock = 'coh_history_cleanup_'.substr(hash('sha256', $name), 0, 20);
        if ((int) $db->query("SELECT GET_LOCK('$lock',0)")->fetch_row()[0] !== 1) {
            return ['status' => 'busy'];
        }
        try {
            $cfg = $this->settings($db);
            if (!$cfg['historyEnabled'] && $backup) return ['status' => 'disabled'];
            if ($backup && $db->query("SELECT month FROM tl_coh_history_cleanup WHERE month='$month'")->num_rows) {
                return ['status' => 'already_done', 'month' => $month];
            }
            $raw = $date->modify('-'.$cfg['historyRawDays'].' days')->getTimestamp();
            $quarter = $date->modify('-'.$cfg['historyQuarterDays'].' days')->getTimestamp();
            $hour = $date->modify('-'.$cfg['historyHourlyDays'].' days')->getTimestamp();
            $six = $date->modify('-'.$cfg['historySixHourYears'].' years')->getTimestamp();
            $stats = ['month' => $month, 'rawFrom' => $raw, 'groups' => 0, 'removable' => 0, 'bySensor' => []];
            if ($backup) {
                $engines = $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
                    AND table_name IN ('tl_coh_sensorvalue','tl_coh_history_stats','tl_coh_history_cleanup') AND engine='InnoDB'")->fetch_row()[0];
                if ((int) $engines !== 3) throw new RuntimeException('InnoDB-Tabellen fehlen');
                $stats['backup'] = $backup();
                if (empty($stats['backup'])) throw new RuntimeException('Sicherung fehlt');
            }
            $db->begin_transaction($backup ? MYSQLI_TRANS_START_READ_WRITE : MYSQLI_TRANS_START_READ_ONLY);
            try {
                if ($this->settings($db) != $cfg) throw new RuntimeException('Konfiguration geändert');
                $details = [];
                $sensors = $db->query("SELECT id,sensorID FROM tl_coh_sensors WHERE isHistory='1' AND outputMode='absolute' ORDER BY id"
                    .($backup ? ' FOR UPDATE' : ''));
                foreach ($sensors as $sensor) {
                    $id = (int) $sensor['id'];
                    $before = $stats['groups'];
                    $rows = $db->query("SELECT v.id,v.tstamp,v.sensorValue,v.einheit,v.sensorType,
                        a.sample_count,a.sample_sum,a.sample_min,a.sample_max,a.first_stamp,a.sample_first
                        FROM tl_coh_sensorvalue v
                        JOIN tl_coh_sensortypen t ON t.id=v.sensorType
                        LEFT JOIN tl_coh_history_stats a ON a.value_id=v.id
                        WHERE v.sensor=$id AND v.tstamp<$raw AND t.text IN ('int','float')
                        ORDER BY v.tstamp,v.id".($backup ? ' FOR UPDATE' : ''));
                    $groups = [];
                    $previous = null;
                    $pending = [];
                    $remove = [];
                    $flush = static function () use (&$groups, &$pending, &$remove, &$stats, $id, $db, $backup): void {
                        foreach ($groups as $g) {
                            if (count($g['ids']) < 2) continue;
                            $keep = array_pop($g['ids']);
                            $n = count($g['ids']);
                            $stats['removable'] += $n;
                            ++$stats['groups'];
                            $stats['bySensor'][$id] = ($stats['bySensor'][$id] ?? 0) + $n;
                            if (!$backup) continue;
                            array_push($remove, ...$g['ids']);
                            $pending[] = '('.implode(',', [$keep, $g['count'], json_encode($g['sum'], JSON_THROW_ON_ERROR),
                                json_encode($g['min'], JSON_THROW_ON_ERROR), json_encode($g['max'], JSON_THROW_ON_ERROR),
                                $g['first'], json_encode($g['value'], JSON_THROW_ON_ERROR)]).')';
                        }
                        $groups = [];
                        if (!$pending) return;
                        $db->query('INSERT INTO tl_coh_history_stats (value_id,sample_count,sample_sum,sample_min,sample_max,first_stamp,sample_first) VALUES '
                            .implode(',', $pending).' ON DUPLICATE KEY UPDATE sample_count=VALUES(sample_count),sample_sum=VALUES(sample_sum),
                            sample_min=VALUES(sample_min),sample_max=VALUES(sample_max),first_stamp=VALUES(first_stamp),sample_first=VALUES(sample_first)');
                        $ids = implode(',', $remove);
                        $db->query("DELETE FROM tl_coh_history_stats WHERE value_id IN ($ids)");
                        $db->query("DELETE FROM tl_coh_sensorvalue WHERE sensor=$id AND id IN ($ids)");
                        if ($db->affected_rows !== count($remove)) throw new RuntimeException('Zeilenzahl geändert');
                        $pending = $remove = [];
                    };
                    foreach ($rows as $row) {
                        if (!is_numeric($row['sensorValue']) || !is_finite((float) $row['sensorValue'])) continue;
                        $ts = (int) $row['tstamp'];
                        $local = $date->setTimestamp($ts);
                        $day = $local->format('Ymd');
                        if ($day !== $previous) $flush();
                        $previous = $day;
                        $bucket = match (true) {
                            $ts >= $quarter => 'q'.intdiv($ts, 900),
                            $ts >= $hour => 'h'.intdiv($ts, 3600),
                            $ts >= $six => 's'.intdiv((int) $local->format('H'), 6),
                            default => 'day',
                        };
                        $key = $bucket.':'.$row['einheit'].':'.$row['sensorType'];
                        $groups[$key] ??= ['ids'=>[], 'count'=>0, 'sum'=>0.0, 'min'=>INF, 'max'=>-INF,
                            'first'=>(int) ($row['first_stamp'] ?? $ts), 'value'=>(float) ($row['sample_first'] ?? $row['sensorValue'])];
                        $g = &$groups[$key];
                        $g['ids'][] = (int) $row['id'];
                        $g['count'] += (int) ($row['sample_count'] ?? 1);
                        $g['sum'] += (float) ($row['sample_sum'] ?? $row['sensorValue']);
                        $g['min'] = min($g['min'], (float) ($row['sample_min'] ?? $row['sensorValue']));
                        $g['max'] = max($g['max'], (float) ($row['sample_max'] ?? $row['sensorValue']));
                        unset($g);
                    }
                    $flush();
                    if (isset($stats['bySensor'][$id])) {
                        $details[] = [
                            'sensor' => $sensor['sensorID'],
                            'deleted' => $stats['bySensor'][$id],
                            'groups' => $stats['groups'] - $before,
                        ];
                    }
                }
                if ($backup) {
                    $report = json_encode(['groups' => $stats['groups'], 'sensors' => $details], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    $stmt = $db->prepare('INSERT INTO tl_coh_history_cleanup (month,cutoff,deleted,completed_at,report_json) VALUES (?,?,?,UNIX_TIMESTAMP(),?)');
                    $stmt->bind_param('siis', $month, $raw, $stats['removable'], $report);
                    $stmt->execute();
                    $stmt->close();
                }
                $db->commit();
                return ['status' => $backup ? 'completed' : 'dry_run'] + $stats;
            } catch (\Throwable $e) {
                $db->rollback();
                throw $e;
            }
        } finally {
            $db->query("SELECT RELEASE_LOCK('$lock')");
        }
    }
}
