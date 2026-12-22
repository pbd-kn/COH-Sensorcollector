<?php
declare(strict_types=1);

namespace PbdKn\cohSensorcollector;

final class CollectorConsole
{
    private static function printSensorResults(array $results): void
    {
        if ($results === []) {
            echo "Der Sensor wurde gefunden, aber seine Quelle hat keinen Messwert geliefert.\n";
            echo "Bitte die unmittelbar davor ausgegebenen Fetcher-, Netzwerk- oder API-Fehler pruefen.\n";
            return;
        }
        echo "\nRequest-Ergebnis:\n";
        echo json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    }

    private static function printSensorDetails(array $details): void
    {
        echo "\nSensor-Konfiguration:\n";
        echo json_encode($details, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    }

    private static function printSensorOverview(array $sensors): void
    {
        if ($sensors === []) {
            echo "Keine passenden Sensoren gefunden.\n";
            return;
        }

        printf("%-28s %-32s %-42s %s\n", 'sensorID', 'sensorLokalId', 'Sensortitel', 'Quelle');
        echo str_repeat('-', 120) . PHP_EOL;
        foreach ($sensors as $sensor) {
            printf(
                "%-28s %-32s %-42s %s\n",
                (string) $sensor['sensorID'],
                (string) $sensor['sensorLokalId'],
                (string) $sensor['sensorTitle'],
                (string) $sensor['source']
            );
        }
        echo count($sensors) . " Sensor(en) gefunden.\n";
    }

    /**
     * Konsoleneingabe mit Befehlshistorie und Cursor-Unterstuetzung.
     * Ohne PHP-Readline-Erweiterung wird automatisch STDIN verwendet.
     */
    private static function readConsoleCommand(string $prompt): string|false
    {
        if (function_exists('readline')) {
            $line = readline($prompt);
            if ($line !== false && trim($line) !== '' && function_exists('readline_add_history')) {
                readline_add_history($line);
            }
            return $line;
        }

        echo $prompt;
        return fgets(STDIN);
    }

    public static function runConsoleTest(SensorManager $manager, mysql_dialog $db, Logger $logger): bool
    {
        $writeToDb = false;
        echo PHP_EOL;
        echo "============================================================\n";
        echo " Sensor-Collector: Test- und Konsolenmodus\n";
        echo "============================================================\n";
        echo " Sicherheit: Das Schreiben in die Datenbank ist AUS.\n";
        echo "\n";
        echo " Verfuegbare Befehle:\n";
        echo "\n";
        echo "   list\n";
        echo "      Zeigt alle konfigurierten Sensoren an.\n";
        echo "\n";
        echo "   list <Quelle>\n";
        echo "      Zeigt nur Sensoren der angegebenen Quelle an.\n";
        echo "      Beispiel: list tasmota\n";
        echo "\n";
        echo "   sources\n";
        echo "      Zeigt alle vorhandenen Sensorquellen an.\n";
        echo "\n";
        echo "   sensor <Name oder ID>\n";
        echo "      Liest genau einen Sensor und zeigt das Ergebnis an.\n";
        echo "      Die Datenbank wird dabei niemals veraendert.\n";
        echo "\n";
        echo "   ids <ID1> <ID2> ...\n";
        echo "      Liest mehrere Sensoren nacheinander ein.\n";
        echo "      Ob gespeichert wird, bestimmt 'write on' bzw. 'write off'.\n";
        echo "\n";
        echo "   ids source <Quelle>\n";
        echo "      Liest alle Sensoren der angegebenen Quelle ein.\n";
        echo "      Beispiel: ids source IQbox\n";
        echo "\n";
        echo "   write on | write off\n";
        echo "      Schaltet das Speichern fuer den Befehl 'ids' ein oder aus.\n";
        echo "\n";
        echo "   debug on | debug off\n";
        echo "      Schaltet die ausfuehrlichen Debug-Ausgaben ein oder aus.\n";
        echo "\n";
        echo "   run\n";
        echo "      Startet den normalen Endlosbetrieb mit Poll- und Sleep-Zeit.\n";
        echo "\n";
        echo "   q\n";
        echo "      Beendet das Programm.\n";
        echo "\n";
        echo "   help\n";
        echo "      Zeigt die Kurzuebersicht der Befehle erneut an.\n";
        echo "============================================================\n";
        echo PHP_EOL;
        if (!function_exists('readline')) {
            echo "Hinweis: PHP-Readline ist nicht installiert. Pfeiltasten und Befehlshistorie sind daher nicht verfuegbar.\n";
            echo "Auf Raspberry Pi OS kann die Erweiterung in der Regel mit 'sudo apt install php-readline' installiert werden.\n\n";
        }

        $debugEnabled = $logger->isDebug();
        while (true) {
            $line = self::readConsoleCommand('collect> ');
            if ($line === false) {
                return false;
            }
            $parts = preg_split('/[\s,;]+/', trim($line), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($parts === []) {
                continue;
            }
            $command = strtolower((string) array_shift($parts));

            if ($command === 'q' || $command === 'quit' || $command === 'exit') {
                return false;
            }
            if ($command === 'run') {
                return true;
            }
            if ($command === 'help' || $command === '?') {
                echo "list [Quelle]      alle Sensoren oder Sensoren einer Quelle anzeigen\n";
                echo "sources            alle vorhandenen Quellen anzeigen\n";
                echo "sensor <Name/ID>   einen Sensor testen (immer ohne DB-Schreiben)\n";
                echo "ids <IDs...>       mehrere Sensoren abarbeiten\n";
                echo "ids source <Quelle> alle Sensoren einer Quelle abarbeiten\n";
                echo "write on|off       DB-Schreiben fuer 'ids' ein-/ausschalten\n";
                echo "debug on|off       ausfuehrliche Debug-Ausgaben ein-/ausschalten\n";
                echo "run                normalen Endlosbetrieb mit Sleep starten\n";
                echo "q                  Programm beenden\n";
                continue;
            }
            if ($command === 'list') {
                try {
                    $source = $parts === [] ? null : implode(' ', $parts);
                    self::printSensorOverview($manager->getSensorOverview($source));
                } catch (\Throwable $e) {
                    $logger->Error('Console list failed: ' . $e->getMessage());
                    echo 'Fehler: ' . $e->getMessage() . PHP_EOL;
                }
                continue;
            }
            if ($command === 'sources') {
                try {
                    $sources = [];
                    foreach ($manager->getSensorOverview() as $sensor) {
                        $key = (string) $sensor['source'];
                        $sources[$key] = true;
                    }
                    foreach ($sources as $sourceId => $_present) {
                        echo $sourceId . PHP_EOL;
                    }
                    echo count($sources) . " Quelle(n) gefunden.\n";
                } catch (\Throwable $e) {
                    $logger->Error('Console sources failed: ' . $e->getMessage());
                    echo 'Fehler: ' . $e->getMessage() . PHP_EOL;
                }
                continue;
            }
            if ($command === 'write') {
                $value = strtolower((string) ($parts[0] ?? ''));
                if (!in_array($value, ['on', 'off', '1', '0'], true)) {
                    echo "Bitte 'write on' oder 'write off' verwenden.\n";
                    continue;
                }
                $writeToDb = in_array($value, ['on', '1'], true);
                echo 'DB-Schreiben: ' . ($writeToDb ? 'EIN' : 'AUS') . PHP_EOL;
                continue;
            }
            if ($command === 'debug') {
                $value = strtolower((string) ($parts[0] ?? ''));
                if (!in_array($value, ['on', 'off', '1', '0'], true)) {
                    echo "Bitte 'debug on' oder 'debug off' verwenden.\n";
                    continue;
                }
                $debugEnabled = in_array($value, ['on', '1'], true);
                // Die Override-Einstellung bleibt auch dann aktiv, wenn ein Fetcher
                // intern seinen eigenen Debug-Status setzt.
                $logger->setDebugOverride($debugEnabled);
                $logger->setDebugToConsole($debugEnabled);
                echo 'Debug-Ausgaben: ' . ($debugEnabled ? 'EIN' : 'AUS') . PHP_EOL;
                continue;
            }
            if ($command === 'sensor' || $command === 'ids') {
                if ($parts === []) {
                    echo "Mindestens einen Sensornamen bzw. eine sensorID angeben.\n";
                    continue;
                }
                if ($command === 'ids' && strtolower((string) ($parts[0] ?? '')) === 'source') {
                    array_shift($parts);
                    $source = trim(implode(' ', $parts));
                    if ($source === '') {
                        echo "Bitte eine Quelle angeben, zum Beispiel: ids source IQbox\n";
                        continue;
                    }
                    $sourceSensors = $manager->getSensorOverview($source);
                    if ($sourceSensors === []) {
                        echo "Keine Sensoren fuer die Quelle '$source' gefunden.\n";
                        echo "Mit 'sources' werden alle vorhandenen Quellen angezeigt.\n";
                        continue;
                    }
                    $selection = array_map(
                        static fn (array $sensor): string => (string) $sensor['sensorID'],
                        $sourceSensors
                    );
                    echo count($selection) . " Sensor(en) der Quelle '$source' ausgewaehlt.\n";
                } else {
                    $selection = $command === 'sensor' ? [implode(' ', $parts)] : $parts;
                }
                $allowWrite = $command === 'ids' && $writeToDb;
                try {
                    $knownSensors = $manager->getSensorOverview();
                    $knownNames = [];
                    foreach ($knownSensors as $knownSensor) {
                        $knownNames[] = strtolower(trim((string) $knownSensor['sensorID']));
                        $knownNames[] = strtolower(trim((string) $knownSensor['sensorTitle']));
                    }
                    $unknown = array_values(array_filter(
                        $selection,
                        static fn ($selected): bool => !in_array(strtolower(trim((string) $selected)), $knownNames, true)
                    ));
                    if ($unknown !== []) {
                        echo "Unbekannte Sensor-Auswahl: " . implode(', ', $unknown) . PHP_EOL;
                        echo "Mit 'list' werden alle gueltigen Sensor-IDs angezeigt.\n";
                        continue;
                    }

                    if ($debugEnabled) {
                        self::printSensorDetails($manager->getSensorDetails($selection));
                    }

                    // Im Testmodus keine History-Zaehler veraendern.
                    $results = $manager->fetchSensors($selection, false);
                    self::printSensorResults($results);
                    if ($allowWrite) {
                        $count = SensorValueStore::saveSensors($db, $logger, $results);
                        echo "$count Sensorwert(e) in die DB geschrieben.\n";
                    } else {
                        echo "DB unveraendert.\n";
                    }
                } catch (\Throwable $e) {
                    $logger->Error('Console test failed: ' . $e->getMessage());
                    echo 'Fehler: ' . $e->getMessage() . PHP_EOL;
                }
                continue;
            }
            echo "Unbekannter Befehl '$command'. Mit 'help' werden die Befehle angezeigt.\n";
        }
    }
}
