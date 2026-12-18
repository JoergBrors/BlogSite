-- P4: Zuweisung von Prüfaufgaben. Nur die neutrale Kennung (oid) der übernehmenden Person, kein Name.
ALTER TABLE review_tasks
  ADD COLUMN IF NOT EXISTS assigned_to VARCHAR(64) NULL AFTER state,
  ADD COLUMN IF NOT EXISTS assigned_at DATETIME NULL AFTER assigned_to;
