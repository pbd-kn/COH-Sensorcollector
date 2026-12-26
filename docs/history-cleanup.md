# Monatliche Verdichtung der Sensorhistorie

Der Collector speichert weiterhin die Messungen. Die Bereinigung übernimmt
`execScripts/history-retention.php` unter dem Benutzer peter. Der Cronjob prüft
täglich um 04:17 Uhr Ortszeit, ob der Monat bereits in `tl_coh_history_cleanup`
eingetragen ist. Nach Ausfall oder Fehler folgt am nächsten Tag ein neuer Versuch.
Das Cron-Script lädt die Bereinigungslogik aus `execScripts/HistoryRetention.php`.
Beide Dateien müssen im selben Verzeichnis liegen.
Die frühere Klasse SensorHistoryCleanup wird vom Collector nicht mehr aufgerufen.

## Bericht im Frontend

Unter „Raspberry Systemdaten“ zeigt „Historienbereinigung“ den letzten
abgeschlossenen Monatslauf. Die API ergänzt nur diesen Bericht beim Abruf
von Raspberry_All. Ältere Läufe ohne Detaildaten bleiben als solche erkennbar.
Probeläufe und zurückgerollte Änderungen ersetzen keinen Bericht.
Für bestehende MariaDB-Installationen vor dem Update der PHP-Dateien ausführen

```sql
ALTER TABLE tl_coh_history_cleanup ADD COLUMN IF NOT EXISTS report_json MEDIUMTEXT NULL;
```

Die Spalte enthält die Anzahl verdichteter Zeitfenster und die Lösch- und
Verdichtungszahlen je Sensor. Die Werte werden zusammen mit dem Monatsvermerk
gespeichert. Die gelöschten Messzeilen sind keine Angabe des freien Speicherplatzes.

## Konfiguration

In Contao unter der Collector-Konfiguration die Werte bearbeiten und die
Konfiguration wie gewohnt zum Raspberry übertragen. Die Grenzen sind absolute
Altersangaben ab dem ersten Tag des laufenden Monats, 00:00 Uhr Europe/Berlin.

| cfgID | Vorgabe | Bedeutung |
| --- | ---: | --- |
| historyEnabled | 1 | 0 deaktiviert, 1 aktiviert den Monatslauf |
| historyRawDays | 30 | Ab diesem Stichtag bleiben Originalwerte erhalten |
| historyQuarterDays | 90 | Bis zu diesem Alter ein Wert je 15 Minuten |
| historyHourlyDays | 365 | Danach bis zu diesem Alter ein Wert je Stunde |
| historySixHourYears | 3 | Bis zu diesem Alter sechs Stunden, ältere Werte täglich |

Die Grenzen müssen aufsteigen. Fehlende, doppelte oder ungültige Einstellungen
stoppen den Lauf. Längere Fristen stellen bereits entfernte Daten nicht wieder her.
Die Installation benötigt die Statistik- und Monatstabellen aus
`docs/history-retention.sql`. Die Konfigurations-IDs müssen auf beiden Seiten
übereinstimmen. Bei Neuinstallation die Einstellungen zuerst in Contao anlegen
und übertragen. Der SQL-Teil für Einstellungen ist nur für die Erstbelegung gedacht.

## Schutz und Genauigkeit

Nur numerische Messungen der Typen int und float mit isHistory=1 und outputMode
absolute werden gruppiert. Zähler, JSON, Text, nicht zugeordnete Messungen und
aktuelle Einzelwerte bleiben unberührt. Für jeden Sensor, jede Einheit und jeden
Datentyp bleibt der letzte Originalwert je Zeitfenster erhalten, bei gleichem
Zeitstempel die höchste ID. Kurze Fenster verwenden Unixzeit, lange lokale Tage
und lokale Blöcke ab 00, 06, 12 und 18 Uhr.

`tl_coh_history_stats` speichert für zusammengefasste Werte Anzahl, Summe,
Minimum, Maximum und ersten Wert mit Zeitstempel. Der Mittelwert ist Summe
geteilt durch Anzahl der gespeicherten Messungen. Er ist nicht zeitgewichtet.
Die API liefert diese Zusatzfelder für die Historie. Die KI berücksichtigt sie
bei Zeitraumabfragen. Diagramme mit serverseitiger Mittelung gewichten nach
Anzahl. Der letzte Originalwert bleibt für Einzelpunkte erhalten.

Statistiken gelten jeweils für das gesamte Fenster und werden dem letzten
Zeitstempel zugeordnet. Abfragen, die Fenster schneiden, können nur näherungsweise
beantwortet werden. Innerhalb eines Fensters gehen Detailverlauf und genaue
Zeitpunkte von Spitzen verloren. Weniger Messzeilen bedeuten wegen der
Statistiktabelle und der InnoDB-Speicherverwaltung keine proportionale
Reduktion der Dateigröße.

## Betrieb und Sicherung

Unter /home/peter/scripts/coh/execScripts ausführen

```sh
php history-retention.php --dry-run
php history-retention.php --preview-next
php history-retention.php --backup-only
```

Der alte Aufruf `collect.php --cleanup-dry-run` verwendet dieselbe Vorschau.
Das frühere history-report.php ist eine unabhängige Modellrechnung zum heutigen
Tag. Für die operative Planung gilt die neue Monatsvorschau.

Nur `--monthly` darf nach erfolgreicher Sicherung verdichten. Der Prozess nutzt
die lokale MariaDB-Clientkonfiguration aus ~/.my.cnf. Cron schreibt Ereignisse
und Fehler nach ~/coh/logs/history-retention.log. Die Datenbanksperre verhindert
parallele Monatsläufe. Statistik, Löschungen und Monatseintrag erfolgen gemeinsam
in einer InnoDB-Transaktion.

Vorher erzeugt mariadb-dump ein komprimiertes SQL-Backup mit Messungen,
Statistiken, Monatseinträgen, Einheiten und Typen unter ~/coh/backups/history/.
Die gzip-Prüfung muss erfolgreich sein. Die Sicherungen werden nicht automatisch
gelöscht. Speicherplatz regelmäßig prüfen. Für eine Wiederherstellung zuerst
in einer separaten Datenbank prüfen und seitdem hinzugekommene Messungen
erhalten. Kein ungeprüfter Import über die laufende Datenbank.

## Test

`php tests/history-retention.php` verwendet ausschließlich eine neu angelegte
lokale Testdatenbank mit zufälligem Namen und entfernt sie anschließend.
Port, Benutzer und Passwort können über COH_TEST_DB_PORT, COH_TEST_DB_USER
und COH_TEST_DB_PASSWORD gesetzt werden.
