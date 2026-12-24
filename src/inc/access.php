<?php

require_once __DIR__ . '/../config/db.php';

/**
 * Contrôle d'accès centralisé.
 *
 * RÈGLE : aucune page ne teste un rôle directement. Tout passe par les fonctions
 * de ce fichier. Si une vérification manque ici, elle manque partout — c'est
 * volontaire, ça évite qu'un oubli sur une page ouvre un accès non prévu.
 */

function start_session_once(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        // Le cookie de session ne doit pas être lisible en JavaScript, ni transiter
        // en clair sur le réseau. Le drapeau "secure" n'est activé qu'en HTTPS,
        // sinon la connexion deviendrait impossible en développement local.
        session_set_cookie_params([
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ]);
        session_start();
    }
    refuser_post_autre_site();
}

/**
 * Protection anti-falsification (CSRF) commune à tout le site : un formulaire envoyé
 * (POST) depuis un autre site est refusé. Les navigateurs indiquent toujours l'origine
 * d'un envoi de formulaire (en-tête Origin, à défaut Referer) ; si elle ne correspond pas
 * à l'adresse d'ADHUB, rien n'est enregistré. Complète les jetons csrf_champ() déjà
 * présents sur certains formulaires.
 */
function refuser_post_autre_site(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }
    $source = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($source === '') {
        $source = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    }
    if ($source === '') {
        return; // navigateur très ancien ou en-têtes retirés : on laisse passer
    }
    $hote = parse_url($source, PHP_URL_HOST);
    $port = parse_url($source, PHP_URL_PORT);
    $origine = $hote ? strtolower($hote . ($port ? ':' . $port : '')) : 'null';
    $attendu = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($attendu === '' || $origine === $attendu) {
        return;
    }
    http_response_code(403);
    exit('Envoi refusé : le formulaire ne vient pas du site ADHUB.');
}

/**
 * Vérifie l'e-mail et le mot de passe. Retourne l'utilisateur (avec role_code) ou null.
 * N'ouvre PAS la session : si la double authentification est active, il reste un code à demander.
 */
function verifier_identifiants(string $email, string $password): ?array
{
    $pdo = get_db();
    $stmt = $pdo->prepare(
        "SELECT u.*, r.code AS role_code
         FROM users u
         JOIN roles r ON r.id = u.role_id
         WHERE u.email = :email AND u.is_active = 1"
    );
    $stmt->execute(['email' => $email]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        return null;
    }
    return $user;
}

/** Ouvre la session d'un utilisateur dont l'identité est entièrement vérifiée */
function ouvrir_session(array $user): void
{
    start_session_once();
    session_regenerate_id(true); // évite la fixation de session
    unset($_SESSION['auth_attente']);
    $_SESSION['user_id']      = (int) $user['id'];
    $_SESSION['user_name']    = $user['name'];
    $_SESSION['role_code']    = $user['role_code'];
    $_SESSION['totp_enabled'] = !empty($user['totp_enabled']);
    $_SESSION['mdp_empreinte'] = session_empreinte_mdp((string) ($user['password_hash'] ?? ''));
}

/** Empreinte du mot de passe gardée en session : un changement de mot de passe ferme les autres sessions. */
function session_empreinte_mdp(string $passwordHash): string
{
    return hash('sha256', 'adhub-session|' . $passwordHash);
}

/**
 * Relit le compte en base une fois par page : un compte désactivé, ou dont le mot de
 * passe a changé (oubli, changement, retrait par la direction), est déconnecté aussitôt ;
 * un changement de rôle s'applique tout de suite.
 */
function session_toujours_valide(): bool
{
    $stmt = get_db()->prepare(
        "SELECT u.name, u.is_active, u.password_hash, r.code AS role_code
         FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = :id"
    );
    $stmt->execute(['id' => (int) $_SESSION['user_id']]);
    $u = $stmt->fetch();
    if (!$u || !$u['is_active']) {
        return false;
    }
    $empreinte = session_empreinte_mdp((string) $u['password_hash']);
    if (isset($_SESSION['mdp_empreinte']) && !hash_equals($_SESSION['mdp_empreinte'], $empreinte)) {
        return false;
    }
    $_SESSION['mdp_empreinte'] = $empreinte; // sessions ouvertes avant cette vérification
    $_SESSION['user_name'] = $u['name'];
    $_SESSION['role_code'] = $u['role_code'];
    return true;
}

/**
 * Connexion par mot de passe seul. Retourne false si les identifiants sont faux
 * ou si un code de double authentification est encore nécessaire (cas normal).
 */
function attempt_login(string $email, string $password): bool
{
    require_once __DIR__ . '/double_auth.php';
    $user = verifier_identifiants($email, $password);
    if ($user === null || double_auth_requise($user)) {
        return false;
    }
    ouvrir_session($user);
    return true;
}

function logout(): void
{
    start_session_once();
    $_SESSION = [];
    session_destroy();
}

function current_user(): ?array
{
    start_session_once();
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    static $verifiee = null;
    if ($verifiee !== $_SESSION['user_id']) {
        if (!session_toujours_valide()) {
            $_SESSION = []; // déconnecté : la prochaine page renvoie vers la connexion
            return null;
        }
        $verifiee = $_SESSION['user_id'];
    }
    return [
        'id'        => (int) $_SESSION['user_id'],
        'name'      => $_SESSION['user_name'] ?? '',
        'role_code' => $_SESSION['role_code'] ?? '',
    ];
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

function is_direction(): bool
{
    $u = current_user();
    return $u !== null && $u['role_code'] === 'direction';
}

/**
 * À appeler en toute première ligne de chaque page protégée.
 */
function require_login(): void
{
    if (!is_logged_in()) {
        header('Location: /pages/login.php');
        exit;
    }

    // Double authentification obligatoire pour certains rôles : tant qu'elle n'est pas
    // activée, l'utilisateur ne peut qu'aller l'activer (ou se déconnecter).
    require_once __DIR__ . '/double_auth.php';
    $page = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if (empty($_SESSION['totp_enabled'])
        && double_auth_est_obligatoire($_SESSION['role_code'] ?? null)
        && !in_array($page, ['double_authentification.php', 'logout.php'], true)) {
        header('Location: /pages/double_authentification.php?obligatoire=1');
        exit;
    }
}

function require_direction(): void
{
    require_login();
    if (!is_direction()) {
        http_response_code(403);
        echo "Accès refusé.";
        exit;
    }
}

/**
 * Projets visibles par l'utilisateur courant.
 * Direction : tous les projets actifs.
 * Autres : uniquement ceux listés dans project_user_access.
 */
function get_visible_projects(): array
{
    $user = current_user();
    if ($user === null) {
        return [];
    }

    $pdo = get_db();

    if (is_direction()) {
        $sql = "SELECT p.*, pt.label AS type_label, pt.code AS type_code
                FROM projects p
                JOIN project_types pt ON pt.id = p.project_type_id
                WHERE p.status = 'active'
                ORDER BY pt.label, p.name";
        return $pdo->query($sql)->fetchAll();
    }

    $sql = "SELECT p.*, pt.label AS type_label, pt.code AS type_code,
                   pua.access_level, pua.scope
            FROM projects p
            JOIN project_types pt ON pt.id = p.project_type_id
            JOIN project_user_access pua ON pua.project_id = p.id
            WHERE pua.user_id = :uid AND p.status = 'active'
            ORDER BY pt.label, p.name";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(['uid' => $user['id']]);
    return $stmt->fetchAll();
}

function get_access_row(int $projectId): ?array
{
    $user = current_user();
    if ($user === null) {
        return null;
    }

    $pdo = get_db();
    $stmt = $pdo->prepare(
        "SELECT * FROM project_user_access WHERE user_id = :uid AND project_id = :pid"
    );
    $stmt->execute(['uid' => $user['id'], 'pid' => $projectId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * $section : 'dashboard' | 'documents' | 'fiche'
 * Un accès de scope 'all' ouvre toutes les sections.
 */
function can_view_project(int $projectId, string $section = 'fiche'): bool
{
    if (!is_logged_in()) {
        return false;
    }
    if (is_direction()) {
        return true;
    }

    $access = get_access_row($projectId);
    if ($access === null) {
        return false;
    }
    if ($access['scope'] === 'all') {
        return true;
    }
    return $access['scope'] === $section;
}

function can_edit_project(int $projectId): bool
{
    if (!is_logged_in()) {
        return false;
    }
    if (is_direction()) {
        return true;
    }

    $access = get_access_row($projectId);
    return $access !== null && $access['access_level'] === 'write';
}

/**
 * À appeler après avoir chargé un projet, avant d'afficher quoi que ce soit.
 */
function require_project_access(int $projectId, string $section = 'fiche'): void
{
    require_login();
    if (!can_view_project($projectId, $section)) {
        http_response_code(403);
        echo "Vous n'avez pas accès à cette société.";
        exit;
    }
}

function require_project_edit(int $projectId): void
{
    require_login();
    if (!can_edit_project($projectId)) {
        http_response_code(403);
        echo "Vous n'avez pas les droits de modification sur cette société.";
        exit;
    }
}

/* ------------------------------------------------------------------ */
/* Administration des utilisateurs (réservée à la direction)           */
/* ------------------------------------------------------------------ */

function get_all_roles(): array
{
    return get_db()->query("SELECT * FROM roles ORDER BY label")->fetchAll();
}

function get_all_users(): array
{
    $sql = "SELECT u.*, r.label AS role_label, r.code AS role_code
            FROM users u
            JOIN roles r ON r.id = u.role_id
            ORDER BY u.name";
    return get_db()->query($sql)->fetchAll();
}

function get_user(int $id): ?array
{
    $stmt = get_db()->prepare(
        "SELECT u.*, r.label AS role_label, r.code AS role_code
         FROM users u JOIN roles r ON r.id = u.role_id
         WHERE u.id = :id"
    );
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function create_user(string $name, string $email, string $password, int $roleId): int
{
    $pdo = get_db();
    $stmt = $pdo->prepare(
        "INSERT INTO users (name, email, password_hash, role_id)
         VALUES (:name, :email, :hash, :role_id)"
    );
    $stmt->execute([
        'name'    => $name,
        'email'   => $email,
        'hash'    => password_hash($password, PASSWORD_DEFAULT),
        'role_id' => $roleId,
    ]);
    return (int) $pdo->lastInsertId();
}

function set_user_active(int $userId, bool $active): void
{
    $stmt = get_db()->prepare("UPDATE users SET is_active = :a WHERE id = :id");
    $stmt->execute(['a' => $active ? 1 : 0, 'id' => $userId]);
}

function update_password(int $userId, string $newPassword): void
{
    $hash = password_hash($newPassword, PASSWORD_DEFAULT);
    $stmt = get_db()->prepare("UPDATE users SET password_hash = :h WHERE id = :id");
    $stmt->execute(['h' => $hash, 'id' => $userId]);
    // Son propre changement (Mon compte) ne déconnecte pas la session en cours, seulement les autres
    if (session_status() === PHP_SESSION_ACTIVE && (int) ($_SESSION['user_id'] ?? 0) === $userId) {
        $_SESSION['mdp_empreinte'] = session_empreinte_mdp($hash);
    }
}

/** Modifie le nom et l'e-mail d'un compte (par la direction). */
function update_user_identity(int $userId, string $name, string $email): void
{
    $stmt = get_db()->prepare("UPDATE users SET name = :n, email = :e WHERE id = :id");
    $stmt->execute(['n' => $name, 'e' => $email, 'id' => $userId]);
}

/** Retire le mot de passe d'un compte (connexion impossible jusqu'au choix par lien e-mail). */
function retirer_mot_de_passe(int $userId): void
{
    get_db()->prepare("UPDATE users SET password_hash = '!a-definir' WHERE id = :id")->execute(['id' => $userId]);
}

/** Vrai si le compte n'a pas encore de mot de passe (créé par migration, empreinte invalide). */
function user_sans_mot_de_passe(array $user): bool
{
    return str_starts_with((string) ($user['password_hash'] ?? ''), '!');
}

function get_user_access(int $userId): array
{
    $sql = "SELECT pua.*, p.name AS project_name, pt.label AS type_label
            FROM project_user_access pua
            JOIN projects p ON p.id = pua.project_id
            JOIN project_types pt ON pt.id = p.project_type_id
            WHERE pua.user_id = :uid
            ORDER BY pt.label, p.name";
    $stmt = get_db()->prepare($sql);
    $stmt->execute(['uid' => $userId]);
    return $stmt->fetchAll();
}

function grant_access(int $userId, int $projectId, string $accessLevel = 'read', string $scope = 'all'): void
{
    $pdo = get_db();
    $stmt = $pdo->prepare(
        "INSERT INTO project_user_access (user_id, project_id, access_level, scope)
         VALUES (:uid, :pid, :lvl, :scope)
         ON DUPLICATE KEY UPDATE access_level = :lvl2, scope = :scope2"
    );
    $stmt->execute([
        'uid' => $userId, 'pid' => $projectId,
        'lvl' => $accessLevel, 'scope' => $scope,
        'lvl2' => $accessLevel, 'scope2' => $scope,
    ]);
}

function revoke_access(int $userId, int $projectId): void
{
    $stmt = get_db()->prepare(
        "DELETE FROM project_user_access WHERE user_id = :uid AND project_id = :pid"
    );
    $stmt->execute(['uid' => $userId, 'pid' => $projectId]);
}
