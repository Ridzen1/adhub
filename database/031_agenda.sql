-- Migration 031 : agenda partagé (onglet « Agenda » de la barre du haut).
-- Réservé aux comptes listés dans src/inc/agenda.php (Laetitia, Arnaud, admin Kader).
-- Chaque rendez-vous appartient à une personne (user_id) ; tous les comptes
-- autorisés voient tous les rendez-vous. À passer une fois dans phpMyAdmin.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS agenda_rdv (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  user_id    INT NOT NULL COMMENT 'Personne dont c''est le rendez-vous',
  titre      VARCHAR(150) NOT NULL,
  debut      DATETIME NOT NULL,
  fin        DATETIME NOT NULL,
  journee    TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = journée entière (heures ignorées)',
  lieu       VARCHAR(190) NULL,
  notes      TEXT NULL,
  cree_par   INT NULL,
  modifie_par INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_periode (debut, fin),
  KEY idx_personne (user_id, debut),
  CONSTRAINT agenda_rdv_personne FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT agenda_rdv_createur FOREIGN KEY (cree_par) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT agenda_rdv_modifieur FOREIGN KEY (modifie_par) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
