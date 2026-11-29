-- Migration 029 — Distributeurs automatiques (MyPizzaDoor / Adial)
-- À exécuter une fois :
--   o2switch : phpMyAdmin > base ADHUB > Importer ce fichier
--   local    : Get-Content database/029_distributeurs.sql -Raw | docker compose exec -T db mysql -uroot -proot dashboard
--
-- Le script cron/distributeurs/mypizzadoor_sync.php remplit ces tables chaque nuit,
-- puis reporte le total de la journée de la société dans daily_entries (source 'api') :
-- tableau de bord, évolution et objectifs fonctionnent sans changement.
-- Une société peut regrouper les machines de plusieurs comptes MyPizzaDoor.

SET NAMES utf8mb4;

-- Une ligne par distributeur, reliée à une société ADHUB (config/distributeurs.local.php)
CREATE TABLE IF NOT EXISTS distributeur_machines (
    id_apd      VARCHAR(80)  NOT NULL,          -- identifiant Adial de la machine
    compte      VARCHAR(100) NOT NULL,          -- libellé du compte MyPizzaDoor (config)
    numero      VARCHAR(40)  NULL,              -- numéro affiché sur le site (ex. 1496)
    nom         VARCHAR(255) NOT NULL,          -- ex. Romilly-sur-Seine
    project_id  INT          NULL,
    retire      TINYINT(1)   NOT NULL DEFAULT 0,
    synced_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_apd),
    KEY idx_project (project_id),
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Résumé d'une journée pour une machine (ventes consolidées)
CREATE TABLE IF NOT EXISTS distributeur_jours (
    id_apd            VARCHAR(80)   NOT NULL,
    jour              DATE          NOT NULL,
    ca_ttc            DECIMAL(12,2) NOT NULL DEFAULT 0,
    ca_ht             DECIMAL(12,2) NOT NULL DEFAULT 0,
    remises           DECIMAL(12,2) NOT NULL DEFAULT 0,
    cb                DECIMAL(12,2) NOT NULL DEFAULT 0,   -- carte sur la machine
    cb_web            DECIMAL(12,2) NOT NULL DEFAULT 0,   -- carte en ligne (click & collect)
    autres_paiements  DECIMAL(12,2) NOT NULL DEFAULT 0,   -- espèces, cartes privatives, comptes prépayés
    produits          INT           NOT NULL DEFAULT 0,   -- produits vendus
    froids            INT           NOT NULL DEFAULT 0,   -- vendus froids (non réchauffés)
    perimes           INT           NOT NULL DEFAULT 0,   -- jetés car périmés
    perimes_montant   DECIMAL(12,2) NOT NULL DEFAULT 0,
    invendus          INT           NOT NULL DEFAULT 0,
    invendus_montant  DECIMAL(12,2) NOT NULL DEFAULT 0,
    ventes            INT           NULL,                 -- nombre de ventes (tickets), depuis le détail
    synced_at         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_apd, jour),
    KEY idx_jour (jour)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Produits vendus et pertes, par machine, jour et recette
CREATE TABLE IF NOT EXISTS distributeur_produits (
    id_apd     VARCHAR(80)   NOT NULL,
    jour       DATE          NOT NULL,
    produit    VARCHAR(150)  NOT NULL,
    vendus     INT           NOT NULL DEFAULT 0,
    froids     INT           NOT NULL DEFAULT 0,
    perimes    INT           NOT NULL DEFAULT 0,
    invendus   INT           NOT NULL DEFAULT 0,
    prix_total DECIMAL(12,2) NOT NULL DEFAULT 0,   -- prix catalogue des produits vendus
    PRIMARY KEY (id_apd, jour, produit),
    KEY idx_jour (jour)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Chaque vente, à la minute près (heures de pointe, ticket moyen)
CREATE TABLE IF NOT EXISTS distributeur_ventes (
    id_vente    VARCHAR(80)   NOT NULL,
    id_apd      VARCHAR(80)   NOT NULL,
    jour        DATE          NOT NULL,
    heure       DATETIME      NOT NULL,
    montant     DECIMAL(12,2) NOT NULL DEFAULT 0,
    nb_produits INT           NOT NULL DEFAULT 0,
    synced_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_vente),
    KEY idx_apd_jour (id_apd, jour)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
