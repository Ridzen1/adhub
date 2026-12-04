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
