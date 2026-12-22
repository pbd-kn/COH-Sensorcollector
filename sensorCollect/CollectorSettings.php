<?php
declare(strict_types=1);

namespace PbdKn\cohSensorcollector;

final class CollectorSettings
{
    public static function loadCollectorConfiguration(mysql_dialog $db, Logger $logger): int
    {
        $res = $db->query("SELECT * FROM tl_coh_cfgcollect");
        if (!$res) {
            throw new \RuntimeException("cfg query failed: " . $db->error);
        }

        $debug = false;
        $pollTime = 15;
        while ($cfg = $res->fetch_assoc()) {
            $logger->debugMe('cfgID: '.$cfg['cfgID'].' beschreibung: '.$cfg['beschreibung'].' cfgValue: '.$cfg['cfgValue']);
            if ($cfg['cfgID'] === 'debug') {
                $debug = ((int) $cfg['cfgValue'] !== 0);
            } elseif ($cfg['cfgID'] === 'pollTime') {
                $pollTime = max(1, (int) $cfg['cfgValue']);
            }
        }
        $res->free();
        $logger->setDebug($debug);
        return $pollTime;
    }

}
