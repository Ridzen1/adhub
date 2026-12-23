-- Migration 032 : suppression de la société « SCI JAURES » (2026-12).
-- Elle venait d'un ancien organigramme (migration 010) et n'existe pas.
-- Ne touche jamais SAS JAURES / CHEZ COME (le restaurant Chez Côme).
--
-- Sécurité : la société n'est supprimée QUE si rien n'y est rattaché
-- (chiffres, caisses, banques, Qalimo, Pennylane, documents, associés,
-- liens de détention, objectifs, biens et prêts, distributeurs...).
-- Si le contrôle trouve quelque chose, rien n'est effacé : le dernier tableau
-- affiché dit ce qui bloque.
-- Seuls les droits d'accès en lecture (donnés d'office à toutes les sociétés
-- par les migrations 021/022) sont retirés avec elle.
--
-- À passer une fois dans phpMyAdmin. Peut être relancée sans risque.
SET NAMES utf8mb4;

SET @sci := (SELECT MIN(id) FROM projects WHERE UPPER(TRIM(name)) = 'SCI JAURES');

-- 1. Contrôle : une ligne par table, avec le nombre d'éléments rattachés
DROP TEMPORARY TABLE IF EXISTS tmp_sci_jaures;
CREATE TEMPORARY TABLE tmp_sci_jaures (element VARCHAR(80), nb INT);
INSERT INTO tmp_sci_jaures
          SELECT 'Liens de détention',            COUNT(*) FROM project_links           WHERE project_id_a = @sci OR project_id_b = @sci
UNION ALL SELECT 'Associés',                      COUNT(*) FROM project_associates      WHERE project_id = @sci
UNION ALL SELECT 'Dossiers documents',            COUNT(*) FROM document_categories     WHERE project_id = @sci
UNION ALL SELECT 'Suivi mensuel (revenus/charges)', COUNT(*) FROM financial_entries     WHERE project_id = @sci
UNION ALL SELECT 'Saisies journalières',          COUNT(*) FROM daily_entries           WHERE project_id = @sci
UNION ALL SELECT 'Charges fixes',                 COUNT(*) FROM fixed_charges           WHERE project_id = @sci
UNION ALL SELECT 'Caisses reliées',               COUNT(*) FROM caisse_etablissements   WHERE project_id = @sci
UNION ALL SELECT 'Z L''Addition par courriel',    COUNT(*) FROM laddition_z_ventes      WHERE project_id = @sci
UNION ALL SELECT 'Distributeurs',                 COUNT(*) FROM distributeur_machines   WHERE project_id = @sci
UNION ALL SELECT 'Objectifs de CA',               COUNT(*) FROM objectifs_ca            WHERE project_id = @sci
UNION ALL SELECT 'Sociétés Pennylane reliées',    COUNT(*) FROM pennylane_societes      WHERE project_id = @sci
UNION ALL SELECT 'Profils Qalimo reliés',         COUNT(*) FROM qalimo_profils          WHERE project_id = @sci
UNION ALL SELECT 'Comptes bancaires Qalimo',      COUNT(*) FROM qalimo_comptes          WHERE project_id = @sci
UNION ALL SELECT 'Biens et prêts (société)',      COUNT(*) FROM biens_societes          WHERE project_id = @sci;

SET @bloquant := (SELECT COALESCE(SUM(nb), 0) FROM tmp_sci_jaures);

SET @acces := (SELECT COUNT(*) FROM project_user_access WHERE project_id = @sci);

-- 2. Suppression, seulement si rien n'est rattaché
DELETE FROM project_user_access
WHERE project_id = @sci AND @bloquant = 0;

DELETE FROM projects
WHERE id = @sci AND @bloquant = 0
  AND UPPER(TRIM(name)) = 'SCI JAURES';

-- 3. Compte rendu (un seul tableau, lisible dans phpMyAdmin)
SELECT 'Résultat' AS controle,
  CASE
    WHEN @sci IS NULL THEN 'SCI JAURES introuvable : déjà supprimée, rien à faire.'
    WHEN @bloquant > 0 THEN 'RIEN SUPPRIMÉ : des éléments sont rattachés (lignes ci-dessous).'
    ELSE CONCAT('SCI JAURES (id ', @sci, ') vide : supprimée, avec ', @acces, ' accès en lecture.')
  END AS detail
UNION ALL
SELECT element, CONCAT(nb, ' élément(s) rattaché(s)') FROM tmp_sci_jaures WHERE nb > 0
UNION ALL
SELECT 'Société restante', CONCAT('id ', id, ' : ', name, ' (', status, ')')
FROM projects WHERE UPPER(name) LIKE '%JAURES%';

DROP TEMPORARY TABLE IF EXISTS tmp_sci_jaures;
