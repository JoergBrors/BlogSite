-- Themen-Abonnements (ADR-PUBLIC-007): topic = '' abonniert den ganzen Bereich, sonst nur Artikel mit diesem Thema (area: blog = technisch inkl. KI-Recherche, outside = persönlich).
ALTER TABLE subscriptions ADD COLUMN topic VARCHAR(100) NOT NULL DEFAULT '' AFTER area;
ALTER TABLE subscriptions DROP KEY uq_sub;
ALTER TABLE subscriptions ADD UNIQUE KEY uq_sub (email_sha, area, topic);
