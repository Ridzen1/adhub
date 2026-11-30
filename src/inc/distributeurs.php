<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/daily.php';

/**
 * Distributeurs automatiques (MyPizzaDoor / Adial), migration 029.
 *
 * Le cron cron/distributeurs/mypizzadoor_sync.php stocke, par machine et par jour,
 * les ventes consolidées (CA, TVA, paiements, produits, pertes) et chaque vente.
 * Ce fichier :
 *   1. reporte le total du jour de la société dans daily_entries (« couverts » = ventes),
 *      pour que tableau de bord, évolution et objectifs fonctionnent sans changement ;
 *   2. fournit les analyses de la page « Ventes des distributeurs ».
 *
 * Une société regroupe toutes ses machines, éventuellement venues de plusieurs comptes.
 * Les machines d'une même société peuvent être affichées côte à côte : c'est un seul
 * commerce (règle « pas de comparaison entre restaurants » non concernée).
 */

/** Vrai si la migration 029 est passée */
function distributeurs_disponibles(): bool
{
    static $ok = null;
    if ($ok === null) {
        try {
            $ok = (bool) get_db()->query("SHOW TABLES LIKE 'distributeur_machines'")->fetchColumn();
        } catch (Throwable $e) {
            $ok = false;
        }
    }
    return $ok;
}

/** Vrai si au moins une machine est reliée à la société */
function societe_a_distributeurs(int $projectId): bool
{
    if (!distributeurs_disponibles()) {
        return false;
    }
    $st = get_db()->prepare("SELECT 1 FROM distributeur_machines WHERE project_id = :p LIMIT 1");
    $st->execute(['p' => $projectId]);
    return (bool) $st->fetchColumn();
}

/** Machines d'une société, actives d'abord */
function distributeurs_machines(int $projectId): array
{
    $st = get_db()->prepare(
        "SELECT id_apd, compte, numero, nom, retire FROM distributeur_machines
         WHERE project_id = :p ORDER BY retire, nom"
    );
    $st->execute(['p' => $projectId]);
    return $st->fetchAll();
}

// ---------------------------------------------------------------------------
// Enregistrement (appelé par le cron)
// ---------------------------------------------------------------------------

function distributeur_enregistrer_machine(string $idApd, string $compte, ?string $numero, string $nom,
                                          ?int $projectId, bool $retire): void
{
    get_db()->prepare(
        "INSERT INTO distributeur_machines (id_apd, compte, numero, nom, project_id, retire)
         VALUES (:id, :c, :n, :nom, :p, :r)
         ON DUPLICATE KEY UPDATE compte = VALUES(compte), numero = VALUES(numero), nom = VALUES(nom),
                                 project_id = VALUES(project_id), retire = VALUES(retire)"
    )->execute(['id' => $idApd, 'c' => $compte, 'n' => $numero, 'nom' => $nom,
                'p' => $projectId ?: null, 'r' => $retire ? 1 : 0]);
}

/**
 * Enregistre la journée d'une machine. $jour : résumé (clés de distributeur_jours) ;
 * $produits : [nom => [vendus, froids, perimes, invendus, prix_total]].
 * Remplace ce qui existait pour ce jour (une nouvelle synchro corrige la précédente).
 */
function distributeur_enregistrer_jour(string $idApd, string $date, array $jour, array $produits): void
{
    $pdo = get_db();
    $cols = ['ca_ttc', 'ca_ht', 'remises', 'cb', 'cb_web', 'autres_paiements', 'produits', 'froids',
             'perimes', 'perimes_montant', 'invendus', 'invendus_montant'];
    $params = ['id' => $idApd, 'j' => $date];
    foreach ($cols as $c) {
        $params[$c] = $jour[$c] ?? 0;
    }
    $pdo->prepare(
        "INSERT INTO distributeur_jours (id_apd, jour, " . implode(', ', $cols) . ")
         VALUES (:id, :j, " . implode(', ', array_map(fn($c) => ":$c", $cols)) . ")
         ON DUPLICATE KEY UPDATE " . implode(', ', array_map(fn($c) => "$c = VALUES($c)", $cols))
    )->execute($params);

    $pdo->prepare("DELETE FROM distributeur_produits WHERE id_apd = :id AND jour = :j")
        ->execute(['id' => $idApd, 'j' => $date]);
    $ins = $pdo->prepare(
        "INSERT INTO distributeur_produits (id_apd, jour, produit, vendus, froids, perimes, invendus, prix_total)
         VALUES (:id, :j, :p, :v, :f, :pe, :i, :px)"
    );
    foreach ($produits as $nom => $p) {
        $ins->execute(['id' => $idApd, 'j' => $date, 'p' => mb_substr($nom, 0, 150),
                       'v' => $p['vendus'] ?? 0, 'f' => $p['froids'] ?? 0, 'pe' => $p['perimes'] ?? 0,
                       'i' => $p['invendus'] ?? 0, 'px' => round($p['prix_total'] ?? 0, 2)]);
    }
}

/**
 * Enregistre les ventes détaillées d'une journée (toutes machines du compte) et met à jour
 * le nombre de ventes de chaque machine. $ventes : liste de
 * [id, id_apd, heure 'Y-m-d H:i:s', montant, nb_produits]. $machines : id_apd du compte.
 */
function distributeur_enregistrer_ventes(string $date, array $machines, array $ventes): int
{
    $pdo = get_db();
    if ($machines) {
        $in = implode(',', array_fill(0, count($machines), '?'));
        $pdo->prepare("DELETE FROM distributeur_ventes WHERE jour = ? AND id_apd IN ($in)")
            ->execute(array_merge([$date], $machines));
    }
    $ins = $pdo->prepare(
        "INSERT INTO distributeur_ventes (id_vente, id_apd, jour, heure, montant, nb_produits)
         VALUES (:id, :apd, :j, :h, :m, :n)
         ON DUPLICATE KEY UPDATE id_apd = VALUES(id_apd), jour = VALUES(jour), heure = VALUES(heure),
                                 montant = VALUES(montant), nb_produits = VALUES(nb_produits)"
    );
    $parMachine = array_fill_keys($machines, 0);
    foreach ($ventes as $v) {
        $ins->execute(['id' => $v['id'], 'apd' => $v['id_apd'], 'j' => $date, 'h' => $v['heure'],
                       'm' => $v['montant'], 'n' => $v['nb_produits']]);
        $parMachine[$v['id_apd']] = ($parMachine[$v['id_apd']] ?? 0) + 1;
    }
    $maj = $pdo->prepare("UPDATE distributeur_jours SET ventes = :n WHERE id_apd = :id AND jour = :j");
    foreach ($parMachine as $apd => $n) {
        $maj->execute(['n' => $n, 'id' => $apd, 'j' => $date]);
    }
    return count($ventes);
}

/**
 * Reporte le total du jour de la société dans daily_entries. Une journée saisie à la main
 * est conservée, sauf $force. « Couverts » = nombre de ventes (ou de produits si le détail
 * des ventes manque). Renvoie un message court pour le journal du cron.
 */
function distributeur_maj_saisie(int $projectId, string $jour, bool $force = false): string
{
    $st = get_db()->prepare(
        "SELECT COUNT(*) AS machines, SUM(dj.ca_ttc) AS ttc, SUM(dj.ca_ht) AS ht, SUM(dj.remises) AS remises,
                SUM(dj.produits) AS produits, SUM(dj.ventes) AS ventes, SUM(dj.ventes IS NULL) AS sans_detail
         FROM distributeur_jours dj JOIN distributeur_machines m ON m.id_apd = dj.id_apd
         WHERE m.project_id = :p AND dj.jour = :j"
    );
    $st->execute(['p' => $projectId, 'j' => $jour]);
    $r = $st->fetch();
    if (!$r || (int) $r['machines'] === 0) {
        return 'aucune donnée, rien écrit';
    }
    // Produits importés sans le fichier du chiffre d'affaires : ne pas écrire un CA à 0
    if ((float) $r['ttc'] <= 0 && (int) $r['produits'] > 0) {
        return "chiffre d'affaires pas encore importé, rien écrit";
    }

    $existante = get_daily_entry($projectId, $jour);
    if ($existante && $existante['source'] !== 'api' && !$force) {
        return "déjà saisi ({$existante['source']}), conservé";
    }

    $ttc = round((float) $r['ttc'], 2);
    $avecVentes = (int) $r['sans_detail'] === 0;
    $nb = $avecVentes ? (int) $r['ventes'] : (int) $r['produits'];
    upsert_daily_entry($projectId, $jour, $ttc, $nb,
        'Distributeurs : ' . ($avecVentes ? 'couverts = ventes' : 'couverts = produits vendus'), 'api', null, [
            'ca_ht'        => round((float) $r['ht'], 2),
            'remises'      => (float) $r['remises'] > 0 ? round((float) $r['remises'], 2) : null,
            'ticket_moyen' => $nb > 0 ? round($ttc / $nb, 2) : null,
        ]);
    return sprintf('CA %.2f €, %d %s', $ttc, $nb, $avecVentes ? 'ventes' : 'produits');
}

// ---------------------------------------------------------------------------
// Analyses (page « Ventes des distributeurs »)
// ---------------------------------------------------------------------------

function distributeur_requete(string $sql, array $params): array
{
    $st = get_db()->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

/** Totaux d'une période pour la société */
function distributeur_totaux(int $projectId, string $du, string $au): array
{
    $r = distributeur_requete(
        "SELECT COUNT(DISTINCT dj.jour) AS jours, COALESCE(SUM(dj.ca_ttc),0) AS ca_ttc, COALESCE(SUM(dj.ca_ht),0) AS ca_ht,
                COALESCE(SUM(dj.remises),0) AS remises, COALESCE(SUM(dj.cb),0) AS cb, COALESCE(SUM(dj.cb_web),0) AS cb_web,
                COALESCE(SUM(dj.autres_paiements),0) AS autres, COALESCE(SUM(dj.produits),0) AS produits,
                COALESCE(SUM(dj.froids),0) AS froids, COALESCE(SUM(dj.perimes),0) AS perimes,
                COALESCE(SUM(dj.perimes_montant),0) AS perimes_montant, COALESCE(SUM(dj.invendus),0) AS invendus,
                COALESCE(SUM(dj.ventes),0) AS ventes,
                -- CA et produits des seules journées dont on a le détail des ventes (ticket moyen juste)
                COALESCE(SUM(CASE WHEN dj.ventes IS NOT NULL THEN dj.ca_ttc END),0) AS ca_avec_ventes,
                COALESCE(SUM(CASE WHEN dj.ventes IS NOT NULL THEN dj.produits END),0) AS produits_avec_ventes
         FROM distributeur_jours dj JOIN distributeur_machines m ON m.id_apd = dj.id_apd
         WHERE m.project_id = :p AND dj.jour BETWEEN :du AND :au",
        ['p' => $projectId, 'du' => $du, 'au' => $au]
    )[0];
    foreach ($r as $k => $v) {
        $r[$k] = (float) $v;
    }
    $r['ticket_moyen'] = $r['ventes'] > 0 ? $r['ca_avec_ventes'] / $r['ventes'] : null;
    $r['produits_par_vente'] = $r['ventes'] > 0 && $r['produits_avec_ventes'] > 0 ? $r['produits_avec_ventes'] / $r['ventes'] : null;
    return $r;
}

/** Totaux de la même période un an plus tôt (364 jours : même jour de la semaine) */
function distributeur_totaux_n1(int $projectId, string $du, string $au): array
{
    $d = (new DateTimeImmutable($du))->modify('-364 days')->format('Y-m-d');
    $a = (new DateTimeImmutable($au))->modify('-364 days')->format('Y-m-d');
    return distributeur_totaux($projectId, $d, $a) + ['du' => $d, 'au' => $a];
}

function distributeur_par_jour(int $projectId, string $du, string $au): array
{
    return distributeur_requete(
        "SELECT dj.jour, SUM(dj.ca_ttc) AS ca_ttc, SUM(dj.produits) AS produits, SUM(dj.ventes) AS ventes,
                SUM(dj.perimes) AS perimes
         FROM distributeur_jours dj JOIN distributeur_machines m ON m.id_apd = dj.id_apd
         WHERE m.project_id = :p AND dj.jour BETWEEN :du AND :au
         GROUP BY dj.jour ORDER BY dj.jour",
        ['p' => $projectId, 'du' => $du, 'au' => $au]
    );
}

function distributeur_par_machine(int $projectId, string $du, string $au): array
{
    return distributeur_requete(
        "SELECT m.id_apd, m.numero, m.nom, m.compte, m.retire,
                COUNT(DISTINCT CASE WHEN dj.ca_ttc > 0 THEN dj.jour END) AS jours_ventes,
                COALESCE(SUM(dj.ca_ttc),0) AS ca_ttc, COALESCE(SUM(dj.produits),0) AS produits,
                COALESCE(SUM(dj.ventes),0) AS ventes, COALESCE(SUM(dj.froids),0) AS froids,
                COALESCE(SUM(dj.perimes),0) AS perimes, COALESCE(SUM(dj.perimes_montant),0) AS perimes_montant,
                COALESCE(SUM(dj.remises),0) AS remises,
                COALESCE(SUM(CASE WHEN dj.ventes IS NOT NULL THEN dj.ca_ttc END),0) AS ca_avec_ventes
         FROM distributeur_machines m
         LEFT JOIN distributeur_jours dj ON dj.id_apd = m.id_apd AND dj.jour BETWEEN :du AND :au
         WHERE m.project_id = :p
         GROUP BY m.id_apd, m.numero, m.nom, m.compte, m.retire
         HAVING m.retire = 0 OR ca_ttc > 0
         ORDER BY ca_ttc DESC",
        ['p' => $projectId, 'du' => $du, 'au' => $au]
    );
}

function distributeur_produits_periode(int $projectId, string $du, string $au): array
{
    return distributeur_requete(
        "SELECT dp.produit, SUM(dp.vendus) AS vendus, SUM(dp.froids) AS froids, SUM(dp.perimes) AS perimes,
                SUM(dp.invendus) AS invendus, SUM(dp.prix_total) AS prix_total
         FROM distributeur_produits dp JOIN distributeur_machines m ON m.id_apd = dp.id_apd
         WHERE m.project_id = :p AND dp.jour BETWEEN :du AND :au
         GROUP BY dp.produit HAVING vendus > 0 OR perimes > 0
         ORDER BY vendus DESC, produit",
        ['p' => $projectId, 'du' => $du, 'au' => $au]
    );
}

/** CA et ventes par heure (0-23), depuis le détail des ventes */
function distributeur_par_heure(int $projectId, string $du, string $au): array
{
    return distributeur_requete(
        "SELECT HOUR(v.heure) AS heure, COUNT(*) AS ventes, SUM(v.montant) AS ttc
         FROM distributeur_ventes v JOIN distributeur_machines m ON m.id_apd = v.id_apd
         WHERE m.project_id = :p AND v.jour BETWEEN :du AND :au
         GROUP BY HOUR(v.heure) ORDER BY heure",
        ['p' => $projectId, 'du' => $du, 'au' => $au]
    );
}

/** Moyenne par jour de la semaine (1 = lundi) */
function distributeur_par_jour_semaine(int $projectId, string $du, string $au): array
{
    return distributeur_requete(
        "SELECT WEEKDAY(t.jour) + 1 AS jour_semaine, COUNT(*) AS jours, AVG(t.ttc) AS ca_moyen,
                AVG(t.ventes) AS ventes_moyennes
         FROM (SELECT dj.jour, SUM(dj.ca_ttc) AS ttc, SUM(dj.ventes) AS ventes
               FROM distributeur_jours dj JOIN distributeur_machines m ON m.id_apd = dj.id_apd
               WHERE m.project_id = :p AND dj.jour BETWEEN :du AND :au
               GROUP BY dj.jour) t
         GROUP BY jour_semaine ORDER BY jour_semaine",
        ['p' => $projectId, 'du' => $du, 'au' => $au]
    );
}

/** Dernière synchro réussie des distributeurs */
function distributeur_derniere_synchro(): ?string
{
    try {
        $v = get_db()->query(
            "SELECT MAX(run_at) FROM sync_runs WHERE source = 'mypizzadoor' AND status = 'ok'"
        )->fetchColumn();
        return $v ?: null;
    } catch (Throwable $e) {
        return null;
    }
}
