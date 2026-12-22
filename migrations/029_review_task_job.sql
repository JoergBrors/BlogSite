-- Verknüpfung Ergebnis → MCP-Auftrag (nur die Auftrags-ID; Nutzdaten bleiben in mcp_jobs). Additiv.
ALTER TABLE review_tasks ADD COLUMN mcp_job_id CHAR(26) NULL AFTER draft_id;
