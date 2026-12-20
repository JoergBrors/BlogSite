-- Slice 5 (ADR-AGENT-003): Der zentrale Abrufweg (Scope agent.claim) ist entfernt. Verbindungen behalten agent.sync, das 017 ergaenzt hat.
-- Additiv und wiederholbar: nur der Scope-Eintrag wird entfernt, Historien (Jobs, Ergebnisse, Pruefaufgaben) bleiben unveraendert.
UPDATE connect_connections SET scopes = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', scopes, ','), ',agent.claim,', ',')) WHERE FIND_IN_SET('agent.claim', scopes);
