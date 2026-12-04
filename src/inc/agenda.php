<?php
/**
 * Agenda partagé (onglet « Agenda » de la barre du haut), demande de Kader du 2026-12-04.
 *
 * Réservé aux comptes listés dans AGENDA_ACCES : Laetitia, Arnaud et le compte admin
 * de Kader. Chacun voit les rendez-vous de tous. Laetitia et Arnaud créent et modifient
 * leurs propres rendez-vous ; un compte « admin » crée et modifie ceux de tout le monde.
 *
 * Pour ajouter ou retirer quelqu'un : modifier AGENDA_ACCES (adresse de connexion
 * en minuscules). Table agenda_rdv : migration 031_agenda.sql.
 */
require_once __DIR__ . '/access.php';
require_once __DIR__ . '/../config/db.php';

/** email => réglages. 'couleur' : couleur de la personne dans l'agenda. */
const AGENDA_ACCES = [
    'laetitia.mdb@outlook.com' => ['prenom' => 'Laetitia', 'couleur' => '#1F5FAD', 'admin' => false],
    'scihoteldieu@gmail.com'   => ['prenom' => 'Arnaud',   'couleur' => '#C8A84B', 'admin' => false],
    'ryad.haddad10@gmail.com'  => ['prenom' => 'Kader',    'couleur' => '#0F7B55', 'admin' => true],
];

/** Personnes de l'agenda trouvées dans la base : user_id => [id, email, prenom, nom, couleur, admin]. */
function agenda_personnes(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    try {
        $emails = array_keys(AGENDA_ACCES);
        $in = implode(',', array_fill(0, count($emails), '?'));
        $st = get_db()->prepare("SELECT id, email, name FROM users WHERE is_active = 1 AND LOWER(TRIM(email)) IN ($in)");
        $st->execute($emails);
        $lignes = [];
        foreach ($st->fetchAll() as $row) {
            $email = mb_strtolower(trim((string) $row['email']));
            $lignes[$email] = ['id' => (int) $row['id'], 'email' => $email, 'nom' => (string) $row['name']] + AGENDA_ACCES[$email];
        }
        // Ordre de AGENDA_ACCES (Laetitia, Arnaud, puis Kader)
        foreach ($emails as $email) {
            if (isset($lignes[$email])) {
                $cache[$lignes[$email]['id']] = $lignes[$email];
            }
        }
    } catch (Throwable $e) {
        $cache = [];
    }
    return $cache;
}

/** Personne connectée si elle a accès à l'agenda, sinon null. */
function agenda_utilisateur(): ?array
{
    $u = current_user();
    if ($u === null) {
        return null;
    }
    return agenda_personnes()[$u['id']] ?? null;
}

/** Vrai si l'utilisateur connecté doit voir l'onglet Agenda. */
function voit_agenda(): bool
{
    return agenda_utilisateur() !== null;
}

/** Vrai si la table existe (migration 031 passée). */
function agenda_disponible(): bool
{
    static $ok = null;
    if ($ok === null) {
        try {
            get_db()->query('SELECT 1 FROM agenda_rdv LIMIT 1');
            $ok = true;
        } catch (PDOException $e) {
            $ok = false;
        }
    }
    return $ok;
}

/** L'utilisateur peut-il créer / modifier un rendez-vous de cette personne ? */
function agenda_peut_modifier(array $moi, int $personneId): bool
{
    return $moi['admin'] || $moi['id'] === $personneId;
}

/** Personnes pour lesquelles l'utilisateur peut écrire. */
function agenda_personnes_modifiables(array $moi): array
{
    return array_filter(agenda_personnes(), fn($p) => agenda_peut_modifier($moi, $p['id']));
}

/** Rendez-vous qui touchent la période [du, au] (dates Y-m-d incluses), triés. */
function agenda_rdv_periode(string $du, string $au, array $personnes = []): array
{
    $sql = 'SELECT r.*, c.name AS cree_par_nom, m.name AS modifie_par_nom
            FROM agenda_rdv r
            LEFT JOIN users c ON c.id = r.cree_par
            LEFT JOIN users m ON m.id = r.modifie_par
            WHERE r.debut < :fin AND r.fin >= :debut';
    $params = ['debut' => $du . ' 00:00:00', 'fin' => date('Y-m-d', strtotime($au . ' +1 day')) . ' 00:00:00'];
    if ($personnes) {
        $ids = array_map('intval', $personnes);
        $sql .= ' AND r.user_id IN (' . implode(',', $ids) . ')';
    }
    $sql .= ' ORDER BY r.journee DESC, r.debut, r.id';
    $st = get_db()->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

function agenda_rdv(int $id): ?array
{
    $st = get_db()->prepare('SELECT r.*, c.name AS cree_par_nom, m.name AS modifie_par_nom
                             FROM agenda_rdv r
                             LEFT JOIN users c ON c.id = r.cree_par
                             LEFT JOIN users m ON m.id = r.modifie_par
                             WHERE r.id = :id');
    $st->execute(['id' => $id]);
    return $st->fetch() ?: null;
}

/** Jours (Y-m-d) couverts par un rendez-vous. */
function agenda_jours_du_rdv(array $r): array
{
    $d = substr((string) $r['debut'], 0, 10);
    $f = substr((string) $r['fin'], 0, 10);
    // Un rendez-vous qui finit pile à minuit ne déborde pas sur le lendemain
    if ($f > $d && substr((string) $r['fin'], 11, 5) === '00:00' && !(int) $r['journee']) {
        $f = date('Y-m-d', strtotime($f . ' -1 day'));
    }
    $jours = [];
    for ($j = $d, $n = 0; $j <= $f && $n < 370; $j = date('Y-m-d', strtotime($j . ' +1 day')), $n++) {
        $jours[] = $j;
    }
    return $jours;
}

/**
 * Valide et enregistre un rendez-vous. Retourne [erreurs, id].
 * $f : personne, titre, date_debut, date_fin, heure_debut, heure_fin, journee, lieu, notes.
 */
function agenda_enregistrer(array $moi, array $f, ?int $id = null): array
{
    $erreurs = [];
    $personne = (int) ($f['personne'] ?? 0);
    $titre = trim((string) ($f['titre'] ?? ''));
    $journee = !empty($f['journee']);
    $dd = (string) ($f['date_debut'] ?? '');
    $df = trim((string) ($f['date_fin'] ?? '')) ?: $dd;
    $hd = (string) ($f['heure_debut'] ?? '');
    $hf = (string) ($f['heure_fin'] ?? '');
    $lieu = trim((string) ($f['lieu'] ?? ''));
    $notes = trim((string) ($f['notes'] ?? ''));

    if (!isset(agenda_personnes()[$personne])) {
        $erreurs[] = 'Choisissez à qui est ce rendez-vous.';
    } elseif (!agenda_peut_modifier($moi, $personne)) {
        $erreurs[] = 'Vous ne pouvez ajouter un rendez-vous que dans votre propre agenda.';
    }
    if ($titre === '') {
        $erreurs[] = 'Indiquez un titre.';
    }
    $valideDate = fn($s) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int) substr($s, 5, 2), (int) substr($s, 8, 2), (int) substr($s, 0, 4));
    $valideHeure = fn($s) => (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s);
    if (!$valideDate($dd)) {
        $erreurs[] = 'Indiquez une date valide.';
    }
    if (!$valideDate($df)) {
        $erreurs[] = 'La date de fin n\'est pas valide.';
    }
    if ($journee) {
        $debut = $dd . ' 00:00:00';
        $fin = $df . ' 23:59:00';
    } else {
        if (!$valideHeure($hd)) {
            $erreurs[] = 'Indiquez l\'heure de début (ou cochez « Journée entière »).';
        }
        if ($hf === '' && $valideHeure($hd)) {
            $hf = date('H:i', strtotime('2000-01-01 ' . $hd . ' +1 hour'));
            if ($hf < $hd) {
                $hf = '23:59';
            }
        } elseif (!$valideHeure($hf)) {
            $erreurs[] = 'L\'heure de fin n\'est pas valide.';
        }
        $debut = $dd . ' ' . $hd . ':00';
        $fin = $df . ' ' . $hf . ':00';
    }
    if (!$erreurs && $fin < $debut) {
        $erreurs[] = 'La fin est avant le début.';
    }
    if (mb_strlen($titre) > 150) {
        $erreurs[] = 'Titre trop long (150 caractères maximum).';
    }
    if (mb_strlen($lieu) > 190) {
        $erreurs[] = 'Lieu trop long (190 caractères maximum).';
    }

    if ($id !== null) {
        $ancien = agenda_rdv($id);
        if (!$ancien) {
            $erreurs[] = 'Ce rendez-vous n\'existe plus.';
        } elseif (!agenda_peut_modifier($moi, (int) $ancien['user_id'])) {
            $erreurs[] = 'Ce rendez-vous ne peut être modifié que par la personne concernée.';
        }
    }
    if ($erreurs) {
        return [$erreurs, null];
    }

    $p = [
        'user_id' => $personne, 'titre' => $titre, 'debut' => $debut, 'fin' => $fin,
        'journee' => $journee ? 1 : 0, 'lieu' => $lieu !== '' ? $lieu : null,
        'notes' => $notes !== '' ? $notes : null, 'moi' => $moi['id'],
    ];
    $db = get_db();
    if ($id === null) {
        $st = $db->prepare('INSERT INTO agenda_rdv (user_id, titre, debut, fin, journee, lieu, notes, cree_par, modifie_par)
                            VALUES (:user_id, :titre, :debut, :fin, :journee, :lieu, :notes, :moi, :moi2)');
        $st->execute($p + ['moi2' => $moi['id']]);
        return [[], (int) $db->lastInsertId()];
    }
    $p['id'] = $id;
    $st = $db->prepare('UPDATE agenda_rdv SET user_id = :user_id, titre = :titre, debut = :debut, fin = :fin, journee = :journee,
                        lieu = :lieu, notes = :notes, modifie_par = :moi WHERE id = :id');
    $st->execute($p);
    return [[], $id];
}

/** Supprime un rendez-vous si l'utilisateur en a le droit. */
function agenda_supprimer(array $moi, int $id): bool
{
    $r = agenda_rdv($id);
    if (!$r || !agenda_peut_modifier($moi, (int) $r['user_id'])) {
        return false;
    }
    get_db()->prepare('DELETE FROM agenda_rdv WHERE id = :id')->execute(['id' => $id]);
    return true;
}

/** « 9 h 30 » / « 14 h ». */
function agenda_heure(string $datetime): string
{
    $h = (int) substr($datetime, 11, 2);
    $m = substr($datetime, 14, 2);
    return $h . ' h' . ($m !== '00' ? ' ' . $m : '');
}

/** Libellé horaire d'un rendez-vous vu depuis le jour $jour. */
function agenda_horaire(array $r, ?string $jour = null): string
{
    if ((int) $r['journee']) {
        return 'Journée';
    }
    $d = substr((string) $r['debut'], 0, 10);
    $f = substr((string) $r['fin'], 0, 10);
    if ($jour === null || ($d === $jour && $f === $jour)) {
        return agenda_heure((string) $r['debut']) . ' – ' . agenda_heure((string) $r['fin']);
    }
    if ($d === $jour) {
        return 'Dès ' . agenda_heure((string) $r['debut']);
    }
    if ($f === $jour) {
        return 'Jusqu\'à ' . agenda_heure((string) $r['fin']);
    }
    return 'Journée';
}

const AGENDA_JOURS = ['lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.', 'dim.'];
const AGENDA_JOURS_LONGS = ['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];
const AGENDA_MOIS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

/** « lundi 7 décembre » (+ année si $annee). */
function agenda_date_longue(string $jour, bool $annee = false): string
{
    $t = strtotime($jour);
    return AGENDA_JOURS_LONGS[(int) date('N', $t) - 1] . ' ' . (int) date('j', $t) . ' ' . AGENDA_MOIS[(int) date('n', $t) - 1]
         . ($annee ? ' ' . date('Y', $t) : '');
}
