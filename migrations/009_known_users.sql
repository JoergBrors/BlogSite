-- P5: Benutzerübersicht. Nur pseudonyme Kennung (oid) und Rollenstand der letzten Anmeldung; keine Namen, keine E-Mail-Adressen.
CREATE TABLE IF NOT EXISTS known_users (
  oid        VARCHAR(64) NOT NULL PRIMARY KEY,
  roles      VARCHAR(255) NOT NULL,          -- kommagetrennte, bekannte App Roles zum Zeitpunkt der letzten Anmeldung
  first_seen DATETIME NOT NULL,
  last_login DATETIME NOT NULL,
  logins     INT UNSIGNED NOT NULL DEFAULT 1,
  KEY ix_known_last (last_login)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
