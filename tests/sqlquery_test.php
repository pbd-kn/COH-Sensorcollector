<?php
declare(strict_types=1);

require __DIR__.'/../var/www/html/api/coh/sqlquery.php';

foreach ([
    "SELECT s.sensorID FROM tl_coh_sensors s WHERE s.sensorID='SyrVol';",
    'WITH q_a AS (SELECT 1 AS q_wert) SELECT SUM(q_wert) AS q_sum FROM q_a',
    'SELECT LAG(v.sensorValue) OVER (ORDER BY v.tstamp) AS q_alt FROM tl_coh_sensorvalue v',
] as $sql) {
    cohReadQuery($sql);
}
foreach ([
    'SELECT 1; SELECT 2', 'SELECT 1 /* comment */', 'SELECT @q_x',
    'SELECT q_unknown(1)', 'SELECT * FROM other_table', 'DELETE FROM tl_coh_sensors',
    'SELECT 1 INTO q_table', 'SELECT 1 FOR UPDATE', 'SELECT '.str_repeat('1', 16000),
] as $sql) {
    try {
        cohReadQuery($sql);
        throw new RuntimeException('Unexpected acceptance');
    } catch (InvalidArgumentException) {
    }
}
echo "OK\n";
