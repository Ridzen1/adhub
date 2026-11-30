<?php
/**
 * Synchronisation Popina (back-office Jalia) -> MariaDB
 *
 * Récupère, jour par jour, pour chaque établissement du compte :
 *   - l'export « Produits »      : chaque ligne de ticket (articles, paiements, rendu monnaie, total)
 *   - l'export « Comptabilité »  : le Z de caisse (totaux, TVA, modes de paiement, couverts…)
 *
 * Puis reporte le résumé de chaque journée dans daily_entries (dashboard ADHUB),
 * pour les établissements reliés à une société dans config/caisses.local.php.
 *
 * Usage :
 *   php cron/caisses/popina_sync.php                          -> les 3 derniers jours (jusqu'à la veille),
 *                                                                + les jours dont le Z manque en base (contrôle sur 31 jours)
 *   php cron/caisses/popina_sync.php 2026-10-01 2026-10-22    -> une période (traitée jour par jour)
 *   ajouter --force pour écraser aussi les journées saisies à la main
 *
 * Cron (tous les jours à 6h) :
 *   0 6 * * * php ~/adhub/cron/caisses/popina_sync.php >> ~/logs/caisses.log 2>&1
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
date_default_timezone_set('Europe/Paris');

require __DIR__ . '/xlsx_reader.php';
require_once __DIR__ . '/../../inc/caisses.php';
$config = require (getenv('CAISSES_CONFIG') ?: __DIR__ . '/../../config/caisses.local.php');

define('JALIA_URL', rtrim($config['popina_base_url'] ?? 'https://backoffice.jalia.fr', '/'));
/** Sans date, les Z clôturés sur cette période sont comparés à la base (voir popinaJoursManquants). */
const POPINA_JOURS_CONTROLE = 31;
const JALIA_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';

// ------------------------------------------------------------------ utilitaires

function plog(string $msg): void
{
    global $config;
    $line = '[' . date('Y-m-d H:i:s') . "] $msg\n";
    echo $line;
    if (!empty($config['log_file'])) {
        file_put_contents($config['log_file'], $line, FILE_APPEND);
    }
}

/** Requête HTTP avec cookies de session. Renvoie [code, corps, url finale, content-type]. */
function jalia(string $method, string $path, string $jar, ?array $form = null, array $headers = []): array
{
    $ch = curl_init(JALIA_URL . $path);
    $opts = [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => 180,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_HTTPHEADER     => array_merge(['User-Agent: ' . JALIA_UA], $headers),
    ];
    if ($form !== null) {
        $opts[CURLOPT_POSTFIELDS] = formEncode($form);
        $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/x-www-form-urlencoded';
        $opts[CURLOPT_HTTPHEADER][] = 'Origin: ' . JALIA_URL;
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $url  = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    $ct   = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($body === false) throw new RuntimeException("Erreur réseau sur $path : $err");
    return [$code, $body, $url, $ct];
}

/** Encode un formulaire en gardant les champs répétés (champ[] = plusieurs valeurs). */
function formEncode(array $form): string
{
    $parts = [];
    foreach ($form as [$k, $v]) $parts[] = rawurlencode($k) . '=' . rawurlencode((string) $v);
    return implode('&', $parts);
}

function csrfFrom(string $html): string
{
    if (!preg_match('/name="authenticity_token" value="([^"]+)"/', $html, $m)) {
        throw new RuntimeException('Jeton CSRF introuvable (page inattendue)');
    }
    return html_entity_decode($m[1], ENT_QUOTES);
}

function isLoginPage(string $html, string $url): bool
{
    return str_contains($url, '/session/') || str_contains($html, 'action="/fr/session/login"');
}

// --------------------------------------------------------------- authentification

function jaliaLogin(string $email, string $password, string $jar): void
{
    [, $html] = jalia('GET', '/fr/session/login', $jar);
    $csrf = csrfFrom($html);
    [$code, $html, $url] = jalia('POST', '/fr/session/login', $jar, [
        ['utf8', '✓'], ['authenticity_token', $csrf], ['email', $email], ['password', $password], ['commit', 'Connexion'],
    ]);
    if ($code >= 500 || isLoginPage($html, $url)) {
        throw new RuntimeException("Échec de connexion à Popina (HTTP $code) : identifiants refusés ?");
    }
}

function jaliaLogout(string $jar): void
{
    try { jalia('GET', '/fr/session/logout', $jar); } catch (Throwable $e) { /* pas bloquant */ }
}

/** Établissements visibles par le compte : [id => nom]. */
function jaliaEstablishments(string $jar): array
{
    [, $html, $url] = jalia('GET', '/fr/dashboard/account', $jar); // la page compte liste les établissements
    if (isLoginPage($html, $url)) throw new RuntimeException('Session expirée');
    preg_match_all('#/establishment/(\d+)#', $html . ' ' . $url, $m);
    $ids = array_values(array_unique($m[1]));
    $out = [];
    foreach ($ids as $id) $out[(int) $id] = "Établissement $id";
    return $out;
}

// --------------------------------------------------------------------- exports

/** Paramètres communs des filtres (tous jours, toutes heures, tout le monde, toutes salles). */
function filterQuery(string $dFr, ?string $dFrFin = null): string
{
    return http_build_query([
        'date_start' => $dFr, 'date_end' => $dFrFin ?? $dFr, 'days_of_week' => '1,2,3,4,5,6,0',
        'from_hour' => 0, 'to_hour' => 24, 'device_name' => '', 'venue_ids' => '',
        'order_from_hour' => 0, 'order_to_hour' => 24, 'order_by' => 'Tous', 'order_in' => 'Tous',
    ]);
}

/** Catégories (macro) présentes sur la période : obligatoires pour l'export Produits. */
function jaliaCategories(int $etab, string $dFr, string $jar, ?string $dFrFin = null): array
{
    [$code, $html] = jalia('GET', "/fr/dashboard/establishment/$etab/statistics_all_categories_data?" . filterQuery($dFr, $dFrFin), $jar,
        null, ['X-Requested-With: XMLHttpRequest']);
    if ($code !== 200) throw new RuntimeException("Catégories : HTTP $code");
    preg_match_all('/name="macro_names\[\]"[^>]*value="([^"]*)"|value="([^"]*)"[^>]*name="macro_names\[\]"/', $html, $m, PREG_SET_ORDER);
    $cats = [];
    foreach ($m as $x) $cats[] = html_entity_decode($x[1] !== '' ? $x[1] : ($x[2] ?? ''), ENT_QUOTES);
    return array_values(array_unique(array_filter($cats, fn($c) => $c !== '')));
}

/** Télécharge un export Excel ($button = export_items | export_accounting) pour une journée (ou une période). */
function jaliaExport(int $etab, string $dFr, string $button, array $categories, string $jar, ?string $dFrFin = null): array
{
    [, $html, $url] = jalia('GET', "/fr/dashboard/establishment/$etab/statistics", $jar);
    if (isLoginPage($html, $url)) throw new RuntimeException('Session expirée');
    $form = [
        ['utf8', '✓'], ['authenticity_token', csrfFrom($html)], ['establishment_id', $etab],
        ['date_start', $dFr], ['date_end', $dFrFin ?? $dFr],
        ['from_hour', 0], ['to_hour', 24], ['order_from_hour', 0], ['order_to_hour', 24],
        ['order_by', 'Tous'], ['order_in', 'Tous'],
    ];
    foreach ([1, 2, 3, 4, 5, 6, 0] as $d) $form[] = ['day_of_week[]', $d];
    foreach ($categories as $c) $form[] = ['macro_names[]', $c];
    $form[] = [$button, ''];

    [$code, $bin, , $ct] = jalia('POST', '/fr/dashboard/export_tills.xlsx', $jar, $form);
    if ($code !== 200 || substr($bin, 0, 2) !== 'PK') {
        throw new RuntimeException("Export $button : réponse inattendue (HTTP $code, $ct)");
    }
    return xlsxRows($bin);
}

// ------------------------------------------------------------------ conversions

function frDate(?string $v): ?string
{
    if ($v === null || $v === '') return null;
    $d = DateTime::createFromFormat('d/m/Y H:i', trim($v)) ?: DateTime::createFromFormat('d/m/Y H:i:s', trim($v));
    return $d ? $d->format('Y-m-d H:i:s') : null;
}

function f($v): ?float
{
    if ($v === null || $v === '' || is_bool($v)) return null;
    return (float) str_replace([',', ' '], ['.', ''], (string) $v);
}

/** Colonnes de l'export Produits (l'en-tête n'a que 19 noms, les 4 dernières colonnes sont sans titre). */
const ITEM_COLS = [
    'jour' => 0, 'caisse' => 1, 'ticket_id' => 2, 'ticket_date' => 3, 'fiscal' => 4, 'salle' => 5, 'table' => 6,
    'serveur' => 7, 'date' => 8, 'parent' => 9, 'cat' => 10, 'name' => 11, 'unit' => 12, 'tier' => 13, 'tax' => 14,
    'quantity' => 15, 'cancelled' => 16, 'transferred' => 17, 'brut' => 18, 'offert' => 19, 'net' => 20,
    'taxe' => 21, 'ht' => 22,
];

function itemType(string $cat): string
{
    return match ($cat) { 'Paiement' => 'paiement', 'Rendu' => 'rendu', 'Total' => 'total', default => 'article' };
}

// ----------------------------------------------------------------- enregistrement

function saveItems(PDO $pdo, int $etab, string $day, array $rows, array $jours = []): array
{
    $c = ITEM_COLS;
    [$where, $params] = popinaZonePurge('ouverture_caisse', $etab, $day, array_keys($jours));
    $pdo->prepare("DELETE FROM popina_lignes WHERE $where")->execute($params);
    $ins = $pdo->prepare(
        'INSERT INTO popina_lignes
          (id_etablissement, jour_caisse, ouverture_caisse, num_ligne, ticket_id, ticket_date, num_fiscal, salle, table_nom,
           serveur, date_ligne, type_ligne, categorie_parent, categorie, nom, prix_unitaire, tarif, taux_tva, quantite,
           annule, transfere, brut_ttc, offert_ttc, net_ttc, tva, ht)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    );
    $stats = ['articles' => 0, 'brut' => 0.0, 'offert' => 0.0, 'net' => 0.0, 'paiements' => 0.0];
    $n = 0;
    foreach (array_slice($rows, 1) as $r) {
        if (($r[0] ?? '') === 'Total' || ($r[2] ?? null) === null || $r[2] === '') continue; // ligne de total général / vide
        $type = itemType((string) ($r[$c['cat']] ?? ''));
        $n++;
        $ouvLigne = frDate($r[$c['caisse']] ?? null);
        $ins->execute([
            $etab, $jours[$ouvLigne ?? ''] ?? $day, $ouvLigne, $n,
            (int) $r[$c['ticket_id']], frDate($r[$c['ticket_date']] ?? null),
            ($r[$c['fiscal']] ?? '') === '' ? null : (string) $r[$c['fiscal']],
            $r[$c['salle']] ?? null, ($r[$c['table']] ?? '') === '' ? null : (string) $r[$c['table']],
            $r[$c['serveur']] ?? null, frDate($r[$c['date']] ?? null), $type,
            ($r[$c['parent']] ?? '') ?: null, ($r[$c['cat']] ?? '') ?: null, ($r[$c['name']] ?? '') ?: null,
            f($r[$c['unit']] ?? null), ($r[$c['tier']] ?? '') ?: null, f($r[$c['tax']] ?? null), f($r[$c['quantity']] ?? null),
            ($r[$c['cancelled']] ?? false) === true ? 1 : 0, ($r[$c['transferred']] ?? false) === true ? 1 : 0,
            f($r[$c['brut']] ?? null), f($r[$c['offert']] ?? null), f($r[$c['net']] ?? null),
            f($r[$c['taxe']] ?? null), f($r[$c['ht']] ?? null),
        ]);
        if ($type === 'article') {
            $stats['articles']++;
            $stats['brut']   += f($r[$c['brut']] ?? null) ?? 0;
            $stats['offert'] += f($r[$c['offert']] ?? null) ?? 0;
            $stats['net']    += f($r[$c['net']] ?? null) ?? 0;
        } elseif ($type === 'paiement' || $type === 'rendu') {
            $stats['paiements'] += f($r[$c['brut']] ?? null) ?? 0;
        }
    }
    return $stats;
}

/**
 * Export Comptabilité : 2 lignes d'en-tête (groupe / sous-colonne), puis 1 ligne par caisse (Z).
 * Les colonnes varient selon le restaurant (taux de TVA, modes de paiement, salles, catégories),
 * d'où une lecture par nom de groupe plutôt que par position.
 */
function saveAccounting(PDO $pdo, int $etab, string $day, array $rows, array $jours = []): array
{
    if (count($rows) < 3) return ['caisses' => 0, 'net' => 0.0];
    $groups = [];
    $current = '';
    foreach ($rows[0] as $i => $g) {
        if ($g !== null && $g !== '') $current = trim((string) $g);
        $groups[$i] = $current;
    }
    $subs = array_map(fn($s) => trim((string) $s), $rows[1]);

    [$where, $params] = popinaZonePurge('ouverture', $etab, $day, array_keys($jours));
    foreach (['popina_caisses', 'popina_caisses_paiements', 'popina_caisses_tva'] as $table) {
        $pdo->prepare("DELETE FROM $table WHERE $where")->execute($params);
    }

    $insC = $pdo->prepare('INSERT INTO popina_caisses (id_etablissement, jour_caisse, ouverture, fermeture, appareil,
        brut_ttc, brut_ht, brut_tva, reductions_ttc, net_ttc, net_ht, net_tva, pourboires, couverts, commandes,
        mouvements, ecart, detail_json) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $insP = $pdo->prepare('INSERT INTO popina_caisses_paiements (id_etablissement, jour_caisse, ouverture, mode, montant) VALUES (?,?,?,?,?)');
    $insT = $pdo->prepare('INSERT INTO popina_caisses_tva (id_etablissement, jour_caisse, ouverture, type, libelle, ttc, ht, tva) VALUES (?,?,?,?,?,?,?,?)');

    $nb = 0;
    $net = 0.0;
    foreach (array_slice($rows, 2) as $r) {
        if (($r[0] ?? null) === null || $r[0] === '' || $r[0] === 'Total') continue;
        $get = function (string $group, string $sub) use ($r, $groups, $subs) {
            foreach ($groups as $i => $g) if ($g === $group && $subs[$i] === $sub) return $r[$i] ?? null;
            return null;
        };
        $detail = [];
        $pay = [];
        $vat = [];
        foreach ($groups as $i => $g) {
            $key = $g . ($subs[$i] !== '' ? " | {$subs[$i]}" : '');
            $detail[$key] = $r[$i] ?? null;
            if ($g === 'Modes de paiement' && $subs[$i] !== '') $pay[$subs[$i]] = f($r[$i] ?? null) ?? 0.0;
            if (preg_match('/^(Remise )?TVA (.+?) \(€\)$/u', $g, $m) && in_array($subs[$i], ['TTC', 'HT', 'Taxe'], true)) {
                $vat[($m[1] ? 'remise' : 'vente') . '|' . $m[2]][$subs[$i]] = f($r[$i] ?? null);
            }
        }
        $ouv = frDate((string) $r[0]);
        $jourZ = $jours[$ouv ?? ''] ?? $day;
        $insC->execute([
            $etab, $jourZ, $ouv, frDate((string) ($r[2] ?? '')), $r[4] ?? null,
            f($get('Total Brut', 'TTC')), f($get('Total Brut', 'HT')), f($get('Total Brut', 'Taxe')),
            f($get('Total réductions', 'TTC')),
            f($get('Total Net', 'TTC')), f($get('Total Net', 'HT')), f($get('Total Net', 'Taxe')),
            f($get('Pourboires', 'Total pourboires')),
            ($v = $get('Couverts', 'Nombre')) === null ? null : (int) $v,
            ($v = $get('Commandes', 'Nombre')) === null ? null : (int) $v,
            f($get('Mouvements', 'Montant')), f($get('Ecart', 'Montant')),
            json_encode($detail, JSON_UNESCAPED_UNICODE),
        ]);
        foreach ($pay as $mode => $montant) $insP->execute([$etab, $jourZ, $ouv, $mode, $montant]);
        foreach ($vat as $k => $v) {
            [$type, $lib] = explode('|', $k, 2);
            $insT->execute([$etab, $jourZ, $ouv, $type, $lib, $v['TTC'] ?? null, $v['HT'] ?? null, $v['Taxe'] ?? null]);
        }
        $nb++;
        $net += f($get('Total Net', 'TTC')) ?? 0;
    }
    return ['caisses' => $nb, 'net' => $net];
}

/**
 * Journée de service de chaque caisse (Z) d'un export.
 *
 * Popina range un Z au jour de son OUVERTURE : une caisse ouverte le 14 à 23 h 40
 * (Z du 14 fermé puis caisse rouverte dans la foulée) porte tout le service du 15,
 * mais l'export du 14 la renvoie et celui du 15 est vide. On prend donc le jour où
 * la caisse a réellement vendu : le jour (décalé de CAISSE_HEURE_BASCULE, comme
 * L'Addition) qui porte le plus de chiffre d'affaires dans ses lignes de ticket.
 * Une caisse sans ligne garde la journée demandée.
 *
 * Renvoie [ouverture 'Y-m-d H:i:s' => 'Y-m-d'] pour toutes les caisses de l'export.
 */
function popinaJoursService(array $acc, array $items, string $day): array
{
    $c = ITEM_COLS;
    $poids = [];
    foreach (array_slice($items, 1) as $r) {
        if (($r[0] ?? '') === 'Total' || ($r[2] ?? null) === null || $r[2] === '') continue;
        $ouv = frDate($r[$c['caisse']] ?? null);
        $ts  = frDate($r[$c['date']] ?? null) ?? frDate($r[$c['ticket_date']] ?? null);
        if ($ouv === null || $ts === null) continue;
        $jour = date('Y-m-d', strtotime($ts) - CAISSE_HEURE_BASCULE * 3600);
        $type = itemType((string) ($r[$c['cat']] ?? ''));
        // les articles comptent selon leur montant, les autres lignes juste pour départager
        $w = $type === 'article' ? abs(f($r[$c['net']] ?? null) ?? 0.0) + 0.01 : 0.001;
        $poids[$ouv][$jour] = ($poids[$ouv][$jour] ?? 0.0) + $w;
    }
    $jours = [];
    foreach (array_slice($acc, 2) as $r) {
        if (($r[0] ?? null) === null || $r[0] === '' || $r[0] === 'Total') continue;
        if ($ouv = frDate((string) $r[0])) $jours[$ouv] = $day;
    }
    foreach ($poids as $ouv => $parJour) {
        arsort($parJour);
        $jours[$ouv] = (string) array_key_first($parJour);
    }
    return $jours;
}

/**
 * Lignes à remplacer avant d'enregistrer un export : les caisses de l'export (où
 * qu'elles soient rangées) et celles ouvertes ce jour-là qui n'y figurent plus.
 * Une caisse ouverte la veille mais rangée à ce jour (cas ci-dessus) est gardée :
 * l'export de ce jour ne la renvoie pas.
 */
function popinaZonePurge(string $col, int $etab, string $day, array $ouvertures): array
{
    $where = "id_etablissement = ? AND ((jour_caisse = ? AND ($col IS NULL OR DATE($col) = ?))";
    $params = [$etab, $day, $day];
    if ($ouvertures) {
        $where .= " OR $col IN (" . implode(',', array_fill(0, count($ouvertures), '?')) . ')';
        array_push($params, ...$ouvertures);
    }
    return [$where . ')', $params];
}

/** Z d'un export Comptabilité : [ouverture 'Y-m-d H:i:s' => total net TTC]. */
function popinaZExport(array $rows): array
{
    if (count($rows) < 3) return [];
    $groups = [];
    $current = '';
    foreach ($rows[0] as $i => $g) {
        if ($g !== null && $g !== '') $current = trim((string) $g);
        $groups[$i] = $current;
    }
    $col = null;
    foreach ($rows[1] as $i => $sub) {
        if (($groups[$i] ?? '') === 'Total Net' && trim((string) $sub) === 'TTC') { $col = $i; break; }
    }
    $out = [];
    foreach (array_slice($rows, 2) as $r) {
        if (($r[0] ?? null) === null || $r[0] === '' || $r[0] === 'Total') continue;
        if ($ouv = frDate((string) $r[0])) $out[$ouv] = $col === null ? 0.0 : (f($r[$col] ?? null) ?? 0.0);
    }
    return $out;
}

/**
 * Journées à reprendre parce qu'un Z de Popina manque en base ou n'a plus le même montant.
 *
 * Popina range un Z au jour de son OUVERTURE et ne le donne qu'une fois la caisse fermée.
 * Une caisse rouverte le vendredi soir et fermée le lundi soir (fermé le week-end) n'est
 * donc exportable qu'après la fenêtre de rattrapage de 3 jours : le service du lundi
 * n'était jamais importé. On demande un seul export Comptabilité sur la période et on
 * compare chaque Z avec la base : les journées d'ouverture en écart sont resynchronisées.
 */
function popinaJoursManquants(PDO $pdo, int $etab, array $exportZ): array
{
    if (!$exportZ) return [];
    $st = $pdo->prepare('SELECT ouverture, net_ttc FROM popina_caisses WHERE id_etablissement = ? AND ouverture IN ('
        . implode(',', array_fill(0, count($exportZ), '?')) . ')');
    $st->execute([$etab, ...array_keys($exportZ)]);
    $enBase = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $enBase[date('Y-m-d H:i:s', strtotime($r['ouverture']))] = (float) $r['net_ttc'];
    $jours = [];
    foreach ($exportZ as $ouv => $net) {
        if (!array_key_exists($ouv, $enBase) || abs($enBase[$ouv] - $net) > 0.005) {
            $jours[substr($ouv, 0, 10)] = true;
        }
    }
    ksort($jours);
    return array_keys($jours);
}

function logRunPopina(PDO $pdo, string $account, string $day, int $n, string $status, ?string $msg): void
{
    $pdo->prepare('INSERT INTO sync_runs (source, account, date_from, date_to, nb_lines, status, message) VALUES (?,?,?,?,?,?,?)')
        ->execute(['popina', $account, $day, $day, $n, $status, $msg]);
}

/** Synchronise une journée pour un établissement. Renvoie le résumé. */
function syncDay(PDO $pdo, int $etab, string $day, string $jar): array
{
    $dFr  = DateTime::createFromFormat('Y-m-d', $day)->format('d.m.Y');
    $cats = jaliaCategories($etab, $dFr, $jar);
    $acc  = jaliaExport($etab, $dFr, 'export_accounting', $cats, $jar);
    $items = $cats ? jaliaExport($etab, $dFr, 'export_items', $cats, $jar) : [];
    return enregistrerJour($pdo, $etab, $day, $acc, $items);
}

/**
 * Enregistre les exports d'une journée. Renvoie le résumé, avec 'jours' : toutes les
 * journées touchées (à reporter au tableau de bord) et 'deplacees' : les caisses
 * rangées à un autre jour que celui demandé.
 */
function enregistrerJour(PDO $pdo, int $etab, string $day, array $acc, array $items): array
{
    $jours = popinaJoursService($acc, $items, $day);

    // Journées où ces caisses étaient rangées jusqu'ici (à recalculer aussi)
    $touches = [$day => true];
    if ($jours) {
        $st = $pdo->prepare('SELECT DISTINCT jour_caisse FROM popina_caisses WHERE id_etablissement = ? AND ouverture IN ('
            . implode(',', array_fill(0, count($jours), '?')) . ')');
        $st->execute([$etab, ...array_keys($jours)]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $j) $touches[(string) $j] = true;
    }
    foreach ($jours as $j) $touches[$j] = true;
    ksort($touches);
    $deplacees = array_filter($jours, fn($j) => $j !== $day);

    $pdo->beginTransaction();
    try {
        $z = saveAccounting($pdo, $etab, $day, $acc, $jours);
        $s = $items ? saveItems($pdo, $etab, $day, $items, $jours)
                    : ['articles' => 0, 'brut' => 0.0, 'offert' => 0.0, 'net' => 0.0, 'paiements' => 0.0];
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    // Contrôle : la somme des articles doit égaler le Z de caisse
    $ecart = round($s['net'] - $z['net'], 2);
    return $s + ['caisses' => $z['caisses'], 'z_net' => $z['net'], 'ecart' => $ecart,
                 'jours' => array_keys($touches), 'deplacees' => $deplacees];
}

/** Journal des caisses déplacées, puis report des journées touchées au tableau de bord. */
function reporterTableauDeBord(array $r, int $etab, string $day, bool $force): void
{
    foreach ($r['deplacees'] as $ouv => $j) {
        plog("   ↪ caisse ouverte le " . date('d/m/Y H:i', strtotime($ouv))
            . " : ventes du " . date('d/m/Y', strtotime($j)) . ", rangée à ce jour-là");
    }
    $pid = caisse_projet('popina', $etab);
    if (!$pid) {
        plog("   → dashboard : établissement $etab non relié à une société (config)");
        return;
    }
    foreach ($r['jours'] as $j) {
        // Journée vidée (sa seule caisse appartenait à un autre jour) : retirer l'ancien import
        $avant = $j !== $day ? get_daily_entry($pid, $j) : null;
        if ($avant && $avant['source'] === 'api' && caisse_resume_jour($pid, $j) === null) {
            delete_daily_entry($pid, $j);
            plog("   → dashboard $j : société $pid, plus aucune caisse ce jour-là, ancien import retiré");
            continue;
        }
        plog("   → dashboard $j : société $pid, " . caisse_maj_saisie($pid, $j, $force));
    }
}

// ------------------------------------------------------------------------ main

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $args  = array_values(array_filter(array_slice($argv, 1), fn($a) => $a !== '--force'));
    $force = in_array('--force', $argv, true);
    if ($args) {
        $from = $args[0];
        $to   = $args[1] ?? $from;
    } else {
        // Sans date : les 3 derniers jours, pour rattraper une nuit manquée
        $from = date('Y-m-d', strtotime('-' . CAISSE_JOURS_RATTRAPAGE . ' days'));
        $to   = date('Y-m-d', strtotime('-1 day'));
    }
    foreach ([$from, $to] as $d) {
        $dt = DateTime::createFromFormat('!Y-m-d', $d);
        if (!$dt || $dt->format('Y-m-d') !== $d) { // refuse aussi les dates impossibles (32/10…)
            fwrite(STDERR, "Date invalide : $d (format AAAA-MM-JJ)\n");
            exit(1);
        }
    }
    if ($from > $to) { fwrite(STDERR, "La date de début est après la date de fin\n"); exit(1); }

    try {
        $pdo = get_db();
    } catch (PDOException $e) {
        plog('ERREUR base de données : ' . $e->getMessage());
        exit(1);
    }

    $exit = 0;
    foreach ($config['popina_accounts'] ?? [] as $acc) {
        $label = $acc['label'];
        $jar = tempnam(sys_get_temp_dir(), 'jal');
        $logged = false;
        try {
            jaliaLogin($acc['email'], $acc['password'], $jar);
            $logged = true;
            // 'etablissements' => [id Popina => id société ADHUB] ; sinon tous ceux du compte
            $liens = $acc['etablissements'] ?? [];
            $etabs = $liens ?: jaliaEstablishments($jar);
            if (!$etabs) throw new RuntimeException('Aucun établissement trouvé sur ce compte');
            foreach ($liens as $idPopina => $projectId) {
                caisse_relier('popina', (int) $idPopina, (int) $projectId, $label);
            }

            foreach (array_keys($etabs) as $etab) {
                $jours = [];
                for ($day = $from; $day <= $to; $day = date('Y-m-d', strtotime("$day +1 day"))) $jours[$day] = true;
                if (!$args) {
                    // Sans date : reprendre aussi les Z clôturés trop tard pour la fenêtre de 3 jours
                    try {
                        $debut = date('Y-m-d', strtotime('-' . POPINA_JOURS_CONTROLE . ' days'));
                        $dFr = fn(string $d) => DateTime::createFromFormat('Y-m-d', $d)->format('d.m.Y');
                        $cats = jaliaCategories((int) $etab, $dFr($debut), $jar, $dFr($to));
                        $exportZ = popinaZExport(jaliaExport((int) $etab, $dFr($debut), 'export_accounting', $cats, $jar, $dFr($to)));
                        foreach (popinaJoursManquants($pdo, (int) $etab, $exportZ) as $j) {
                            if (!isset($jours[$j])) {
                                plog("$label / $etab : Z du $j absent ou modifié depuis l'import, journée reprise");
                                $jours[$j] = true;
                            }
                        }
                        ksort($jours);
                    } catch (Throwable $e) {
                        $exit = 1;
                        plog("ERREUR $label / $etab : contrôle des Z sur " . POPINA_JOURS_CONTROLE . " jours : " . $e->getMessage());
                        if (str_contains($e->getMessage(), 'Session expirée')) throw $e;
                    }
                }
                $derniere = array_key_last($jours);
                foreach (array_keys($jours) as $day) {
                    try {
                        $r = syncDay($pdo, (int) $etab, $day, $jar);
                        $msg = sprintf('%s / %d / %s : %d caisse(s), %d articles, net %.2f € (Z %.2f €)%s',
                            $label, $etab, $day, $r['caisses'], $r['articles'], $r['net'], $r['z_net'],
                            $r['ecart'] != 0.0 ? "  ⚠ ÉCART {$r['ecart']} €" : '');
                        plog($msg);
                        logRunPopina($pdo, "$label/$etab", $day, $r['articles'], $r['ecart'] == 0.0 ? 'ok' : 'error',
                            $r['ecart'] == 0.0 ? null : "Écart articles/Z : {$r['ecart']} €");
                        if ($r['ecart'] != 0.0) $exit = 1;
                        reporterTableauDeBord($r, (int) $etab, $day, $force);
                    } catch (Throwable $e) {
                        $exit = 1;
                        plog("ERREUR $label / $etab / $day : " . $e->getMessage());
                        logRunPopina($pdo, "$label/$etab", $day, 0, 'error', $e->getMessage());
                        if (str_contains($e->getMessage(), 'Session expirée')) throw $e;
                    }
                    if ($day < $derniere) sleep(1); // rester discret
                }
            }
        } catch (Throwable $e) {
            $exit = 1;
            plog("ERREUR $label : " . $e->getMessage());
            logRunPopina($pdo, $label, $from, 0, 'error', $e->getMessage());
        } finally {
            if ($logged) jaliaLogout($jar);
            @unlink($jar);
        }
    }
    // Le suivi mensuel du tableau de bord reprend le CA des caisses
    try {
        require_once __DIR__ . '/../../inc/pennylane.php';
        plog('Suivi mensuel : ' . pennylane_alimenter_suivi_mensuel() . ' mois mis à jour');
    } catch (Throwable $e) {
        plog('Suivi mensuel non mis à jour : ' . $e->getMessage());
    }
    exit($exit);
}
