-- Migration 030 : CRM prospects immobiliers intégré à ADHUB (onglet « Prospects »).
-- Les comptes sont ceux d'ADHUB (table users) : pas de table de comptes ni de
-- tentatives de connexion propres au CRM. À passer une fois dans phpMyAdmin.
SET NAMES utf8mb4;

-- Fiches : prospects location, prospects vente, biens. Contenu JSON chiffré (AES-256-GCM) ;
-- quelques colonnes non sensibles en clair pour les requêtes.
CREATE TABLE IF NOT EXISTS crm_fiches (
  col ENUM('location','vente','biens') NOT NULL,
  id VARCHAR(40) NOT NULL,
  data MEDIUMTEXT NOT NULL,
  qualif VARCHAR(20) NULL,
  statut VARCHAR(60) NULL,
  relance DATE NULL,
  op VARCHAR(10) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  created_by INT UNSIGNED NULL,
  updated_by INT UNSIGNED NULL,
  PRIMARY KEY (col, id),
  KEY idx_relance (col, relance),
  KEY idx_qualif (col, qualif)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS crm_settings (
  k VARCHAR(40) PRIMARY KEY,
  v TEXT NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS crm_meta (
  k VARCHAR(40) PRIMARY KEY,
  v BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB;
INSERT IGNORE INTO crm_meta (k, v) VALUES ('rev', 1);

-- Journal des actions (traçabilité RGPD). user_id = users.id d'ADHUB.
CREATE TABLE IF NOT EXISTS crm_audit (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  user_id INT UNSIGNED NULL,
  action VARCHAR(30) NOT NULL,
  col VARCHAR(16) NULL,
  fiche_id VARCHAR(40) NULL,
  detail VARCHAR(255) NULL,
  ip VARCHAR(45) NULL,
  KEY idx_at (at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
