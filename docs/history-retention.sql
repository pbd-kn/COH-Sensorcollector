CREATE TABLE IF NOT EXISTS tl_coh_history_stats (
 value_id bigint unsigned NOT NULL PRIMARY KEY,
 sample_count bigint unsigned NOT NULL,
 sample_sum double NOT NULL,
 sample_min double NOT NULL,
 sample_max double NOT NULL,
 first_stamp int unsigned NOT NULL,
 sample_first double NOT NULL
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS tl_coh_history_cleanup (
 month char(7) NOT NULL PRIMARY KEY, cutoff int unsigned NOT NULL,
 deleted bigint unsigned NOT NULL DEFAULT 0, completed_at int unsigned NOT NULL,
 report_json MEDIUMTEXT NULL
) ENGINE=InnoDB;
INSERT INTO tl_coh_cfgcollect (tstamp,cfgID,beschreibung,cfgValue) SELECT UNIX_TIMESTAMP(),'historyEnabled','Historienbereinigung monatlich aktiv (1 = ja, 0 = nein)','1' WHERE NOT EXISTS (SELECT 1 FROM tl_coh_cfgcollect WHERE cfgID='historyEnabled');
INSERT INTO tl_coh_cfgcollect (tstamp,cfgID,beschreibung,cfgValue) SELECT UNIX_TIMESTAMP(),'historyRawDays','Originalwerte behalten bis (Tage)','30' WHERE NOT EXISTS (SELECT 1 FROM tl_coh_cfgcollect WHERE cfgID='historyRawDays');
INSERT INTO tl_coh_cfgcollect (tstamp,cfgID,beschreibung,cfgValue) SELECT UNIX_TIMESTAMP(),'historyQuarterDays','15-Minuten-Werte behalten bis (Tage)','90' WHERE NOT EXISTS (SELECT 1 FROM tl_coh_cfgcollect WHERE cfgID='historyQuarterDays');
INSERT INTO tl_coh_cfgcollect (tstamp,cfgID,beschreibung,cfgValue) SELECT UNIX_TIMESTAMP(),'historyHourlyDays','Stundenwerte behalten bis (Tage)','365' WHERE NOT EXISTS (SELECT 1 FROM tl_coh_cfgcollect WHERE cfgID='historyHourlyDays');
INSERT INTO tl_coh_cfgcollect (tstamp,cfgID,beschreibung,cfgValue) SELECT UNIX_TIMESTAMP(),'historySixHourYears','6-Stunden-Werte behalten bis (Jahre), danach Tageswerte','3' WHERE NOT EXISTS (SELECT 1 FROM tl_coh_cfgcollect WHERE cfgID='historySixHourYears');
