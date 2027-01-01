<?php
/**
 * Patrimoine personnel d'Arnaud : la vue « façon Finary » de la page Patrimoine.
 *
 * Deux morceaux s'additionnent :
 *   - ses actifs en propre (table patrimoine_actifs, migration 033), saisis dans
 *     Patrimoine → Gérer ses actifs : comptes-titres, assurance-vie, crypto, métaux, montres…
 *     Les dettes personnelles (catégorie « dette ») se retranchent ;
 *   - sa part des sociétés du groupe, déjà calculée par patrimoine_lignes() :
 *     part de la trésorerie + part de l'immobilier net (biens moins prêts).
 *
 * Une photo par jour (patrimoine_photos) trace la courbe d'évolution. Elle est prise chaque
 * nuit par cron/patrimoine/patrimoine_photo.php, et remise à jour à chaque visite de la page.
 * Les crypto marquées « cours auto » sont revalorisées avec le cours public CoinGecko.
 */
require_once __DIR__ . '/patrimoine.php';
require_once __DIR__ . '/../config/db.php';

/** Catégories proposées : code => [libellé, est une dette ?] */
const PATRIMOINE_CATEGORIES = [
    'compte_titres'  => ['Bourse (compte-titres, PEA)', false],
    'assurance_vie'  => ['Assurance-vie, PER', false],
    'crypto'         => ['Crypto', false],
    'compte_bancaire'=> ['Comptes et livrets', false],
    'immobilier'     => ['Immobilier personnel', false],
    'metaux'         => ['Métaux précieux', false],
    'objets'         => ['Montres et objets de valeur', false],
    'autre'          => ['Autres actifs', false],
    'dette'          => ['Dettes personnelles', true],
];

function patrimoine_perso_pret(): bool
{
    static $ok = null;
    if ($ok === null) {
        try {
            get_db()->query('SELECT 1 FROM patrimoine_actifs LIMIT 1');
            get_db()->query('SELECT 1 FROM patrimoine_photos LIMIT 1');
            $ok = true;
        } catch (Throwable $e) {
            $ok = false;
        }
    }
    return $ok;
}

function patrimoine_categorie_libelle(string $code): string
{
    return PATRIMOINE_CATEGORIES[$code][0] ?? $code;
}

function patrimoine_est_dette(string $code): bool
{
    return PATRIMOINE_CATEGORIES[$code][1] ?? false;
}

/** Actifs saisis ; $tous = true pour inclure les lignes vendues ou closes. */
function patrimoine_actifs(bool $tous = false): array
{
    if (!patrimoine_perso_pret()) {
        return [];
    }
    $sql = 'SELECT * FROM patrimoine_actifs' . ($tous ? '' : ' WHERE actif = 1') . ' ORDER BY categorie, nom';
    return get_db()->query($sql)->fetchAll();
}

function patrimoine_actif(int $id): ?array
{
    $st = get_db()->prepare('SELECT * FROM patrimoine_actifs WHERE id = :id');
    $st->execute(['id' => $id]);
    return $st->fetch() ?: null;
}

/** Nombre saisi à la française (« 1 234,56 », « 1234.5 ») -> float, ou null si vide. */
function patrimoine_nombre(?string $s): ?float
{
    $s = str_replace(["\u{202F}", "\u{00A0}", ' ', '€'], '', trim((string) $s));
    if ($s === '') {
        return null;
    }
    $s = str_replace(',', '.', $s);
    return is_numeric($s) ? (float) $s : null;
}

/**
 * Crée ou met à jour un actif depuis le formulaire. Retourne l'id, ou lève une exception
 * avec un message lisible si la saisie est incomplète.
 */
function patrimoine_enregistrer_actif(array $d, ?int $id = null): int
{
    $categorie = (string) ($d['categorie'] ?? '');
    if (!isset(PATRIMOINE_CATEGORIES[$categorie])) {
        throw new InvalidArgumentException('Choisissez une catégorie.');
    }
    $nom = trim((string) ($d['nom'] ?? ''));
    if ($nom === '') {
        throw new InvalidArgumentException('Donnez un nom à la ligne.');
    }
    $coursAuto = $categorie === 'crypto' && !empty($d['cours_auto']) ? 1 : 0;
    $code      = trim((string) ($d['code'] ?? '')) ?: null;
    $quantite  = patrimoine_nombre($d['quantite'] ?? null);
    if ($coursAuto && ($code === null || $quantite === null)) {
        throw new InvalidArgumentException("Pour le cours automatique, indiquez l'identifiant CoinGecko et la quantité.");
    }
    $valeur = patrimoine_nombre($d['valeur'] ?? null);
    if ($valeur === null && !$coursAuto) {
        throw new InvalidArgumentException('Indiquez la valeur actuelle.');
    }
    $champs = [
        'categorie'     => $categorie,
        'nom'           => mb_substr($nom, 0, 150),
        'etablissement' => mb_substr(trim((string) ($d['etablissement'] ?? '')), 0, 100) ?: null,
        'code'          => $code !== null ? mb_substr($code, 0, 60) : null,
        'quantite'      => $quantite,
        'prix_revient'  => patrimoine_nombre($d['prix_revient'] ?? null),
        'valeur'        => $valeur,
        'cours_auto'    => $coursAuto,
        'notes'         => mb_substr(trim((string) ($d['notes'] ?? '')), 0, 255) ?: null,
        'actif'         => isset($d['actif']) ? (int) (bool) $d['actif'] : 1,
    ];
    $db = get_db();
    if ($id === null) {
        $cols = implode(', ', array_keys($champs));
        $vals = ':' . implode(', :', array_keys($champs));
        $db->prepare("INSERT INTO patrimoine_actifs ($cols, valeur_maj_le) VALUES ($vals, CURDATE())")->execute($champs);
        return (int) $db->lastInsertId();
    }
    $avant = patrimoine_actif($id);
    if (!$avant) {
        throw new InvalidArgumentException('Ligne introuvable.');
    }
    $set = implode(', ', array_map(fn($c) => "$c = :$c", array_keys($champs)));
    // La date de mise à jour ne bouge que si la valeur change
    $maj = ($avant['valeur'] === null ? null : (float) $avant['valeur']) !== $valeur ? ', valeur_maj_le = CURDATE()' : '';
    $db->prepare("UPDATE patrimoine_actifs SET $set$maj WHERE id = :id")->execute($champs + ['id' => $id]);
    return $id;
}

function patrimoine_supprimer_actif(int $id): void
{
    get_db()->prepare('DELETE FROM patrimoine_actifs WHERE id = :id')->execute(['id' => $id]);
}

/**
 * Sa part des sociétés du groupe, en une somme : trésorerie + immobilier net.
 * Retour : ['tresorerie' => float, 'immo_net' => float, 'total' => float, 'nb' => int]
 */
function patrimoine_parts_societes(): array
{
    $res = ['tresorerie' => 0.0, 'immo_net' => 0.0, 'total' => 0.0, 'nb' => 0];
    $racine = patrimoine_personne_id();
    if (!$racine) {
        return $res;
    }
    foreach (patrimoine_lignes($racine, (int) date('Y')) as $l) {
        $res['nb']++;
        if ($l['qp_tresorerie'] !== null) {
            $res['tresorerie'] += $l['qp_tresorerie'];
        }
        // Comme sur la page : l'immobilier net ne compte que les sociétés qui possèdent des biens
        if ($l['qp_valeur'] !== null) {
            $res['immo_net'] += $l['qp_valeur'] - (float) ($l['qp_emprunt'] ?? 0);
        }
    }
    $res['total'] = $res['tresorerie'] + $res['immo_net'];
    return $res;
}

/**
 * Synthèse complète : totaux, répartition par catégorie, performance ligne par ligne.
 */
function patrimoine_synthese(): array
{
    $actifs   = patrimoine_actifs();
    $parCat   = [];
    $brut     = 0.0;
    $dettes   = 0.0;
    $perf     = [];
    foreach ($actifs as $a) {
        $v = $a['valeur'] !== null ? (float) $a['valeur'] : 0.0;
        if (patrimoine_est_dette($a['categorie'])) {
            $dettes += $v;
            continue;
        }
        $brut += $v;
        $parCat[$a['categorie']] = ($parCat[$a['categorie']] ?? 0.0) + $v;
        if ($a['prix_revient'] !== null && (float) $a['prix_revient'] > 0 && $a['valeur'] !== null) {
            $pv = $v - (float) $a['prix_revient'];
            $perf[] = $a + ['plus_value' => $pv, 'plus_value_pct' => $pv / (float) $a['prix_revient'] * 100];
        }
    }
    $societes = patrimoine_parts_societes();
    if ($societes['nb'] > 0) {
        $parCat['societes'] = $societes['total'];
    }
    arsort($parCat);
    usort($perf, fn($x, $y) => $y['plus_value'] <=> $x['plus_value']);
    return [
        'actifs_perso'   => $brut,
        'dettes_perso'   => $dettes,
        'parts_societes' => $societes['total'],
        'societes'       => $societes,
        'net'            => $brut - $dettes + $societes['total'],
        'par_categorie'  => $parCat,
        'performance'    => $perf,
        'nb_actifs'      => count($actifs),
    ];
}

/** Enregistre (ou remplace) la photo du jour. */
function patrimoine_prendre_photo(?array $synthese = null, ?string $jour = null): void
{
    if (!patrimoine_perso_pret()) {
        return;
    }
    $s = $synthese ?? patrimoine_synthese();
    get_db()->prepare(
        'REPLACE INTO patrimoine_photos (jour, actifs_perso, dettes_perso, parts_societes, net, detail)
         VALUES (:jour, :a, :d, :s, :n, :detail)'
    )->execute([
        'jour'   => $jour ?? date('Y-m-d'),
        'a'      => round($s['actifs_perso'], 2),
        'd'      => round($s['dettes_perso'], 2),
        's'      => round($s['parts_societes'], 2),
        'n'      => round($s['net'], 2),
        'detail' => json_encode(array_map(fn($v) => round($v, 2), $s['par_categorie'])),
    ]);
}

/** Met à jour la photo du jour à chaque visite : le dernier point de la courbe suit les saisies. */
function patrimoine_photo_du_jour(array $synthese): void
{
    patrimoine_prendre_photo($synthese);
}

/** Photos depuis $depuis (AAAA-MM-JJ), de la plus ancienne à la plus récente. */
function patrimoine_photos(?string $depuis = null): array
{
    if (!patrimoine_perso_pret()) {
        return [];
    }
    $st = get_db()->prepare('SELECT * FROM patrimoine_photos WHERE jour >= :d ORDER BY jour');
    $st->execute(['d' => $depuis ?? '1970-01-01']);
    return $st->fetchAll();
}

/**
 * Revalorise les crypto « cours auto » avec le cours public CoinGecko (sans clé).
 * Retour : [id actif => nouvelle valeur] ; les identifiants inconnus sont laissés tels quels.
 */
function patrimoine_maj_cours_crypto(?callable $lireUrl = null): array
{
    $lignes = array_filter(patrimoine_actifs(), fn($a) => (int) $a['cours_auto'] === 1 && $a['code'] && $a['quantite'] !== null);
    if (!$lignes) {
        return [];
    }
    $ids = array_values(array_unique(array_map(fn($a) => strtolower(trim($a['code'])), $lignes)));
    $url = 'https://api.coingecko.com/api/v3/simple/price?vs_currencies=eur&ids=' . rawurlencode(implode(',', $ids));
    $lireUrl ??= function (string $url): ?string {
        $ctx = stream_context_create(['http' => ['timeout' => 20, 'header' => "Accept: application/json\r\nUser-Agent: ADHUB\r\n"]]);
        $r = @file_get_contents($url, false, $ctx);
        return $r === false ? null : $r;
    };
    $json  = $lireUrl($url);
    $cours = $json ? json_decode($json, true) : null;
    if (!is_array($cours)) {
        throw new RuntimeException('Cours crypto indisponibles (CoinGecko ne répond pas).');
    }
    $maj = [];
    $st  = get_db()->prepare('UPDATE patrimoine_actifs SET valeur = :v, valeur_maj_le = CURDATE() WHERE id = :id');
    foreach ($lignes as $a) {
        $prix = $cours[strtolower(trim($a['code']))]['eur'] ?? null;
        if (!is_numeric($prix)) {
            continue;
        }
        $v = round((float) $a['quantite'] * (float) $prix, 2);
        $st->execute(['v' => $v, 'id' => $a['id']]);
        $maj[(int) $a['id']] = $v;
    }
    return $maj;
}
