-- KI-Agent-Pool (ADR-INFRA-006): Agenten, die als MCP- bzw. Crawler-Server laufen. Die Konfiguration liegt NUR verschlüsselt
-- (Schlüsselring des Blog-Servers, ConfigVault) in der Datenbank; ausgeliefert wird sie age-verschlüsselt an den Empfängerschlüssel des Agenten.
-- Private age-Schlüssel existieren nie hier.
CREATE TABLE IF NOT EXISTS pool_agents (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name               VARCHAR(40) NOT NULL,
  kind               ENUM('research','mcp','crawler') NOT NULL,
  url                VARCHAR(300) NOT NULL,          -- https-Endpunkt des Agenten (Azure Function / Web App), nur Anzeige und Mitglied-Verweis
  audience           VARCHAR(120) NOT NULL,          -- Entra-App-ID-URI des Agenten (Zielgruppe der Tokens)
  machine_oid        CHAR(36) NULL,                  -- Objekt-ID der Managed Identity des Agenten (Abholberechtigung)
  age_recipient      VARCHAR(100) NOT NULL,          -- aktueller öffentlicher age-Empfänger des Agenten
  age_recipient_next VARCHAR(100) NULL,              -- vorgeschlagener neuer Empfänger (Schlüsselaustausch)
  next_confirmed     TINYINT(1) NOT NULL DEFAULT 0,  -- Mensch hat den Fingerabdruck bestätigt
  config_cipher      MEDIUMTEXT NOT NULL,            -- ConfigVault-Chiffrat (Kennung.Base64)
  config_version     INT UNSIGNED NOT NULL DEFAULT 1,
  enabled            TINYINT(1) NOT NULL DEFAULT 1,
  last_fetch_at      DATETIME NULL,
  created_by         VARCHAR(64) NULL,
  created_at         DATETIME NOT NULL,
  updated_at         DATETIME NOT NULL,
  UNIQUE KEY uq_pool_name (name),
  UNIQUE KEY uq_pool_oid (machine_oid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Mitglieder: Ein Pool-Agent nutzt registrierte MCP-Server (mcp_servers) oder andere Pool-Agenten als Quelle. Zyklen sind verboten.
CREATE TABLE IF NOT EXISTS pool_members (
  agent_id      INT UNSIGNED NOT NULL,
  member_kind   ENUM('mcp','agent') NOT NULL,
  member_name   VARCHAR(40) NOT NULL,
  PRIMARY KEY (agent_id, member_kind, member_name),
  CONSTRAINT fk_pm_agent FOREIGN KEY (agent_id) REFERENCES pool_agents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
