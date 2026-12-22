<?php

namespace PbdKn\cohSensorcollector\Sensor;



use PbdKn\cohSensorcollector\SimpleHttpClient;
use PbdKn\cohSensorcollector\Logger;
use PbdKn\cohSensorcollector\Sensor\SensorFetcherInterface;
use PbdKn\cohSensorcollector\mysql_dialog;

class RaspberryService implements SensorFetcherInterface
{

    public function __construct( private mysql_dialog $db, private Logger $logger, private SimpleHttpClient $httpClient) {}   
     
    public function supports( $sensor): bool
    {
        return strtolower($sensor['sensorSource']) === 'raspberry';
    }
    public function fetch( $sensor): ?array
    {
        try {
            $this->logger->debugMe("raspberry: Sensor {$sensor['sensorID']} liefert {$value} W");    
/*
            $this->connection->update('tl_coh_sensors', [
                'lastUpdated' => time(),
                'lastValue'   => $value,
                'lastError'   => '',
            ], ['id' => $sensor['id']]);
*/
            return null;    // fetch wird nicht untestützt
        } catch (\Throwable $e) {
            $message = "raspberry: Fehler bei Sensor {$sensor['sensorID']}: " . $e->getMessage();
           $this->logger->debugMe($message);
/*
            $this->connection->update('tl_coh_sensors', [
                'lastError' => $e->getMessage()
            ], ['id' => $sensor['id']]);
*/
            return null;
        }
        
    }
    public function fetchArr(array $sensors): ?array // neue Methode
    {   
        $res=array();
        $statusSnapshot = null;
        try {
            if (count($sensors) > 0) {
                $url=$sensors[0]['geraeteUrl'];
                if ($url && !str_starts_with($url, 'http://') && !str_starts_with($url, 'https://')) {
                    $url = 'http://' . $url;
                }
            } 
            $this->logger->debugMe('raspberry Sensorservice  url '.$url.' len sensors:'.count($sensors));    

            if (!$url) {
                $message = "raspberry: keine url  Sensor {$sensors[0]->sensorID}";


/*
                $this->connection->update('tl_coh_sensors', [
                    'lastError' => $message
                ], ['id' => $sensor['id']]);
*/
                return null;
            }
            $this->logger->debugMe('raspberry Sensorservice vor schleife count:  '.count($sensors));    
            // Zugriff auf Werte, z.B.:
            foreach ($sensors as $sensor) {
                $this->logger->debugMe('raspberry Sensorservice  lese  '.$sensor['sensorID']);
                $lokalAccess=$sensor['sensorID'];
                if (empty($sensor['sensorLokalId'])) {
                    $this->logger->Error('raspberry transFormProcedur für SensorID '.$sensor['sensorID'].' darf nicht leer sein.Kommando für Raspberrry');  
                } else {
                    $lokalAccess=$sensor['sensorLokalId'];
                }

                if ($this->isStatusPath((string) $lokalAccess)) {
                    $statusSnapshot ??= $this->getStatusSnapshot();
                    $value = $this->statusValue($statusSnapshot, (string) $lokalAccess);
                } else {
                    $value = $this->raspBerryCmd($url,$lokalAccess);
                }
                if ($value === '' || $value === null) {
                    $this->logger->Error('raspberry raspBerryCmd für SensorID '.$sensor['sensorID']." lokaladress $lokalAccess value empty");  
                }
                $einheit=$sensor['sensorEinheit'];
                $valueType = $sensor['sensorValueType'];
                if (is_array($value) || is_object($value)) {
                    $einheit = 'json';
                    $valueType = 'json';
                }
                if (!empty($sensor['transFormProcedur']) && $sensor['transFormProcedur'] !== '-') {
                    if (method_exists($this, $sensor['transFormProcedur'])) {
                        $arr = $this->{$sensor['transFormProcedur']}($value);
                        $einheit=$arr['einheit'];                    
                        $value= $arr['wert'];
                    } else {
                        $this->logger->Error('raspberry transFormProcedur '.$sensor['transFormProcedur'].' für SensorID  '.$sensor['sensorID'].' existiert nicht');  
                    }                 
                }                   
                $logValue = is_array($value) || is_object($value)
                    ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : (string) $value;
                $this->logger->debugMe('raspberry Sensorservice SensorID  '.$sensor['sensorID']." lokalAccess $lokalAccess value $logValue Einheit $einheit");
                $res[$sensor['sensorID']] = [
                    'sensorID'        => $sensor['sensorID'],
                    'sensorValue'     => $value,
                    'sensorEinheit'   => $einheit,
                    'sensorValueType' => $valueType,
                    'sensorSource'    => $sensor['sensorSource'],
                ];
                //$this->logger->debugMe("sensorID ".$sensor['sensorID']." value: $value");
/*
                $this->connection->update('tl_coh_sensors', [
                        'lastUpdated' => time(),
                        'lastValue' => $value,
                        'lastError' => '',
                        ], ['id' => $sensor['id']]);
*/
            }
            $this->logger->debugMe('raspberry Sensorservice nach schleife res count:  '.count($res));    
            return $res;
        } catch (\Throwable $e) {
            $message = "raspberry: Fehler bei : " . $e->getMessage();
            $this->logger->debugMe($message);    
/*
            $this->connection->update('tl_coh_sensors', [
                'lastError' => $e->getMessage()
            ], ['id' => $sensor['id']]);
*/
            return null;
        }
        return $res;
    }

    private function getStatusSnapshot(): ?array
    {
        $token = $this->getApiToken();
        if ($token === '') {
            $this->logger->Error('Raspberry: COH_API_TOKEN ist nicht konfiguriert.');
            return null;
        }
        $url = 'http://127.0.0.1/api/coh/raspberry-status.php?token=' . rawurlencode($token);
        $payload = $this->httpClient->getJson($url, 15);
        if (!is_array($payload) || empty($payload['ok']) || !is_array($payload['values'] ?? null)) {
            $this->logger->Error('Raspberry: lokale Status-API lieferte keine gueltigen values.');
            return null;
        }

        // Nur die vier öffentlichen Einstellungen in Raspberry_All übernehmen.
        $config = [];
        try {
            $rows = $this->db->query("SELECT cfgID, cfgValue FROM tl_coh_cfgcollect
                WHERE cfgID IN ('pollTime','pollTimeHeizung','debug','zieltempheizungsteuerung') ORDER BY id");
            while ($row = $rows->fetch_assoc()) {
                $config[$row['cfgID']] = $row['cfgValue'];
            }
            $rows->free();
        } catch (\Throwable $e) {
            $this->logger->Error('Raspberry: Konfiguration konnte nicht gelesen werden.');
        }
        $payload['values']['system']['collectorConfig'] = $config;
        return $payload;
    }

    /**
     * Liest den API-Token aus der Dienstumgebung. Bei einem manuellen Aufruf
     * von collect.php steht die systemd-Umgebung nicht zur Verfuegung; dann
     * wird dieselbe lokale, nicht versionierte Datei wie in der Status-API
     * verwendet. Der Token wird niemals protokolliert.
     */
    private function getApiToken(): string
    {
        $token = getenv('COH_API_TOKEN');
        if (is_string($token) && trim($token) !== '') {
            return trim($token);
        }

        foreach (['/home/peter/scripts/coh/.env.local', dirname(__DIR__, 2) . '/.env.local'] as $file) {
            if (!is_readable($file)) {
                continue;
            }
            $values = parse_ini_file($file, false, INI_SCANNER_RAW);
            $token = is_array($values) ? ($values['COH_API_TOKEN'] ?? '') : '';
            if (is_string($token) && trim($token) !== '') {
                return trim($token, " \t\n\r\0\x0B\"'");
            }
        }

        return '';
    }

    private function isStatusPath(string $path): bool
    {
        $normalized = strtolower(trim($path));

        return $normalized === 'raspberry.all'
            || $normalized === 'raspberry.system'
            || $normalized === 'raspberry.heating'
            || $normalized === 'raspberry.backup'
            || str_starts_with($normalized, 'raspberry.system.')
            || str_starts_with($normalized, 'raspberry.heating.')
            || str_starts_with($normalized, 'raspberry.backup.')
            || str_starts_with($normalized, 'system.')
            || str_starts_with($normalized, 'heating.')
            || str_starts_with($normalized, 'backup.');
    }

    private function statusValue(?array $snapshot, string $path): mixed
    {
        if (!is_array($snapshot) || !is_array($snapshot['values'] ?? null)) {
            return null;
        }

        $values = $snapshot['values'];
        $normalized = trim($path);
        if (strcasecmp($normalized, 'raspberry.all') === 0) {
            return $values;
        }
        if (str_starts_with(strtolower($normalized), 'raspberry.')) {
            $normalized = substr($normalized, strlen('raspberry.'));
        }

        $value = $values;
        foreach (explode('.', $normalized) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                $this->logger->Error("Raspberry: Statuspfad '$path' ist nicht verfügbar.");
                return null;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    private function raspBerryCmd($url,$cmd) {
        // Whitelist für erlaubte Kommandos
        $whitelist = ['checkPhpHeizungserver.sh', 
            'logfile_protokoll.sh',
            'heizung-server-configjson.php',
            'myOtherCommand',
            'checkSensorCollectorServer.sh',
            'check_disk_usage.sh'];  
            
        // Zerlege den String anhand der Doppelpunkte
        $parts = explode(':', $cmd);

        // Erwartet mindestens 3 Teile: [exec, command, Befehl]
        if (count($parts) >= 3) {
            $action = $parts[0];   // z. B. 'exec'
            $type   = $parts[1];   // z. B. 'command'
            $value  = $parts[2];   // z. B. 'checkPhpHeizungserver'
            if ($type === 'command') {
                if (!in_array($value, $whitelist, true)) {
                    $this->logger->Error("raspberry Nicht erlaubter Befehl: $value");
                    return null;  
                }
                $this->logger->debugMe("raspberry action: $action");
                if ($action === 'exec' ) {
                    // exec Command ausführen (Pfad optional anpassen)
                        $output = shell_exec("bash ".__DIR__."/RaspberryExecScripts/$value");
//echo "Action $action" . "bash ".__DIR__."/RaspberryExecScripts/$value"." Result: $output\n ";
//                        $output = shell_exec("bash /etc/coh/scripts/execScripts/$value");
                        $this->logger->debugMe("raspberry Result: $output");
                        return $output;
                }
                if ($action === 'php' ) {
                    // php Command ausführen (Pfad optional anpassen)
                    // php:command:heizung-server-configjson.php:json:Heizintervalle
                        $retval = shell_exec("/usr/bin/php ".__DIR__."/RaspberryExecScripts/$value");
                        if (count($parts) >= 3) {   // konvertierung nach evtl: json
                            if ($parts[3] == 'json') {
                                $this->logger->debugMe("raspberry read php script: $value");
                                //$this->logger->debugMe("raspberry read: $retval");    
                                $retval = json_decode($retval, true);   // json als array
                                if (count($parts) >= 4) {                                
                                    $retval=$retval[$parts[4]];    // hole wert aus json
                                    if (is_array($retval)) {
                                        $retval = json_encode($retval);
                                    }
                                }
                                $this->logger->debugMe("raspberry Json Result: $retval");
                            }
                        }
                        return $retval;
                }
            } else {
                $this->logger->Error("raspberry Nicht vom Typ exec:command: $value");
                return null;  
            }
        } else {
            $this->logger->Error("raspberry ungültiges Format: url $url  $cmd");
            return null;  
        }
    }
}
?>
