<?php
/**
 * CRM prospects immobiliers (location, vente, biens et matching), intégré à ADHUB.
 *
 * Application d'origine : CRM autonome « prospects » (connexion séparée). Ici elle
 * utilise la connexion ADHUB (mot de passe + double authentification) et la base
 * ADHUB (tables crm_*, migration 030). L'onglet « Prospects » de la barre du haut
 * n'apparaît que pour les comptes listés dans PROSPECTS_ACCES.
 *
 * Rôles dans le CRM :
 *   lecteur      : consultation seule
 *   contributeur : créer et modifier les fiches, l'historique, les biens
 *   editeur      : en plus, paramètres, anonymisation, purge, journal
 *
 * Pour ajouter ou retirer quelqu'un : modifier PROSPECTS_ACCES
 * (adresse de connexion ADHUB en minuscules => rôle).
 *
 * Les fiches sont chiffrées en base (AES-256-GCM). La clé est lue, dans l'ordre :
 *   1. config.local.php, entrée 'crm_cle' (32 octets en base64)
 *   2. ~/crm-config.php du CRM autonome, entrée 'key' (même clé que l'ancienne install)
 *   3. config/crm_cle.local.php, créé automatiquement au premier usage.
 * Sans la clé, les fiches sont illisibles : la sauvegarder à part.
 */
require_once __DIR__ . '/access.php';
require_once __DIR__ . '/../config/db.php';

const PROSPECTS_ACCES = [
    'ryad.haddad10@gmail.com'  => 'editeur',  // compte admin (Direction) de Kader
    'laetitia.mdb@outlook.com' => 'editeur',  // Laetitia Mastrantuono
    'scihoteldieu@gmail.com'   => 'editeur',  // Arnaud Duvivier
];

/** Compte ADHUB connecté + rôle CRM, ou null s'il n'a pas accès au CRM. */
function prospects_utilisateur(): ?array
{
    static $cache = false;
    if ($cache !== false) {
        return $cache;
    }
    $cache = null;
    $u = current_user();
    if ($u === null) {
        return null;
    }
    try {
        $st = get_db()->prepare('SELECT id, email, name FROM users WHERE id = :id AND is_active = 1');
        $st->execute(['id' => $u['id']]);
        $row = $st->fetch() ?: null;
    } catch (Throwable $e) {
        return null;
    }
    if (!$row) {
        return null;
    }
    $email = mb_strtolower(trim((string) $row['email']));
    $role = PROSPECTS_ACCES[$email] ?? null;
    if ($role === null) {
        return null;
    }
    return $cache = ['id' => (int) $row['id'], 'email' => $email, 'name' => (string) $row['name'], 'role' => $role];
}

/** Vrai si l'utilisateur connecté doit voir l'onglet Prospects. */
function voit_prospects(): bool
{
    return prospects_utilisateur() !== null;
}

/** Clé de chiffrement brute (32 octets). Lève une exception si elle est invalide. */
function prospects_cle(): string
{
    static $cle = null;
    if ($cle !== null) {
        return $cle;
    }
    $b64 = config_locale()['crm_cle'] ?? null;

    if ($b64 === null) {
        $home = getenv('HOME') ?: (function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['dir'] ?? '') : '');
        $ancienne = $home !== '' ? rtrim($home, '/') . '/crm-config.php' : '';
        if ($ancienne !== '' && is_readable($ancienne)) {
            $cfg = require $ancienne;
            $b64 = is_array($cfg) ? ($cfg['key'] ?? null) : null;
        }
    }

    if ($b64 === null) {
        $fichier = __DIR__ . '/../config/crm_cle.local.php';
        if (!is_readable($fichier)) {
            $nouvelle = base64_encode(random_bytes(32));
            $contenu = "<?php\n// Clé de chiffrement du CRM prospects. À SAUVEGARDER À PART : sans elle, les fiches sont illisibles.\n// Ne jamais versionner, ne jamais supprimer.\nreturn '" . $nouvelle . "';\n";
            $fd = @fopen($fichier, 'x'); // échoue si un autre appel vient de la créer
            if ($fd !== false) {
                fwrite($fd, $contenu);
                fclose($fd);
                @chmod($fichier, 0600);
            }
        }
        $lu = is_readable($fichier) ? require $fichier : null;
        $b64 = is_string($lu) ? $lu : null;
    }

    $raw = base64_decode((string) $b64, true);
    if ($raw === false || strlen($raw) !== 32) {
        throw new RuntimeException('Clé de chiffrement du CRM absente ou invalide.');
    }
    return $cle = $raw;
}

/*
 * Biens du site duvivier-access.fr (base duar1619_immo, même compte o2switch),
 * lus en direct et en lecture seule pour le rapprochement avec les prospects.
 * Accès : l'utilisateur MySQL d'ADHUB doit avoir le droit SELECT sur cette base
 * (cPanel > Bases de données MySQL > Ajouter un utilisateur à une base > SELECT).
 * Nom de la base réglable dans config.local.php : 'immo_db_name'.
 */
function prospects_immo_pdo(): ?PDO
{
    $nom = config_locale()['immo_db_name'] ?? getenv('IMMO_DB_NAME') ?: (est_en_production() ? 'duar1619_immo' : null);
    if (!$nom) {
        return null;
    }
    $c = get_db_config();
    return new PDO("mysql:host={$c['host']};dbname={$nom};charset=utf8mb4", $c['user'], $c['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 5,
    ]);
}

/** Type de bien duvivier-access -> type du CRM. */
function prospects_type_vente(?string $t): ?string
{
    $t = trim((string) $t);
    return [
        'Maison' => 'Maison', 'Appartement' => 'Appartement', 'Studio' => 'Appartement', 'Immeuble' => 'Immeuble',
        'Bureau' => 'Bureau', 'Local commercial' => 'Commerce / local', 'Terrain' => 'Terrain',
        'Parking / Garage' => 'Parking / garage',
    ][$t] ?? ($t !== '' && $t !== 'Autre' ? $t : null);
}
function prospects_type_location(?string $t, $pieces): ?string
{
    $n = mb_strtolower((string) $t);
    if (str_contains($n, 'maison')) return 'Maison';
    if (str_contains($n, 'parking') || str_contains($n, 'garage')) return 'Parking / garage';
    if (str_contains($n, 'bureau')) return 'Bureau';
    if (str_contains($n, 'local') || str_contains($n, 'commerce')) return 'Local professionnel';
    if (str_contains($n, 'coloc')) return 'Colocation';
    if (str_contains($n, 'studio')) return 'Studio';
    $p = (int) $pieces;
    if ($p >= 5) return 'T5 et +';
    if ($p >= 1) return 'T' . $p;
    return $t !== null && trim($t) !== '' ? trim($t) : null;
}
function prospects_nombre($v): ?float
{
    return $v === null || $v === '' ? null : (float) $v;
}

/**
 * Biens de duvivier-access au format du CRM.
 * Retourne ['biens' => [...], 'erreur' => null|message]. Ne lève jamais d'exception.
 */
function prospects_biens_externes(): array
{
    try {
        $pdo = prospects_immo_pdo();
        if ($pdo === null) {
            return ['biens' => [], 'erreur' => null];
        }
        $out = [];
        $base = 'https://duvivier-access.fr/';

        // Ventes : lots rattachés à un immeuble (adresse, ville)
        $lots = $pdo->query('SELECT l.*, b.adresse AS b_adresse, b.ville AS b_ville, b.code_postal AS b_cp
                             FROM lots l LEFT JOIN batiments b ON b.id = l.batiment_id')->fetchAll();
        foreach ($lots as $l) {
            $statut = (string) ($l['statut'] ?? 'Disponible');
            $publiee = !array_key_exists('publiee', $l) || (int) $l['publiee'] === 1;
            $out[] = [
                'id'          => 'dv-v' . (int) $l['id'],
                'ext'         => 'duvivier',
                'extUrl'      => $base . 'fiche.html?id=' . (int) $l['batiment_id'] . '&lot=' . (int) $l['id'],
                'op'          => 'Vente',
                'ref'         => trim(($l['nom_lot'] ?? 'Lot') . ' – ' . ($l['b_adresse'] ?? '')),
                'type'        => prospects_type_vente($l['type_bien'] ?? null),
                'secteur'     => $l['b_ville'] ?? null,
                'adresse'     => trim(($l['b_adresse'] ?? '') . ' ' . ($l['b_cp'] ?? '') . ' ' . ($l['b_ville'] ?? '')),
                'surface'     => prospects_nombre($l['surface'] ?? null),
                'chambres'    => prospects_nombre($l['chambres'] ?? null),
                'prix'        => prospects_nombre($l['prix_net_vendeur'] ?? null),
                'occupation'  => !empty($l['loue']) ? 'Loué' : 'Libre',
                'statutB'     => match ($statut) {
                    'Disponible'     => $publiee ? 'Disponible' : 'Retiré',
                    'Sous compromis' => 'Sous option / offre', // non proposé (bienActive),
                    'Vendu'          => 'Loué / vendu',
                    default          => 'Retiré',
                },
                'diffusion'   => $publiee ? 'Diffusé sur les portails' : 'Réseau uniquement (avant diffusion)',
                'notes'       => 'Prix net vendeur. Statut sur duvivier-access : ' . $statut . '.',
            ];
        }

        // Locations : annonces
        $locs = $pdo->query('SELECT * FROM locations')->fetchAll();
        $auj = (new DateTime('now', new DateTimeZone('Europe/Paris')))->format('Y-m-d');
        foreach ($locs as $l) {
            // Même règle que duvivier-access (loc_format) : une date de disponibilité prime
            // (passée = disponible, à venir = bientôt) ; sinon « Loué… » dans disponibilite = louée.
            $date = $l['disponible_le'] ?? null;
            $louee = !$date && preg_match('/^\s*lou(é|e)e?\b/iu', (string) ($l['disponibilite'] ?? ''));
            $publiee = (int) ($l['publiee'] ?? 1) === 1;
            $cc = (prospects_nombre($l['loyer_hc'] ?? null) ?? 0) + (prospects_nombre($l['charges'] ?? null) ?? 0);
            $out[] = [
                'id'        => 'dv-l' . (int) $l['id'],
                'ext'       => 'duvivier',
                'extUrl'    => $base . 'location.html?id=' . (int) $l['id'],
                'op'        => 'Location',
                'ref'       => (string) ($l['titre'] ?? 'Location'),
                'type'      => prospects_type_location($l['type_bien'] ?? null, $l['pieces'] ?? null),
                'secteur'   => $l['ville'] ?? null,
                'adresse'   => trim(($l['adresse'] ?? '') . ' ' . ($l['code_postal'] ?? '') . ' ' . ($l['ville'] ?? '')),
                'surface'   => prospects_nombre($l['surface'] ?? null),
                'chambres'  => prospects_nombre($l['chambres'] ?? null),
                'prix'      => $cc > 0 ? $cc : null,
                'meuble'    => !empty($l['meuble']) ? 'Meublé' : 'Non meublé',
                'dispo'     => $l['disponible_le'] ?? null,
                'statutB'   => $louee ? 'Loué / vendu' : ($publiee ? 'Disponible' : 'Retiré'),
                'diffusion' => 'Diffusé sur les portails',
                'notes'     => trim(($l['quartier'] ? 'Quartier : ' . $l['quartier'] . '. ' : '') . 'Loyer charges comprises.'
                               . ($date && $date > $auj ? ' Libre à partir du ' . date('d/m/Y', strtotime($date)) . '.' : '')
                               . (!empty($l['disponibilite']) ? ' Disponibilité sur duvivier-access : ' . $l['disponibilite'] . '.' : '')),
            ];
        }
        return ['biens' => $out, 'erreur' => null];
    } catch (Throwable $e) {
        error_log('[crm-prospects] biens duvivier-access : ' . $e->getMessage());
        $msg = str_contains($e->getMessage(), 'denied')
            ? 'Biens de duvivier-access non lus : l’accès à la base n’est pas encore autorisé (droit SELECT à donner dans cPanel).'
            : 'Biens de duvivier-access momentanément indisponibles.';
        return ['biens' => [], 'erreur' => $msg];
    }
}
