<?php
/**
 * Synchronisation des distributeurs automatiques MyPizzaDoor (Adial) -> MariaDB
 *
 * Se connecte avec les identifiants du back-office (https://prod.mypizzadoor-pro.com)
 * et lit le même serveur de données que le site :
 *   - la liste des machines du compte ;
 *   - les ventes consolidées du jour (CA, TVA, paiements, remises, produits, froids, pertes) ;
 *   - le détail des ventes (heure, montant, nombre de produits).
 * Puis reporte le total du jour dans daily_entries de la société (config).
 *
 * Usage :
 *   php cron/distributeurs/mypizzadoor_sync.php                        -> les 3 derniers jours (jusqu'à la veille)
 *   php cron/distributeurs/mypizzadoor_sync.php 2026-01-01 2026-11-29  -> une période (historique)
 *   ajouter --force pour écraser aussi les journées saisies à la main
 *
 * Cron (tous les jours à 5h45) :
 *   45 5 * * * /usr/local/bin/php ~/adhub.fr/cron/distributeurs/mypizzadoor_sync.php >/dev/null 2>&1
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
date_default_timezone_set('Europe/Paris');

require_once __DIR__ . '/../../inc/distributeurs.php';
$config = require (getenv('DISTRIBUTEURS_CONFIG') ?: __DIR__ . '/../../config/distributeurs.local.php');

// Surchargeable dans la config (utile pour tester contre le serveur simulé mock/mypizzadoor)
define('MPD_API', rtrim($config['mypizzadoor_api'] ?? 'https://gdp.api.prod.adial-services.com/', '/') . '/');
const MPD_UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';
const MPD_JOURS_RATTRAPAGE = 3;

// ---------------------------------------------------------------- utilitaires

function logMsg(string $msg): void
{
    global $config;
    $line = '[' . date('Y-m-d H:i:s') . "] $msg\n";
    echo $line;
    if (!empty($config['log_file'])) {
        file_put_contents($config['log_file'], $line, FILE_APPEND);
    }
}

/** Requête JSON vers le serveur Adial. Renvoie le corps décodé, exception si code ≠ 2xx. */
function mpd(string $method, string $route, ?string $token = null, $body = null)
{
    $ch = curl_init(MPD_API . $route);
    $h = ['Accept: application/json', 'User-Agent: ' . MPD_UA,
          'Origin: https://prod.mypizzadoor-pro.com', 'Referer: https://prod.mypizzadoor-pro.com/'];
    if ($token !== null) {
        $h[] = 'Authorization: Bearer ' . $token;
    }
    if ($body !== null) {
        $h[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $h,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 120,
    ]);
    $raw  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        throw new RuntimeException("Erreur réseau sur $route : $err");
    }
    if ($code < 200 || $code >= 300) {
        throw new RuntimeException("HTTP $code sur $route : " . mb_substr((string) $raw, 0, 200));
    }
    return json_decode((string) $raw, true);
}

/**
 * Mot de passe envoyé par le site : haché dans le navigateur (reproduit d'après le code du site).
 *   userID   = "ue" + caractères alphanumériques de base64(sha256("Adial-France User Salt" + e-mail))
 *   password = urlencode(base64(sha256("Salt for PWD" + userID + mot de passe)))
 */
function mpdUserId(string $email): string
{
    return 'ue' . preg_replace('/[^0-9a-zA-Z]/', '', base64_encode(hash('sha256', 'Adial-France User Salt' . $email, true)));
}

function mpdPassword(string $email, string $password): string
{
    return rawurlencode(base64_encode(hash('sha256', 'Salt for PWD' . mpdUserId($email) . $password, true)));
}

function mpdLogin(string $email, string $password): string
{
    $r = mpd('POST', 'api/users/login', null, ['email' => $email, 'password' => mpdPassword($email, $password)]);
    if (empty($r['token'])) {
        throw new RuntimeException('Connexion refusée (identifiants ?)');
    }
    return $r['token'];
}

function mpdLogout(string $token): void
{
    try {
        mpd('GET', 'api/users/logout', $token);
    } catch (Throwable $e) {
        // sans importance : le jeton expire de lui-même
    }
}

function num($v): float
{
    return is_numeric($v) ? (float) $v : 0.0;
}

/** Date d'une vente : millisecondes, secondes ou texte ISO -> DateTimeImmutable (heure de Paris) */
function mpdDate($v): ?DateTimeImmutable
{
    if (is_numeric($v)) {
        $s = (float) $v > 1e11 ? (int) floor((float) $v / 1000) : (int) $v;
        return (new DateTimeImmutable('@' . $s))->setTimezone(new DateTimeZone('Europe/Paris'));
    }
    if (is_string($v) && $v !== '') {
        try {
            return (new DateTimeImmutable($v))->setTimezone(new DateTimeZone('Europe/Paris'));
        } catch (Exception $e) {
            return null;
        }
    }
    return null;
}

// --------------------------------------------------------------- lecture

/** Machines du compte : [id_apd => [nom, numero, retire]] */
function mpdMachines(string $token): array
{
    $r = mpd('GET', 'api/apds/', $token);
    $liste = $r['apds'] ?? (array_is_list($r ?? []) ? $r : []);
    $out = [];
    foreach ($liste as $a) {
        if (empty($a['id'])) {
            continue;
        }
        $out[(string) $a['id']] = [
            'nom'    => trim((string) ($a['name'] ?? $a['id'])),
            'numero' => isset($a['serialNumber']) ? (string) $a['serialNumber'] : null,
            'retire' => !empty($a['retired']),
        ];
    }
    return $out;
}

/** Groupes du compte (le détail des ventes se lit par groupe) */
function mpdGroupes(string $token): array
{
    $r = mpd('GET', 'api/groups/mines', $token);
    return array_values(array_filter(array_map(fn($g) => $g['id'] ?? null, $r['groups'] ?? [])));
}

/**
 * Ventes consolidées d'une journée, par machine.
 * Le site interroge la journée en UTC (minuit à minuit) : on fait pareil pour retrouver ses chiffres.
 * Renvoie [id_apd => ['jour' => résumé, 'produits' => [...]]].
 */
function mpdConsolide(string $token, string $jour, array $apds): array
{
    $after  = (int) gmdate('U', strtotime($jour . ' 00:00:00 UTC')) * 1000;
    $before = $after + 86400000;
    $r = mpd('POST', "proxy/sales/consolidated/?after=$after&before=$before", $token, ['apds' => $apds]);

    $out = [];
    foreach ($r['sales'] ?? [] as $s) {
        $apd = (string) ($s['apdId'] ?? '');
        if ($apd === '') {
            continue;
        }
        $j = &$out[$apd]['jour'];
        $p = &$out[$apd]['produits'];
        $j ??= ['ca_ttc' => 0, 'ca_ht' => 0, 'remises' => 0, 'cb' => 0, 'cb_web' => 0, 'autres_paiements' => 0,
                'produits' => 0, 'froids' => 0, 'perimes' => 0, 'perimes_montant' => 0, 'invendus' => 0, 'invendus_montant' => 0];
        $p ??= [];

        foreach ($s['payments'] ?? [] as $pay) {
            $type = (string) ($pay['paymentType'] ?? '');
            $m = num($pay['amountWithTax'] ?? 0);
            if ($type === 'test') {
                continue;                       // ventes de test de la machine
            }
            $j['ca_ttc'] += $m;
            if ($type === 'bankcard') {
                $j['cb'] += $m;
            } elseif (in_array($type, ['onlineBankcard', 'online_bankcard'], true)) {
                $j['cb_web'] += $m;
            } else {
                $j['autres_paiements'] += $m;
            }
        }
        foreach ($s['taxes'] ?? [] as $t) {
            $j['ca_ht'] += num($t['totalWithTax'] ?? 0) - num($t['taxAmount'] ?? 0);
        }
        foreach ($s['reductions'] ?? [] as $red) {
            $j['remises'] += num($red['amount'] ?? 0);
        }
        foreach ($s['pizzas'] ?? [] as $pz) {
            $nom = trim((string) ($pz['pizzaHist']['name'] ?? 'Produit inconnu'));
            $p[$nom] ??= ['vendus' => 0, 'froids' => 0, 'perimes' => 0, 'invendus' => 0, 'prix_total' => 0];
            $p[$nom]['vendus']     += (int) num($pz['pizzasCount'] ?? 0);
            $p[$nom]['froids']     += (int) num($pz['coldPizzasCount'] ?? 0);
            $p[$nom]['prix_total'] += num($pz['theoricalPrice'] ?? 0);
            $j['produits'] += (int) num($pz['pizzasCount'] ?? 0);
            $j['froids']   += (int) num($pz['coldPizzasCount'] ?? 0);
        }
        foreach ($s['losses'] ?? [] as $l) {
            $nom = trim((string) ($l['pizzaHist']['name'] ?? 'Produit inconnu'));
            $p[$nom] ??= ['vendus' => 0, 'froids' => 0, 'perimes' => 0, 'invendus' => 0, 'prix_total' => 0];
            $p[$nom]['perimes']  += (int) num($l['expiredCount'] ?? 0);
            $p[$nom]['invendus'] += (int) num($l['unsoldCount'] ?? 0);
            $j['perimes']          += (int) num($l['expiredCount'] ?? 0);
            $j['perimes_montant']  += num($l['expiredAmount'] ?? 0);
            $j['invendus']         += (int) num($l['unsoldCount'] ?? 0);
            $j['invendus_montant'] += num($l['unsoldAmount'] ?? 0);
        }
        unset($j, $p);
    }
    foreach ($out as &$o) {
        foreach (['ca_ttc', 'ca_ht', 'remises', 'cb', 'cb_web', 'autres_paiements', 'perimes_montant', 'invendus_montant'] as $k) {
            $o['jour'][$k] = round($o['jour'][$k], 2);
        }
    }
    return $out;
}

/** Détail des ventes d'une journée (heure de Paris, minuit à minuit, comme le site) */
function mpdVentes(string $token, string $groupe, string $jour): array
{
    $after  = (new DateTimeImmutable($jour . ' 00:00:00'))->getTimestamp() * 1000;
    $before = (new DateTimeImmutable($jour . ' 00:00:00 +1 day'))->getTimestamp() * 1000;
    $r = mpd('GET', 'api/groups/' . rawurlencode($groupe) . "/daySales?after=$after&before=$before", $token);
    $out = [];
    foreach ($r['daySales'] ?? [] as $s) {
        $d = mpdDate($s['date'] ?? null);
        if (empty($s['id']) || empty($s['apdId']) || !$d || $d->format('Y-m-d') !== $jour) {
            continue;
        }
        $montant = 0.0;
        foreach ($s['salePayments'] ?? [] as $p) {
            $montant += num($p['amount'] ?? 0);
        }
        $out[] = [
            'id'          => (string) $s['id'],
            'id_apd'      => (string) $s['apdId'],
            'heure'       => $d->format('Y-m-d H:i:s'),
            'montant'     => round($montant, 2),
            'nb_produits' => count($s['salePizzas'] ?? []),
        ];
    }
    return $out;
}

function logRun(PDO $pdo, string $account, string $from, string $to, int $n, string $status, ?string $msg): void
{
    $pdo->prepare('INSERT INTO sync_runs (source, account, date_from, date_to, nb_lines, status, message) VALUES (?,?,?,?,?,?,?)')
        ->execute(['mypizzadoor', $account, $from, $to, $n, $status, $msg]);
}

// ------------------------------------------------------------------------ main

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {

$args  = array_values(array_filter(array_slice($argv, 1), fn($a) => $a !== '--force'));
$force = in_array('--force', $argv, true);
if ($args) {
    $from = $args[0];
    $to   = $args[1] ?? $from;
} else {
    $from = date('Y-m-d', strtotime('-' . MPD_JOURS_RATTRAPAGE . ' days'));
    $to   = date('Y-m-d', strtotime('-1 day'));
}
foreach ([$from, $to] as $d) {
    $dt = DateTime::createFromFormat('!Y-m-d', $d);
    if (!$dt || $dt->format('Y-m-d') !== $d) { fwrite(STDERR, "Date invalide : $d (format AAAA-MM-JJ)\n"); exit(1); }
}
if ($from > $to) { fwrite(STDERR, "La date de début est après la date de fin\n"); exit(1); }

try {
    $pdo = get_db();
} catch (PDOException $e) {
    logMsg('ERREUR base de données : ' . $e->getMessage());
    exit(1);
}
if (!distributeurs_disponibles()) {
    logMsg('ERREUR : migration 029 (database/029_distributeurs.sql) à passer avant la première synchro');
    exit(1);
}

$exitCode = 0;
$societes = [];
foreach ($config['mypizzadoor_accounts'] ?? [] as $acc) {
    $label = $acc['label'] ?? $acc['email'];
    $token = null;
    $total = 0;
    try {
        $token    = mpdLogin($acc['email'], $acc['password']);
        $machines = mpdMachines($token);
        if (!$machines) throw new RuntimeException('Aucun distributeur trouvé pour ce compte');
        $groupes  = mpdGroupes($token);

        foreach ($machines as $id => $m) {
            $pid = (int) ($acc['machines'][$m['numero']] ?? $acc['project_id'] ?? 0);
            distributeur_enregistrer_machine($id, $label, $m['numero'], $m['nom'], $pid ?: null, $m['retire']);
            if ($pid) $societes[$pid] = true;
        }
        logMsg("$label : " . count($machines) . ' distributeur(s), ' . count($groupes) . ' groupe(s)');

        $ids = array_keys($machines);
        for ($day = $from; $day <= $to; $day = date('Y-m-d', strtotime("$day +1 day"))) {
            $conso = mpdConsolide($token, $day, $ids);
            foreach ($ids as $id) {
                // Machine sans vente ce jour-là : on écrit quand même une journée à zéro
                distributeur_enregistrer_jour($id, $day, $conso[$id]['jour'] ?? [], $conso[$id]['produits'] ?? []);
            }
            $ventes = [];
            foreach ($groupes as $g) {
                $ventes = array_merge($ventes, mpdVentes($token, (string) $g, $day));
            }
            $ventes = array_values(array_filter($ventes, fn($v) => isset($machines[$v['id_apd']])));
            $n = distributeur_enregistrer_ventes($day, $ids, $ventes);
            $total += $n;
            $ca = array_sum(array_map(fn($c) => $c['jour']['ca_ttc'], $conso));
            logMsg(sprintf('   %s : CA %.2f €, %d vente(s)', $day, $ca, $n));
            usleep(500000); // rester discret
        }
        logRun($pdo, $label, $from, $to, $total, 'ok', null);
    } catch (Throwable $e) {
        $exitCode = 1;
        logMsg("ERREUR $label : " . $e->getMessage());
        logRun($pdo, $label, $from, $to, 0, 'error', $e->getMessage());
    } finally {
        if ($token) mpdLogout($token);
    }
}

// Total de chaque société (toutes machines, tous comptes) -> tableau de bord
foreach (array_keys($societes) as $pid) {
    for ($day = $from; $day <= $to; $day = date('Y-m-d', strtotime("$day +1 day"))) {
        logMsg("   → dashboard société $pid, $day : " . distributeur_maj_saisie($pid, $day, $force));
    }
}
if (!$societes) {
    logMsg("Aucune société reliée : renseigner 'project_id' dans config/distributeurs.local.php");
}
exit($exitCode);
}
