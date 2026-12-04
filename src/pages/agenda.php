<?php
/**
 * Agenda partagé de Laetitia et Arnaud (et du compte admin de Kader).
 * Vues : semaine (par défaut), mois, liste des prochains rendez-vous.
 * Ajout / modification dans une fenêtre (modale) ouverte par ?nouveau=AAAA-MM-JJ ou ?modifier=ID.
 */
require_once __DIR__ . '/../inc/access.php';
require_once __DIR__ . '/../inc/double_auth.php';
require_once __DIR__ . '/../inc/agenda.php';
require_once __DIR__ . '/../inc/ui.php';
require_login();

$moi = agenda_utilisateur();
if ($moi === null) {
    http_response_code(403);
    $pageTitle = 'Agenda';
    require __DIR__ . '/../inc/layout_header.php';
    echo page_header('Agenda', '', '', 'Accès réservé');
    echo '<div class="alert alert-secondary">Cette page est réservée.</div>';
    require __DIR__ . '/../inc/layout_footer.php';
    exit;
}

$personnes = agenda_personnes();
$migrationOk = agenda_disponible();

// ---- Paramètres d'affichage ------------------------------------------------
$vue = in_array($_GET['vue'] ?? '', ['semaine', 'mois', 'liste'], true) ? $_GET['vue'] : 'semaine';
$ancre = (string) ($_GET['date'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ancre) || !strtotime($ancre)) {
    $ancre = date('Y-m-d');
}
$qui = [];
if (isset($_GET['qui']) && is_string($_GET['qui'])) {
    $qui = array_values(array_intersect(array_map('intval', explode(',', $_GET['qui'])), array_keys($personnes)));
}
$filtre = $qui ?: array_keys($personnes);

/** Lien vers l'agenda en gardant la vue, la date et le filtre courants. */
function lien_agenda(array $changer = []): string
{
    global $vue, $ancre, $qui;
    $p = ['vue' => $vue, 'date' => $ancre, 'qui' => $qui ? implode(',', $qui) : null];
    foreach ($changer as $k => $v) {
        $p[$k] = $v;
    }
    $p = array_filter($p, fn($v) => $v !== null && $v !== '');
    if (($p['vue'] ?? '') === 'semaine') {
        unset($p['vue']);
    }
    if (($p['date'] ?? '') === date('Y-m-d')) {
        unset($p['date']);
    }
    return '/pages/agenda.php' . ($p ? '?' . http_build_query($p) : '');
}

// ---- Enregistrement --------------------------------------------------------
$erreurs = [];
$form = null;          // valeurs du formulaire à réafficher (modale ouverte)
$formId = null;        // id du rendez-vous modifié
$lectureSeule = null;  // rendez-vous affiché sans droit de modification

if ($migrationOk && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $id = (int) ($_POST['id'] ?? 0) ?: null;
    if (!csrf_valide()) {
        $erreurs[] = 'Le formulaire a expiré, rechargez la page.';
        $form = $_POST;
        $formId = $id;
    } elseif ($action === 'supprimer' && $id) {
        $ok = agenda_supprimer($moi, $id);
        header('Location: ' . lien_agenda(['ok' => $ok ? 'supprime' : 'refuse']));
        exit;
    } elseif ($action === 'enregistrer') {
        [$erreurs, $nouvelId] = agenda_enregistrer($moi, $_POST, $id);
        if (!$erreurs) {
            $dateRdv = (string) $_POST['date_debut'];
            header('Location: ' . lien_agenda(['date' => $dateRdv, 'ok' => $id ? 'modifie' : 'ajoute']));
            exit;
        }
        $form = $_POST;
        $formId = $id;
    }
}

if ($migrationOk && $form === null) {
    if (isset($_GET['modifier'])) {
        $r = agenda_rdv((int) $_GET['modifier']);
        if ($r && agenda_peut_modifier($moi, (int) $r['user_id'])) {
            $formId = (int) $r['id'];
            $form = [
                'personne' => $r['user_id'], 'titre' => $r['titre'], 'journee' => (int) $r['journee'] ? '1' : '',
                'date_debut' => substr($r['debut'], 0, 10), 'date_fin' => substr($r['fin'], 0, 10),
                'heure_debut' => (int) $r['journee'] ? '' : substr($r['debut'], 11, 5),
                'heure_fin' => (int) $r['journee'] ? '' : substr($r['fin'], 11, 5),
                'lieu' => $r['lieu'], 'notes' => $r['notes'],
                '_cree' => $r['cree_par_nom'], '_modifie' => $r['modifie_par_nom'], '_maj' => $r['updated_at'],
            ];
        } elseif ($r) {
            $lectureSeule = $r;
        }
    } elseif (isset($_GET['nouveau'])) {
        $d = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $_GET['nouveau']) ? (string) $_GET['nouveau'] : $ancre;
        $form = ['personne' => $moi['admin'] ? '' : $moi['id'], 'titre' => '', 'journee' => '', 'date_debut' => $d, 'date_fin' => '',
                 'heure_debut' => '09:00', 'heure_fin' => '10:00', 'lieu' => '', 'notes' => ''];
        if ($moi['admin'] && isset($personnes[(int) ($_GET['pour'] ?? 0)])) {
            $form['personne'] = (int) $_GET['pour'];
        }
        // Lien pré-rempli (ex. préparé par Claude à partir d'un e-mail) : rien n'est
        // enregistré tant que la personne n'a pas cliqué sur « Enregistrer ».
        $texte = fn($k, $max) => isset($_GET[$k]) && is_string($_GET[$k]) ? mb_substr(trim($_GET[$k]), 0, $max) : null;
        $heure = fn($k) => isset($_GET[$k]) && is_string($_GET[$k]) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $_GET[$k]) ? $_GET[$k] : null;
        foreach (['titre' => 150, 'lieu' => 190, 'notes' => 4000] as $k => $max) {
            if (($v = $texte($k, $max)) !== null) {
                $form[$k] = $v;
            }
        }
        if (($v = $heure('debut')) !== null) {
            $form['heure_debut'] = $v;
            $form['heure_fin'] = $heure('fin') ?? date('H:i', strtotime('2000-01-01 ' . $v . ' +1 hour'));
        }
        if (isset($_GET['jusquau']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $_GET['jusquau'])) {
            $form['date_fin'] = (string) $_GET['jusquau'];
        }
        if (!empty($_GET['journee'])) {
            $form['journee'] = '1';
        }
    }
}

// ---- Période affichée ------------------------------------------------------
$t = strtotime($ancre);
if ($vue === 'semaine') {
    $du = date('Y-m-d', strtotime('monday this week', $t));
    $au = date('Y-m-d', strtotime($du . ' +6 days'));
    $prec = date('Y-m-d', strtotime($du . ' -7 days'));
    $suiv = date('Y-m-d', strtotime($du . ' +7 days'));
    $tDu = strtotime($du);
    $tAu = strtotime($au);
    $titrePeriode = date('n', $tDu) === date('n', $tAu)
        ? (int) date('j', $tDu) . ' – ' . (int) date('j', $tAu) . ' ' . AGENDA_MOIS[(int) date('n', $tAu) - 1] . ' ' . date('Y', $tAu)
        : (int) date('j', $tDu) . ' ' . AGENDA_MOIS[(int) date('n', $tDu) - 1] . ' – ' . (int) date('j', $tAu) . ' ' . AGENDA_MOIS[(int) date('n', $tAu) - 1] . ' ' . date('Y', $tAu);
} elseif ($vue === 'mois') {
    $premier = date('Y-m-01', $t);
    $du = date('Y-m-d', strtotime('monday this week', strtotime($premier)));
    $dernier = date('Y-m-t', $t);
    $au = date('Y-m-d', strtotime('sunday this week', strtotime($dernier)));
    $prec = date('Y-m-d', strtotime($premier . ' -1 month'));
    $suiv = date('Y-m-d', strtotime($premier . ' +1 month'));
    $titrePeriode = ucfirst(AGENDA_MOIS[(int) date('n', $t) - 1]) . ' ' . date('Y', $t);
} else {
    $du = date('Y-m-d');
    $au = date('Y-m-d', strtotime('+60 days'));
    $prec = $suiv = null;
    $titrePeriode = 'Les 60 prochains jours';
}

$parJour = [];
if ($migrationOk) {
    foreach (agenda_rdv_periode($du, $au, $filtre) as $r) {
        foreach (agenda_jours_du_rdv($r) as $j) {
            if ($j >= $du && $j <= $au) {
                $parJour[$j][] = $r;
            }
        }
    }
}
$aujourdhui = date('Y-m-d');

/** Pastille d'un rendez-vous (cliquable). */
function rdv_carte(array $r, string $jour, array $personnes, bool $compact = false): string
{
    global $moi;
    $p = $personnes[(int) $r['user_id']] ?? null;
    $couleur = $p['couleur'] ?? '#6B7280';
    $titreBulle = $r['titre'] . ' · ' . agenda_horaire($r, $jour) . ($p ? ' · ' . $p['prenom'] : '') . ($r['lieu'] ? ' · ' . $r['lieu'] : '');
    $html = '<a class="agenda-rdv' . ($compact ? ' agenda-rdv-compact' : '') . '" style="--p:' . h($couleur) . '" href="' . h(lien_agenda(['modifier' => $r['id']])) . '" title="' . h($titreBulle) . '">';
    if ($compact) {
        $html .= '<span class="agenda-rdv-point"></span><span class="agenda-rdv-texte">'
               . ((int) $r['journee'] ? '' : '<span class="agenda-rdv-h">' . h(agenda_heure((string) $r['debut'])) . '</span> ')
               . h($r['titre']) . '</span>';
    } else {
        $html .= '<span class="agenda-rdv-h">' . h(agenda_horaire($r, $jour)) . '</span>'
               . '<span class="agenda-rdv-titre">' . h($r['titre']) . '</span>'
               . ($r['lieu'] ? '<span class="agenda-rdv-lieu">' . h($r['lieu']) . '</span>' : '')
               . ($p ? '<span class="agenda-rdv-qui">' . h($p['prenom']) . '</span>' : '');
    }
    return $html . '</a>';
}

$pageTitle = 'Agenda';
require __DIR__ . '/../inc/layout_header.php';

$noms = array_map(fn($p) => $p['prenom'], array_filter($personnes, fn($p) => !$p['admin']));
?>

<?= page_header(
    'Agenda partagé',
    'Chacun remplit son agenda et voit ce que les autres ont de prévu.',
    $migrationOk ? '<a class="btn btn-sm btn-dark d-inline-flex align-items-center gap-1" href="' . h(lien_agenda(['nouveau' => $vue === 'liste' ? $aujourdhui : ($ancre >= $du && $ancre <= $au ? $ancre : $du)])) . '">' . icon('plus', 15) . ' Nouveau rendez-vous</a>' : ''
) ?>

<?php if (!$migrationOk): ?>
  <div class="alert alert-warning">L'agenda n'est pas encore activé : la migration <code>031_agenda.sql</code> est à passer dans phpMyAdmin.</div>
<?php else: ?>

<?php $ok = $_GET['ok'] ?? ''; ?>
<?php if ($ok === 'ajoute'): ?><div class="alert alert-success">Rendez-vous ajouté.</div><?php endif; ?>
<?php if ($ok === 'modifie'): ?><div class="alert alert-success">Rendez-vous modifié.</div><?php endif; ?>
<?php if ($ok === 'supprime'): ?><div class="alert alert-success">Rendez-vous supprimé.</div><?php endif; ?>
<?php if ($ok === 'refuse'): ?><div class="alert alert-danger">Ce rendez-vous ne peut être supprimé que par la personne concernée.</div><?php endif; ?>

<div class="card agenda">
  <div class="card-header agenda-barre">
    <div class="agenda-nav">
      <?php if ($prec): ?>
        <a class="btn btn-sm btn-outline-secondary" href="<?= h(lien_agenda(['date' => $prec])) ?>" aria-label="Période précédente">‹</a>
        <a class="btn btn-sm btn-outline-secondary" href="<?= h(lien_agenda(['date' => $aujourdhui])) ?>">Aujourd'hui</a>
        <a class="btn btn-sm btn-outline-secondary" href="<?= h(lien_agenda(['date' => $suiv])) ?>" aria-label="Période suivante">›</a>
      <?php endif; ?>
      <strong class="agenda-periode"><?= h($titrePeriode) ?></strong>
    </div>

    <div class="agenda-personnes" aria-label="Personnes affichées">
      <?php foreach ($personnes as $pid => $p):
          $actif = in_array($pid, $filtre, true);
          // Cliquer sur une personne : l'afficher seule ; recliquer : tout le monde
          $cible = ($qui === [$pid]) ? null : (string) $pid;
      ?>
        <a class="agenda-personne <?= $actif ? 'on' : '' ?>" style="--p:<?= h($p['couleur']) ?>" href="<?= h(lien_agenda(['qui' => $cible])) ?>"
           title="<?= $qui === [$pid] ? 'Afficher tout le monde' : 'Afficher seulement ' . h($p['prenom']) ?>">
          <span class="agenda-rdv-point"></span><?= h($p['prenom']) ?>
        </a>
      <?php endforeach; ?>
    </div>

    <div class="btn-group btn-group-sm agenda-vues" role="group" aria-label="Affichage">
      <?php foreach (['semaine' => 'Semaine', 'mois' => 'Mois', 'liste' => 'À venir'] as $v => $lib): ?>
        <a class="btn <?= $vue === $v ? 'btn-dark' : 'btn-outline-secondary' ?>" href="<?= h(lien_agenda(['vue' => $v])) ?>"><?= $lib ?></a>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="card-body p-0">
  <?php if ($vue === 'semaine'): ?>
    <div class="agenda-semaine">
      <?php for ($i = 0; $i < 7; $i++):
          $j = date('Y-m-d', strtotime($du . " +$i days"));
          $tj = strtotime($j);
          $rdvs = $parJour[$j] ?? [];
      ?>
        <div class="agenda-jour <?= $j === $aujourdhui ? 'aujourdhui' : '' ?> <?= $i >= 5 ? 'weekend' : '' ?> <?= $rdvs ? '' : 'vide' ?>">
          <div class="agenda-jour-tete">
            <span><span class="agenda-jour-nom"><?= AGENDA_JOURS[$i] ?></span> <span class="agenda-jour-num"><?= (int) date('j', $tj) ?></span></span>
            <a class="agenda-ajout" href="<?= h(lien_agenda(['nouveau' => $j])) ?>" title="Ajouter un rendez-vous le <?= h(agenda_date_longue($j)) ?>" aria-label="Ajouter un rendez-vous"><?= icon('plus', 14) ?></a>
          </div>
          <div class="agenda-jour-corps">
            <?php foreach ($rdvs as $r): ?>
              <?= rdv_carte($r, $j, $personnes) ?>
            <?php endforeach; ?>
            <?php if (!$rdvs): ?><span class="agenda-rien">—</span><?php endif; ?>
          </div>
        </div>
      <?php endfor; ?>
    </div>

  <?php elseif ($vue === 'mois'): ?>
    <div class="agenda-mois">
      <?php foreach (AGENDA_JOURS as $jn): ?><div class="agenda-mois-entete"><?= $jn ?></div><?php endforeach; ?>
      <?php for ($j = $du; $j <= $au; $j = date('Y-m-d', strtotime($j . ' +1 day'))):
          $rdvs = $parJour[$j] ?? [];
          $horsMois = substr($j, 0, 7) !== substr($ancre, 0, 7);
      ?>
        <div class="agenda-case <?= $horsMois ? 'hors' : '' ?> <?= $j === $aujourdhui ? 'aujourdhui' : '' ?>">
          <a class="agenda-case-num" href="<?= h(lien_agenda(['vue' => 'semaine', 'date' => $j])) ?>" title="Voir la semaine"><?= (int) substr($j, 8, 2) ?></a>
          <?php foreach (array_slice($rdvs, 0, 3) as $r): ?>
            <?= rdv_carte($r, $j, $personnes, true) ?>
          <?php endforeach; ?>
          <?php if (count($rdvs) > 3): ?>
            <a class="agenda-plus" href="<?= h(lien_agenda(['vue' => 'semaine', 'date' => $j])) ?>">+ <?= count($rdvs) - 3 ?> autre<?= count($rdvs) > 4 ? 's' : '' ?></a>
          <?php endif; ?>
        </div>
      <?php endfor; ?>
    </div>

  <?php else: ?>
    <?php if (!$parJour): ?>
      <div class="empty-state p-4">Rien de prévu dans les 60 prochains jours.</div>
    <?php else: ?>
      <div class="agenda-liste">
        <?php ksort($parJour); foreach ($parJour as $j => $rdvs): ?>
          <div class="agenda-liste-jour <?= $j === $aujourdhui ? 'aujourdhui' : '' ?>">
            <div class="agenda-liste-date"><?= h(ucfirst(agenda_date_longue($j))) ?><?= $j === $aujourdhui ? ' · aujourd\'hui' : '' ?></div>
            <div class="agenda-liste-rdv">
              <?php foreach ($rdvs as $r): ?><?= rdv_carte($r, $j, $personnes) ?><?php endforeach; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  <?php endif; ?>
  </div>
</div>

<?php if ($form !== null):
    $modifiables = agenda_personnes_modifiables($moi);
    $journee = !empty($form['journee']);
?>
<div class="modal fade" id="agendaModal" tabindex="-1" aria-labelledby="agendaModalTitre" aria-hidden="true">
  <div class="modal-dialog modal-dialog-scrollable">
    <form method="post" class="modal-content" action="<?= h(lien_agenda()) ?>">
      <?= csrf_champ() ?>
      <input type="hidden" name="action" value="enregistrer">
      <?php if ($formId): ?><input type="hidden" name="id" value="<?= (int) $formId ?>"><?php endif; ?>
      <div class="modal-header">
        <h2 class="modal-title fs-5" id="agendaModalTitre"><?= $formId ? 'Modifier le rendez-vous' : 'Nouveau rendez-vous' ?></h2>
        <a class="btn-close" href="<?= h(lien_agenda()) ?>" aria-label="Fermer"></a>
      </div>
      <div class="modal-body d-grid gap-3">
        <?php foreach ($erreurs as $e): ?><div class="alert alert-danger mb-0"><?= h($e) ?></div><?php endforeach; ?>

        <div>
          <label class="form-label">Agenda de</label>
          <?php if (count($modifiables) > 1): ?>
            <select name="personne" class="form-select" required>
              <option value="">Choisir…</option>
              <?php foreach ($modifiables as $p): ?>
                <option value="<?= $p['id'] ?>" <?= (int) ($form['personne'] ?? 0) === $p['id'] ? 'selected' : '' ?>><?= h($p['prenom']) ?></option>
              <?php endforeach; ?>
            </select>
          <?php else: $seul = reset($modifiables); ?>
            <input type="hidden" name="personne" value="<?= (int) $seul['id'] ?>">
            <div class="form-control-plaintext py-0"><span class="agenda-personne on" style="--p:<?= h($seul['couleur']) ?>"><span class="agenda-rdv-point"></span><?= h($seul['prenom']) ?></span></div>
          <?php endif; ?>
        </div>

        <div>
          <label class="form-label" for="agTitre">Titre</label>
          <input id="agTitre" name="titre" class="form-control" maxlength="150" required value="<?= h((string) ($form['titre'] ?? '')) ?>" placeholder="Ex. Visite appartement rue Thiers">
        </div>

        <div class="form-check">
          <input class="form-check-input" type="checkbox" name="journee" value="1" id="agJournee" <?= $journee ? 'checked' : '' ?>>
          <label class="form-check-label" for="agJournee">Journée entière</label>
        </div>

        <div class="row g-2">
          <div class="col-7">
            <label class="form-label" for="agDate">Date</label>
            <input id="agDate" type="date" name="date_debut" class="form-control" required value="<?= h((string) ($form['date_debut'] ?? '')) ?>">
          </div>
          <div class="col-5" data-heures>
            <label class="form-label" for="agHd">Début</label>
            <input id="agHd" type="time" name="heure_debut" class="form-control" step="300" value="<?= h((string) ($form['heure_debut'] ?? '')) ?>">
          </div>
          <div class="col-7">
            <label class="form-label" for="agDateFin">Jusqu'au <span class="text-muted small">(si plusieurs jours)</span></label>
            <input id="agDateFin" type="date" name="date_fin" class="form-control" value="<?= h(($form['date_fin'] ?? '') !== ($form['date_debut'] ?? '') ? (string) ($form['date_fin'] ?? '') : '') ?>">
          </div>
          <div class="col-5" data-heures>
            <label class="form-label" for="agHf">Fin</label>
            <input id="agHf" type="time" name="heure_fin" class="form-control" step="300" value="<?= h((string) ($form['heure_fin'] ?? '')) ?>">
          </div>
        </div>

        <div>
          <label class="form-label" for="agLieu">Lieu <span class="text-muted small">(facultatif)</span></label>
          <input id="agLieu" name="lieu" class="form-control" maxlength="190" value="<?= h((string) ($form['lieu'] ?? '')) ?>">
        </div>
        <div>
          <label class="form-label" for="agNotes">Notes <span class="text-muted small">(facultatif)</span></label>
          <textarea id="agNotes" name="notes" class="form-control" rows="3"><?= h((string) ($form['notes'] ?? '')) ?></textarea>
        </div>
        <?php if (!empty($form['_cree'])): ?>
          <div class="text-muted small">Ajouté par <?= h($form['_cree']) ?><?php if (!empty($form['_modifie']) && $form['_modifie'] !== $form['_cree']): ?>, modifié par <?= h($form['_modifie']) ?><?php endif; ?>.</div>
        <?php endif; ?>
      </div>
      <div class="modal-footer justify-content-between">
        <?php if ($formId): ?>
          <button type="submit" class="btn btn-outline-danger" form="agendaSuppr">Supprimer</button>
        <?php else: ?><span></span><?php endif; ?>
        <div class="d-flex gap-2">
          <a class="btn btn-outline-secondary" href="<?= h(lien_agenda()) ?>">Annuler</a>
          <button type="submit" class="btn btn-dark">Enregistrer</button>
        </div>
      </div>
    </form>
    <?php if ($formId): ?>
      <form method="post" id="agendaSuppr" action="<?= h(lien_agenda()) ?>" onsubmit="return confirm('Supprimer ce rendez-vous ?')">
        <?= csrf_champ() ?>
        <input type="hidden" name="action" value="supprimer">
        <input type="hidden" name="id" value="<?= (int) $formId ?>">
      </form>
    <?php endif; ?>
  </div>
</div>
<?php elseif ($lectureSeule !== null):
    $r = $lectureSeule;
    $p = $personnes[(int) $r['user_id']] ?? null;
    $d = substr($r['debut'], 0, 10);
    $f = substr($r['fin'], 0, 10);
?>
<div class="modal fade" id="agendaModal" tabindex="-1" aria-labelledby="agendaModalTitre" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header">
        <h2 class="modal-title fs-5" id="agendaModalTitre"><?= h($r['titre']) ?></h2>
        <a class="btn-close" href="<?= h(lien_agenda()) ?>" aria-label="Fermer"></a>
      </div>
      <div class="modal-body d-grid gap-2">
        <?php if ($p): ?><div><span class="agenda-personne on" style="--p:<?= h($p['couleur']) ?>"><span class="agenda-rdv-point"></span><?= h($p['prenom']) ?></span></div><?php endif; ?>
        <div><?= icon('calendar', 15) ?> <?= h(ucfirst(agenda_date_longue($d, true))) ?><?= $f !== $d ? ' → ' . h(agenda_date_longue($f, true)) : '' ?></div>
        <div><?= icon('clock', 15) ?> <?= h(agenda_horaire($r, $f === $d ? $d : null)) ?></div>
        <?php if ($r['lieu']): ?><div><?= icon('home', 15) ?> <?= h($r['lieu']) ?></div><?php endif; ?>
        <?php if ($r['notes']): ?><div class="agenda-notes"><?= nl2br(h($r['notes'])) ?></div><?php endif; ?>
        <div class="text-muted small mt-2">Ce rendez-vous ne peut être modifié que par <?= h($p['prenom'] ?? 'la personne concernée') ?>.</div>
      </div>
      <div class="modal-footer">
        <a class="btn btn-outline-secondary" href="<?= h(lien_agenda()) ?>">Fermer</a>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if ($form !== null || $lectureSeule !== null): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
  var el = document.getElementById('agendaModal');
  var modal = new bootstrap.Modal(el);
  modal.show();
  // Fermer la fenêtre : on revient à l'agenda sans ?modifier / ?nouveau
  el.addEventListener('hidden.bs.modal', function () { window.location.href = <?= json_encode(lien_agenda()) ?>; });
  var journee = document.getElementById('agJournee');
  if (journee) {
    var maj = function () {
      document.querySelectorAll('[data-heures]').forEach(function (b) { b.style.visibility = journee.checked ? 'hidden' : ''; });
    };
    journee.addEventListener('change', maj);
    maj();
  }
});
</script>
<?php endif; ?>

<?php endif; ?>

<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
