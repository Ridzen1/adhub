<?php
/**
 * API du CRM prospects (appelée par prospects/app.js).
 * Connexion : celle d'ADHUB. Accès : PROSPECTS_ACCES (inc/prospects.php).
 */
declare(strict_types=1);
require_once __DIR__ . '/../../inc/prospects.php';

ini_set('display_errors', '0');
set_exception_handler(function (Throwable $e) {
    error_log('[crm-prospects] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['error' => 'Erreur serveur. Réessaie ou préviens l’administrateur.']);
});

/* ---------- réponses ---------- */
function out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(int $code, string $msg): void { out(['error' => $msg], $code); }

function body(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 1048576) ?: '';
    if ($raw === '') return [];
    $j = json_decode($raw, true);
    if (!is_array($j)) fail(400, 'Requête invalide.');
    return $j;
}
function client_ip(): string { return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); }
function db(): PDO { return get_db(); }

/* ---------- chiffrement AES-256-GCM (données liées à leur fiche par l'AAD) ---------- */
function enc(string $plain, string $aad): string
{
    $iv = random_bytes(12); $tag = '';
    $c = openssl_encrypt($plain, 'aes-256-gcm', prospects_cle(), OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
    if ($c === false) fail(500, 'Chiffrement impossible.');
    return 'v1:' . base64_encode($iv . $tag . $c);
}
function dec(string $blob, string $aad): ?array
{
    if (strncmp($blob, 'v1:', 3) !== 0) return null;
    $raw = base64_decode(substr($blob, 3), true);
    if ($raw === false || strlen($raw) < 28) return null;
    $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', prospects_cle(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $aad);
    if ($p === false) return null;
    $j = json_decode($p, true);
    return is_array($j) ? $j : null;
}

/* ---------- session ADHUB ---------- */
function require_user(?string $min = null): array
{
    if (current_user() === null) fail(401, 'Session expirée : reconnecte-toi.');
    $u = prospects_utilisateur();
    if ($u === null) fail(403, 'Ton compte n’a pas accès aux prospects.');
    $rank = ['lecteur' => 0, 'contributeur' => 1, 'editeur' => 2];
    if ($min && $rank[$u['role']] < $rank[$min]) fail(403, 'Ton compte n’a pas les droits pour cette action.');
    return $u;
}
function check_csrf(): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (empty($_SESSION['crm_csrf']) || !is_string($sent) || !hash_equals($_SESSION['crm_csrf'], $sent)) fail(403, 'Jeton de sécurité invalide : recharge la page.');
}

/* ---------- journal ---------- */
function audit(?int $uid, string $action, ?string $col = null, ?string $id = null, ?string $detail = null): void
{
    db()->prepare('INSERT INTO crm_audit (user_id, action, col, fiche_id, detail, ip) VALUES (?,?,?,?,?,?)')
       ->execute([$uid, $action, $col, $id, $detail !== null ? mb_substr($detail, 0, 255) : null, client_ip()]);
}
function bump_rev(): void { db()->exec("UPDATE crm_meta SET v = v + 1 WHERE k = 'rev'"); }

header('X-Content-Type-Options: nosniff');
start_session_once();
if (empty($_SESSION['crm_csrf'])) $_SESSION['crm_csrf'] = bin2hex(random_bytes(32));

const COLS = ['location', 'vente', 'biens'];
$r = (string) ($_GET['r'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'POST') check_csrf();
elseif ($method !== 'GET') fail(405, 'Méthode non autorisée.');

function valid_col($c): string { if (!in_array($c, COLS, true)) fail(400, 'Table inconnue.'); return $c; }
function valid_id($id): string { if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id)) fail(400, 'Identifiant invalide.'); return $id; }
function clean_doc($doc): array
{
    if (!is_array($doc) || array_is_list($doc) && $doc !== []) fail(400, 'Fiche invalide.');
    unset($doc['id'], $doc['_rev'], $doc['_by']);
    $json = json_encode($doc, JSON_UNESCAPED_UNICODE);
    if ($json === false || strlen($json) > 262144) fail(413, 'Fiche trop volumineuse.');
    return $doc;
}
function idx(string $col, array $d): array
{
    $s = fn($v, $n) => is_string($v) && $v !== '' ? mb_substr($v, 0, $n) : null;
    $rel = is_string($d['relance'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d['relance']) ? $d['relance'] : null;
    return [$s($d['qualif'] ?? null, 20), $s($d['statut'] ?? ($d['statutB'] ?? null), 60), $rel, $col === 'biens' ? $s($d['op'] ?? null, 10) : null];
}
function row_out(array $row): ?array
{
    $d = dec($row['data'], $row['col'] . '/' . $row['id']);
    if ($d === null) return null;
    $d['id'] = $row['id']; $d['_rev'] = $row['updated_at']; $d['_by'] = $row['updated_by'] !== null ? (int) $row['updated_by'] : null;
    return $d;
}
function load_row(string $col, string $id, bool $lock = false): ?array
{
    $st = db()->prepare('SELECT * FROM crm_fiches WHERE col = ? AND id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([$col, $id]);
    return $st->fetch() ?: null;
}
function save_row(string $col, string $id, array $doc, int $uid, bool $exists): string
{
    [$q, $s, $rel, $op] = idx($col, $doc);
    $blob = enc(json_encode($doc, JSON_UNESCAPED_UNICODE), "$col/$id");
    if ($exists) {
        db()->prepare('UPDATE crm_fiches SET data=?, qualif=?, statut=?, relance=?, op=?, updated_at=CURRENT_TIMESTAMP(6), updated_by=? WHERE col=? AND id=?')
           ->execute([$blob, $q, $s, $rel, $op, $uid, $col, $id]);
    } else {
        db()->prepare('INSERT INTO crm_fiches (col, id, data, qualif, statut, relance, op, created_by, updated_by) VALUES (?,?,?,?,?,?,?,?,?)')
           ->execute([$col, $id, $blob, $q, $s, $rel, $op, $uid, $uid]);
    }
    bump_rev();
    return (string) load_row($col, $id)['updated_at'];
}
function settings_get(): array
{
    $out = [];
    foreach (db()->query('SELECT k, v FROM crm_settings') as $row) { $v = json_decode($row['v'], true); if ($v !== null) $out[$row['k']] = $v; }
    return $out;
}

switch ($r) {

case 'me':
    $u = require_user();
    out(['user' => ['id' => $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role']], 'csrf' => $_SESSION['crm_csrf']]);

case 'data':
    require_user();
    $rev = (int) db()->query("SELECT v FROM crm_meta WHERE k = 'rev'")->fetchColumn();
    if (isset($_GET['rev']) && (int) $_GET['rev'] === $rev) out(['unchanged' => true, 'rev' => $rev]);
    $res = ['rev' => $rev, 'location' => [], 'vente' => [], 'biens' => [], 'settings' => settings_get(), 'users' => [], 'unreadable' => 0];
    foreach (db()->query('SELECT * FROM crm_fiches') as $row) {
        $d = row_out($row);
        if ($d === null) { $res['unreadable']++; continue; }
        $res[$row['col']][] = $d;
    }
    // Noms des auteurs des fiches (comptes ADHUB)
    $sql = 'SELECT id, name FROM users WHERE id IN (SELECT created_by FROM crm_fiches UNION SELECT updated_by FROM crm_fiches)';
    foreach (db()->query($sql) as $row) $res['users'][(string) $row['id']] = $row['name'];
    $ext = prospects_biens_externes();
    $res['biens_ext'] = $ext['biens'];
    $res['biens_ext_erreur'] = $ext['erreur'];
    out($res);

case 'put':
    $u = require_user('contributeur');
    $b = body();
    $col = valid_col($b['col'] ?? '');
    $doc = clean_doc($b['doc'] ?? null);
    $id = isset($b['id']) && $b['id'] !== null ? valid_id($b['id']) : bin2hex(random_bytes(10));
    db()->beginTransaction();
    $row = load_row($col, $id, true);
    if ($row && isset($b['base']) && $b['base'] !== $row['updated_at']) { db()->rollBack(); fail(409, 'Cette fiche vient d’être modifiée par un collègue. Elle a été rechargée : vérifie et enregistre à nouveau.'); }
    if ($row && !isset($b['id'])) { db()->rollBack(); fail(409, 'Conflit d’identifiant, réessaie.'); }
    $revDoc = save_row($col, $id, $doc, $u['id'], (bool) $row);
    db()->commit();
    audit($u['id'], $row ? 'modification' : 'creation', $col, $id);
    out(['id' => $id, '_rev' => $revDoc]);

case 'patch':
    $u = require_user('contributeur');
    $b = body();
    $col = valid_col($b['col'] ?? '');
    $id = valid_id($b['id'] ?? '');
    $part = clean_doc($b['part'] ?? []);
    $append = is_array($b['append'] ?? null) ? $b['append'] : [];
    db()->beginTransaction();
    $row = load_row($col, $id, true);
    if (!$row) { db()->rollBack(); fail(404, 'Fiche introuvable (supprimée ?).'); }
    $doc = dec($row['data'], "$col/$id");
    if ($doc === null) { db()->rollBack(); fail(500, 'Fiche illisible (clé de chiffrement ?).'); }
    foreach ($part as $k => $v) $doc[$k] = $v;
    foreach ($append as $k => $entry) {
        if (!is_string($k) || !is_array($entry)) continue;
        $list = is_array($doc[$k] ?? null) ? $doc[$k] : [];
        array_unshift($list, $entry);
        $doc[$k] = array_slice($list, 0, 1000);
    }
    $doc = clean_doc($doc);
    $revDoc = save_row($col, $id, $doc, $u['id'], true);
    db()->commit();
    audit($u['id'], !empty($doc['anon']) && !empty($part['anon']) ? 'anonymisation' : 'modification', $col, $id, $append ? 'ajout historique' : null);
    out(['id' => $id, '_rev' => $revDoc]);

case 'delete':
    $u = require_user('contributeur');
    $b = body();
    $col = valid_col($b['col'] ?? '');
    $id = valid_id($b['id'] ?? '');
    db()->prepare('DELETE FROM crm_fiches WHERE col = ? AND id = ?')->execute([$col, $id]);
    bump_rev();
    audit($u['id'], 'suppression', $col, $id);
    out(['ok' => true]);

case 'settings':
    $u = require_user('editeur');
    $b = body();
    $s = $b['settings'] ?? null;
    if (!is_array($s)) fail(400, 'Paramètres invalides.');
    $allowed = ['retention' => 'int', 'frais' => 'num', 'societe' => 'str', 'contactRGPD' => 'str', 'secteurs' => 'list'];
    $st = db()->prepare('INSERT INTO crm_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
    foreach ($allowed as $k => $t) {
        if (!array_key_exists($k, $s)) continue;
        $v = $s[$k];
        $v = match ($t) {
            'int' => max(1, min(120, (int) $v)),
            'num' => max(0, min(30, (float) $v)),
            'str' => mb_substr(trim((string) $v), 0, 200),
            'list' => array_values(array_slice(array_filter(array_map(fn($x) => mb_substr(trim((string) $x), 0, 80), is_array($v) ? $v : [])), 0, 300)),
        };
        $st->execute([$k, json_encode($v, JSON_UNESCAPED_UNICODE)]);
    }
    bump_rev();
    audit($u['id'], 'parametres');
    out(['settings' => settings_get()]);

case 'audit':
    $u = require_user();
    $b = body();
    $action = in_array($b['action'] ?? '', ['export', 'export_fiche'], true) ? $b['action'] : 'export';
    audit($u['id'], $action, isset($b['col']) && in_array($b['col'], COLS, true) ? $b['col'] : null, isset($b['id']) && is_string($b['id']) ? mb_substr($b['id'], 0, 40) : null, mb_substr((string) ($b['detail'] ?? ''), 0, 200));
    out(['ok' => true]);

case 'audit_log':
    require_user('editeur');
    $rows = db()->query('SELECT a.at, a.action, a.col, a.fiche_id, a.detail, a.ip, u.name FROM crm_audit a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 200')->fetchAll();
    out(['log' => $rows]);

case 'users':
    require_user('editeur');
    $liste = [];
    $st = db()->prepare('SELECT name, is_active FROM users WHERE LOWER(TRIM(email)) = ?');
    foreach (PROSPECTS_ACCES as $email => $role) {
        $st->execute([$email]);
        $row = $st->fetch() ?: null;
        $liste[] = ['email' => $email, 'name' => $row['name'] ?? $email, 'role' => $role, 'active' => $row && (int) $row['is_active'] === 1 ? 1 : 0];
    }
    out(['users' => $liste]);

default:
    fail(404, 'Route inconnue.');
}
