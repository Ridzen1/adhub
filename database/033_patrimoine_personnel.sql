-- Migration 033 — Patrimoine personnel d'Arnaud (vue « façon Finary » de la page Patrimoine)
--
-- patrimoine_actifs : ce qu'Arnaud possède en propre, hors sociétés du groupe
--   (comptes-titres, assurance-vie, crypto, métaux, montres, biens perso, comptes, dettes…).
--   Saisi dans Patrimoine → Gérer ses actifs. Aucune donnée n'est écrite ici.
-- patrimoine_photos : une photo par jour du patrimoine net, pour tracer la courbe d'évolution.
--
-- À passer une fois dans phpMyAdmin. Relançable sans erreur.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS patrimoine_actifs (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  categorie      VARCHAR(30)   NOT NULL,          -- voir PATRIMOINE_CATEGORIES dans inc/patrimoine_perso.php
  nom            VARCHAR(150)  NOT NULL,
  etablissement  VARCHAR(100)  NULL,              -- Trade Republic, eToro, banque, assureur…
  code           VARCHAR(60)   NULL,              -- ISIN, ticker ou identifiant CoinGecko (bitcoin, zcash…)
  quantite       DECIMAL(20,8) NULL,
  prix_revient   DECIMAL(14,2) NULL,              -- ce qu'il a payé au total (pour la plus-value)
  valeur         DECIMAL(14,2) NULL,              -- valeur actuelle totale (pour une dette : capital restant dû)
  valeur_maj_le  DATE          NULL,
  cours_auto     TINYINT(1)    NOT NULL DEFAULT 0, -- 1 = valeur recalculée chaque nuit (crypto : quantité × cours)
  notes          VARCHAR(255)  NULL,
  actif          TINYINT(1)    NOT NULL DEFAULT 1, -- 0 = vendu / clos, gardé pour l'historique
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_categorie (categorie)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS patrimoine_photos (
  jour            DATE          NOT NULL PRIMARY KEY,
  actifs_perso    DECIMAL(14,2) NOT NULL DEFAULT 0,
  dettes_perso    DECIMAL(14,2) NOT NULL DEFAULT 0,
  parts_societes  DECIMAL(14,2) NOT NULL DEFAULT 0,  -- sa part de la trésorerie + de l'immobilier net des sociétés
  net             DECIMAL(14,2) NOT NULL DEFAULT 0,
  detail          TEXT          NULL,                -- JSON : montant par catégorie
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
