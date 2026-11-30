<?php

require_once __DIR__ . '/distributeurs.php';
require_once __DIR__ . '/../cron/caisses/xlsx_reader.php';

/**
 * Import des exports Excel du back-office MyPizzaDoor (bouton « Télécharger »).
 *
 * En attendant un accès automatique accordé par Adial, les ventes se chargent à partir
 * des fichiers téléchargés sur le site. Trois exports sont reconnus, d'après leurs en-têtes :
 *   - « ca »       : Ventes générales, affichage Chiffre d'affaires
 *                    (Date, Distributeur, Remises, CB, CB web, Total HT (x%), Total TVA (x%), Total HT, Total TTC)
 *   - « produits » : Ventes générales, affichage Produits
 *                    (Date, Distributeur, une colonne par recette, Total, Froids, Périmés)
 *   - « ventes »   : Ventes détaillées (Date avec l'heure, Distributeur, Type de vente, Client, Prix,
 *                    Type de paiement, Etat)
 * Chaque export complète les mêmes tables que la synchro (migration 029) : la page
 * « Ventes des distributeurs » et le tableau de bord se remplissent pareil.
 */

const MPD_TYPES_EXPORT = [
    'ca'       => "Ventes générales — chiffre d'affaires",
    'produits' => 'Ventes générales — produits',
    'ventes'   => 'Ventes détaillées',
];

/** Texte d'en-tête normalisé : minuscules, sans accents ni espaces multiples */
function mpd_norm($v): string
{
    $s = mb_strtolower(trim((string) $v));
    $s = strtr($s, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'ç' => 'c', 'ô' => 'o', 'û' => 'u', 'î' => 'i']);
    return preg_replace('/\s+/', ' ', $s);
}

/** Montant écrit « 1 234,50 € », « 13.90 » ou nombre -> float */
function mpd_montant($v): float
{
    if (is_int($v) || is_float($v)) {
        return (float) $v;
    }
    $s = str_replace(["\u{202F}", "\u{00A0}", ' ', '€', 'EUR'], '', (string) $v);
    if (str_contains($s, ',') && str_contains($s, '.')) {
        $s = str_replace('.', '', $s);
    }
    $s = str_replace(',', '.', $s);
    return is_numeric($s) ? (float) $s : 0.0;
}

/** Date et heure d'une vente : « 29/11/2026 00:29:06 » ou numéro de série Excel -> 'Y-m-d H:i:s' */
function mpd_date_heure($v): ?string
{
    if (is_int($v) || is_float($v)) {
        return gmdate('Y-m-d H:i:s', (int) round(($v - 25569) * 86400));
    }
    $v = trim((string) $v);
    if (preg_match('#^(\d{2})/(\d{2})/(\d{4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?)?#', $v, $m)) {
        return sprintf('%s-%s-%s %02d:%s:%s', $m[3], $m[2], $m[1], (int) ($m[4] ?? 0), $m[5] ?? '00', $m[6] ?? '00');
    }
    if (preg_match('#^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2}(?::\d{2})?))?#', $v, $m)) {
        return $m[1] . ' ' . str_pad($m[2] ?? '00:00:00', 8, ':00');
    }
    return null;
}

/**
 * Lit un export et renvoie :
 *   ['type' => ca|produits|ventes, 'lignes' => [...], 'machines' => [noms], 'du', 'au', 'erreurs' => []]
 * Lignes « ca »       : [jour, machine, remises, cb, cb_web, autres, ca_ht, ca_ttc]
 * Lignes « produits » : [jour, machine, produits => [nom => vendus], total, froids, perimes]
 * Lignes « ventes »   : [heure, machine, montant, type, etat]
 */
function mpd_parser_export(array $rows): array
{
    $vide = ['type' => null, 'lignes' => [], 'machines' => [], 'du' => null, 'au' => null, 'erreurs' => []];

    // Ligne d'en-tête : la première qui contient « Date » et « Distributeur »
    $entete = null;
    foreach (array_slice($rows, 0, 20, true) as $i => $r) {
        $n = array_map('mpd_norm', $r);
        if (in_array('date', $n, true) && in_array('distributeur', $n, true)) {
            $entete = $i;
            break;
        }
    }
    if ($entete === null) {
        return ['erreurs' => ["Ce fichier ne ressemble pas à un export MyPizzaDoor (colonnes « Date » et « Distributeur » introuvables)."]] + $vide;
    }
    $cols = array_map('mpd_norm', $rows[$entete]);
    $col  = fn(string $nom) => ($k = array_search($nom, $cols, true)) === false ? null : $k;
    $cDate = $col('date');
    $cDist = $col('distributeur');

    if ($col('total ttc') !== null) {
        $type = 'ca';
    } elseif ($col('froids') !== null || $col('perimes') !== null) {
        $type = 'produits';
    } elseif ($col('prix') !== null) {
        $type = 'ventes';
    } else {
        return ['erreurs' => ["Export MyPizzaDoor non reconnu : utilisez « Télécharger » dans Ventes générales (chiffre d'affaires ou produits) ou dans Ventes détaillées."]] + $vide;
    }

    $lignes = [];
    $machines = [];
    $dates = [];
    foreach (array_slice($rows, $entete + 1, null, true) as $r) {
        $nom = trim((string) ($r[$cDist] ?? ''));
        if ($nom === '' || str_starts_with($nom, '[') || mpd_norm($nom) === 'total') {
            continue;                                   // sous-totaux et lignes de total
        }
        if ($type === 'ventes') {
            $heure = mpd_date_heure($r[$cDate] ?? null);
            if (!$heure) continue;
            $jour = substr($heure, 0, 10);
            $lignes[] = ['heure' => $heure, 'machine' => $nom, 'montant' => mpd_montant($r[$col('prix')] ?? 0),
                         'type' => trim((string) ($r[$col('type de vente')] ?? '')),
                         'etat' => trim((string) ($r[$col('etat')] ?? ''))];
        } else {
            $jour = xlsxDate($r[$cDate] ?? null);
            if (!$jour) continue;
            if ($type === 'ca') {
                $ht = 0.0;
                $connus = [$cDate, $cDist];
                foreach ($cols as $k => $c) {
                    if ($c === 'total ht') { $ht = mpd_montant($r[$k] ?? 0); }
                    if (str_starts_with($c, 'total ht') || str_starts_with($c, 'total tva') || $c === 'total ttc' || $c === 'remises') {
                        $connus[] = $k;
                    }
                }
                $cb = $col('cb') !== null ? mpd_montant($r[$col('cb')] ?? 0) : 0.0;
                $web = $col('cb web') !== null ? mpd_montant($r[$col('cb web')] ?? 0) : 0.0;
                $ttc = mpd_montant($r[$col('total ttc')] ?? 0);
                $lignes[] = ['jour' => $jour, 'machine' => $nom,
                             'remises' => $col('remises') !== null ? mpd_montant($r[$col('remises')] ?? 0) : 0.0,
                             'cb' => $cb, 'cb_web' => $web, 'autres' => round(max(0, $ttc - $cb - $web), 2),
                             'ca_ht' => $ht, 'ca_ttc' => $ttc];
            } else {
                $cTotal = $col('total');
                $fin = $cTotal ?? count($cols);
                $produits = [];
                foreach ($rows[$entete] as $k => $libelle) {
                    if ($k <= $cDist || $k >= $fin || trim((string) $libelle) === '') continue;
                    $produits[trim((string) $libelle)] = (int) mpd_montant($r[$k] ?? 0);
                }
                $lignes[] = ['jour' => $jour, 'machine' => $nom, 'produits' => $produits,
                             'total' => $cTotal !== null ? (int) mpd_montant($r[$cTotal] ?? 0) : array_sum($produits),
                             'froids' => $col('froids') !== null ? (int) mpd_montant($r[$col('froids')] ?? 0) : 0,
                             'perimes' => $col('perimes') !== null ? (int) mpd_montant($r[$col('perimes')] ?? 0) : 0];
            }
        }
        $machines[$nom] = true;
        $dates[] = $jour;
    }
    if (!$lignes) {
        return ['type' => $type, 'erreurs' => ["Aucune ligne de vente lue dans ce fichier."]] + $vide;
    }
    sort($dates);
    return ['type' => $type, 'lignes' => $lignes, 'machines' => array_keys($machines),
            'du' => $dates[0], 'au' => end($dates), 'erreurs' => []];
}

/** Identifiant de la machine pour une société, retrouvée par son nom (créée au besoin) */
function mpd_machine_par_nom(int $projectId, string $nom): string
{
    $st = get_db()->prepare("SELECT id_apd FROM distributeur_machines WHERE project_id = :p AND LOWER(nom) = LOWER(:n) LIMIT 1");
    $st->execute(['p' => $projectId, 'n' => $nom]);
    if ($id = $st->fetchColumn()) {
        return $id;
    }
    $id = 'xlsx-' . $projectId . '-' . substr(sha1(mb_strtolower($nom)), 0, 16);
    distributeur_enregistrer_machine($id, 'Import Excel', null, $nom, $projectId, false);
    return $id;
}

/**
 * Enregistre un export analysé pour la société, puis met à jour le tableau de bord
 * des journées concernées. Renvoie [lignes, jours, conservees (journées saisies à la main)].
 */
function mpd_importer_export(int $projectId, array $export, bool $force = false): array
{
    $pdo = get_db();
    $ids = [];
    foreach ($export['machines'] as $nom) {
        $ids[$nom] = mpd_machine_par_nom($projectId, $nom);
    }
    $jours = [];

    $pdo->beginTransaction();
    try {
        if ($export['type'] === 'ca') {
            $st = $pdo->prepare(
                "INSERT INTO distributeur_jours (id_apd, jour, ca_ttc, ca_ht, remises, cb, cb_web, autres_paiements)
                 VALUES (:id, :j, :ttc, :ht, :rem, :cb, :web, :aut)
                 ON DUPLICATE KEY UPDATE ca_ttc = VALUES(ca_ttc), ca_ht = VALUES(ca_ht), remises = VALUES(remises),
                    cb = VALUES(cb), cb_web = VALUES(cb_web), autres_paiements = VALUES(autres_paiements)"
            );
            foreach ($export['lignes'] as $l) {
                $st->execute(['id' => $ids[$l['machine']], 'j' => $l['jour'], 'ttc' => $l['ca_ttc'], 'ht' => $l['ca_ht'],
                              'rem' => $l['remises'], 'cb' => $l['cb'], 'web' => $l['cb_web'], 'aut' => $l['autres']]);
                $jours[$l['jour']] = true;
            }
        } elseif ($export['type'] === 'produits') {
            $st = $pdo->prepare(
                "INSERT INTO distributeur_jours (id_apd, jour, produits, froids, perimes)
                 VALUES (:id, :j, :p, :f, :pe)
                 ON DUPLICATE KEY UPDATE produits = VALUES(produits), froids = VALUES(froids), perimes = VALUES(perimes)"
            );
            $del = $pdo->prepare("DELETE FROM distributeur_produits WHERE id_apd = :id AND jour = :j");
            $ins = $pdo->prepare(
                "INSERT INTO distributeur_produits (id_apd, jour, produit, vendus) VALUES (:id, :j, :p, :v)"
            );
            foreach ($export['lignes'] as $l) {
                $id = $ids[$l['machine']];
                $st->execute(['id' => $id, 'j' => $l['jour'], 'p' => $l['total'], 'f' => $l['froids'], 'pe' => $l['perimes']]);
                $del->execute(['id' => $id, 'j' => $l['jour']]);
                foreach ($l['produits'] as $nom => $v) {
                    if ($v > 0) {
                        $ins->execute(['id' => $id, 'j' => $l['jour'], 'p' => mb_substr($nom, 0, 150), 'v' => $v]);
                    }
                }
                $jours[$l['jour']] = true;
            }
        } else {
            // Ventes détaillées : seules les ventes payées comptent (pas les remboursées ou annulées)
            $parJour = [];
            foreach ($export['lignes'] as $i => $l) {
                $etat = mpd_norm($l['etat']);
                if ($etat !== '' && preg_match('/annul|rembours|echec|erreur|refus/', $etat)) continue;
                $jour = substr($l['heure'], 0, 10);
                $parJour[$jour][] = [
                    'id' => 'x' . substr(sha1($ids[$l['machine']] . '|' . $l['heure'] . '|' . $l['montant'] . '|' . $i), 0, 30),
                    'id_apd' => $ids[$l['machine']], 'heure' => $l['heure'],
                    'montant' => round($l['montant'], 2), 'nb_produits' => 0,
                ];
            }
            // Toutes les machines de la société : une machine absente du fichier ce jour-là a 0 vente
            $tous = array_column(distributeurs_machines($projectId), 'id_apd');
            foreach ($parJour as $jour => $ventes) {
                // La journée doit exister avant de recevoir son nombre de ventes
                $pdo->prepare("INSERT IGNORE INTO distributeur_jours (id_apd, jour) VALUES " .
                    implode(',', array_fill(0, count($tous), '(?, ?)')))
                    ->execute(array_merge(...array_map(fn($id) => [$id, $jour], $tous)));
                distributeur_enregistrer_ventes($jour, $tous, $ventes);
                $jours[$jour] = true;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    $conservees = [];
    foreach (array_keys($jours) as $j) {
        if (str_starts_with(distributeur_maj_saisie($projectId, $j, $force), 'déjà saisi')) {
            $conservees[] = $j;
        }
    }
    return ['lignes' => count($export['lignes']), 'jours' => count($jours), 'conservees' => $conservees];
}
