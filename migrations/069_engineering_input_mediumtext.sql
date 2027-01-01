-- Engineering-Aufträge mit synthetischen Fixtures (bis 2 000 000 Zeichen) passen nicht in TEXT (64 KiB). Wiederholbar, ohne Datenverlust.
ALTER TABLE eng_runs MODIFY COLUMN input MEDIUMTEXT NULL;
