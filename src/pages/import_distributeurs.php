<?php
require_once __DIR__ . '/../inc/access.php';
require_once __DIR__ . '/../inc/double_auth.php';
require_once __DIR__ . '/../inc/projects.php';
require_once __DIR__ . '/../inc/distributeurs_import.php';
require_once __DIR__ . '/../inc/ui.php';
require_login();

/**
 * Import des exports Excel MyPizzaDoor (Ventes générales CA / Produits, Ventes détaillées)
 * pour une société de distributeurs. Étape 1 : dépôt d'un ou plusieurs fichiers et aperçu.
 * Étape 2 : confirmation. Une période déjà importée est simplement mise à jour.
 */

$id = (int) ($_GET['id'] ?? 0);
$project = get_project($id);
if (!$project) {
    http_response_code(404);
    echo "Projet introuvable.";
    exit;
}
require_project_access($id, 'dashboard');
require_project_edit($id);

$cleSession = 'import_distributeurs_' . $id;
$erreurs = [];
$apercus = $_SESSION[$cleSession] ?? [];

// Limites d'envoi du serveur : un envoi plus lourd que post_max_size arrive vide (ni fichier ni jeton)
$octets = function (string $v): int {
    $n = (int) $v;
    $u = strtolower(substr(trim($v), -1));
    return $u === 'g' ? $n << 30 : ($u === 'm' ? $n << 20 : ($u === 'k' ? $n << 10 : $n));
};
$limiteFichier = min($octets((string) ini_get('upload_max_filesize')), $octets((string) ini_get('post_max_size')));
$limiteEnvoi = $octets((string) ini_get('post_max_size'));
$tropLourd = $_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST)
    && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $limiteEnvoi;
$mo = fn(int $o) => number_format($o / 1048576, 0, ',', ' ') . ' Mo';

if (!distributeurs_disponibles()) {
    $erreurs[] = "La migration 029 (database/029_distributeurs.sql) doit être passée avant le premier import.";
} elseif ($tropLourd) {
    $erreurs[] = "Envoi trop lourd pour le serveur (" . $mo((int) $_SERVER['CONTENT_LENGTH'])
        . " envoyés, " . $mo($limiteEnvoi) . " au maximum). Envoyez les fichiers un par un.";
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!csrf_valide()) {
        $erreurs[] = "La page a expiré, recommencez.";
    } elseif ($action === 'analyser') {
        $apercus = [];
        unset($_SESSION[$cleSession]);
        $f = $_FILES['fichiers'] ?? null;
        $n = $f ? count((array) $f['name']) : 0;
        for ($i = 0; $i < $n; $i++) {
            $nom = basename(is_array($f['name']) ? $f['name'][$i] : $f['name']);
            $err = is_array($f['error']) ? $f['error'][$i] : $f['error'];
            $tmp = is_array($f['tmp_name']) ? $f['tmp_name'][$i] : $f['tmp_name'];
            if ($err === UPLOAD_ERR_NO_FILE) continue;
            if ($err !== UPLOAD_ERR_OK) {
                $erreurs[] = "$nom : " . (in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                    ? "fichier trop lourd pour le serveur (" . $mo($limiteFichier) . " au maximum)." : "envoi interrompu.");
                continue;
            }
            if (strtolower(pathinfo($nom, PATHINFO_EXTENSION)) !== 'xlsx') {
                $erreurs[] = "$nom : le fichier doit être au format .xlsx.";
                continue;
            }
            try {
                $res = mpd_parser_export(xlsxRows(file_get_contents($tmp)));
                foreach ($res['erreurs'] as $e) $erreurs[] = "$nom : $e";
                if (!$res['erreurs']) {
                    $res['fichier'] = $nom;
                    $apercus[] = $res;
                }
            } catch (Throwable $e) {
                $erreurs[] = "$nom : lecture impossible (" . $e->getMessage() . ")";
            }
        }
        if (!$apercus && !$erreurs) {
            $erreurs[] = "Choisissez au moins un fichier téléchargé sur MyPizzaDoor.";
        }
        // Le chiffre d'affaires d'abord : les produits et les ventes complètent les mêmes journées
        $ordre = ['ca' => 0, 'produits' => 1, 'ventes' => 2];
        usort($apercus, fn($a, $b) => $ordre[$a['type']] <=> $ordre[$b['type']]);
        $_SESSION[$cleSession] = $apercus;
    } elseif ($action === 'confirmer' && $apercus) {
        $bilan = [];
        try {
            foreach ($apercus as $a) {
                $bilan[] = ['fichier' => $a['fichier'], 'type' => $a['type']]
                         + mpd_importer_export($id, $a, !empty($_POST['remplacer_manuel']));
            }
        } catch (Throwable $e) {
            $erreurs[] = "Import interrompu : " . $e->getMessage();
        }
        unset($_SESSION[$cleSession]);
        if (!$erreurs) {
            $_SESSION[$cleSession . '_ok'] = $bilan;
            header("Location: /pages/import_distributeurs.php?id={$id}&ok=1");
            exit;
        }
        $apercus = [];
    } elseif ($action === 'annuler') {
        unset($_SESSION[$cleSession]);
        $apercus = [];
    }
}

$resultat = isset($_GET['ok']) ? ($_SESSION[$cleSession . '_ok'] ?? null) : null;
unset($_SESSION[$cleSession . '_ok']);

// Machines déjà connues de la société, pour signaler les nouvelles
$connues = distributeurs_disponibles()
    ? array_map('mb_strtolower', array_column(distributeurs_machines($id), 'nom')) : [];

$pageTitle = $project['name'] . ' — Import MyPizzaDoor';
require __DIR__ . '/../inc/layout_header.php';
?>

<?= company_header($project, 'analyse',
      '<a href="/pages/analyse_distributeurs.php?id=' . $id . '" class="btn btn-sm btn-outline-dark">Ventes des distributeurs</a>') ?>

<h5 class="text-muted mb-3">Import des exports MyPizzaDoor</h5>

<?php foreach ($erreurs as $e): ?><div class="alert alert-danger"><?= h($e) ?></div><?php endforeach; ?>

<?php if ($resultat): ?>
  <div class="alert alert-success">
    <strong>Import terminé.</strong>
    <ul class="mb-1">
      <?php foreach ($resultat as $r): ?>
        <li><?= h($r['fichier']) ?> (<?= h(MPD_TYPES_EXPORT[$r['type']]) ?>) :
            <?= (int) $r['lignes'] ?> lignes, <?= (int) $r['jours'] ?> journées</li>
      <?php endforeach; ?>
    </ul>
    <?php $cons = array_unique(array_merge(...array_column($resultat, 'conservees')));
    if ($cons): ?>
      <?= count($cons) ?> journées saisies à la main ont été conservées au tableau de bord.
    <?php endif; ?>
    <a href="/pages/analyse_distributeurs.php?id=<?= $id ?>&periode=30j">Voir les ventes des distributeurs →</a>
  </div>
<?php endif; ?>

<?php if (!$apercus): ?>
  <div class="card mb-4">
    <div class="card-body">
      <form method="post" enctype="multipart/form-data">
        <?= csrf_champ() ?>
        <input type="hidden" name="action" value="analyser">
        <label class="form-label">Fichiers Excel téléchargés sur MyPizzaDoor</label>
        <input type="file" name="fichiers[]" accept=".xlsx" class="form-control mb-2" multiple required>
        <div class="form-text mb-3">
          Sur <a href="https://prod.mypizzadoor-pro.com" target="_blank" rel="noopener">prod.mypizzadoor-pro.com</a> :
          <strong>Ventes → Ventes générales</strong>, choisir la période, cocher « Détail par distributeur »,
          puis « Télécharger » une fois avec <em>Afficher : Chiffre d'affaires</em> et une fois avec
          <em>Afficher : Produits</em>. En option, l'export de <strong>Ventes détaillées</strong> ajoute
          les heures de vente et le ticket moyen.<br>
          Vous pouvez déposer plusieurs fichiers à la fois, et plusieurs comptes MyPizzaDoor dans la même
          société. Une période déjà importée est mise à jour.
          Taille maximale : <?= $mo($limiteFichier) ?> par fichier, <?= $mo($limiteEnvoi) ?> par envoi.
        </div>
        <button type="submit" class="btn btn-dark">Analyser</button>
      </form>
    </div>
  </div>
<?php else: ?>
  <div class="card border-dark mb-4">
    <div class="card-header bg-dark text-white">Vérification avant enregistrement</div>
    <div class="card-body">
      <?php foreach ($apercus as $a):
        $nouvelles = array_filter($a['machines'], fn($m) => !in_array(mb_strtolower($m), $connues, true)); ?>
        <h6 class="mt-2"><?= h($a['fichier']) ?> <span class="badge text-bg-secondary"><?= h(MPD_TYPES_EXPORT[$a['type']]) ?></span></h6>
        <table class="table table-sm mb-3">
          <tr><td class="text-muted" style="width:40%">Période</td>
              <td>du <?= date('d/m/Y', strtotime($a['du'])) ?> au <?= date('d/m/Y', strtotime($a['au'])) ?></td></tr>
          <tr><td class="text-muted">Distributeurs</td>
              <td><?= count($a['machines']) ?>
                <?php if ($nouvelles): ?>
                  <span class="text-muted small">dont <?= count($nouvelles) ?> nouveau(x) : <?= h(implode(', ', $nouvelles)) ?></span>
                <?php endif; ?></td></tr>
          <?php if ($a['type'] === 'ca'): ?>
            <tr><td class="text-muted">Chiffre d'affaires TTC</td>
                <td class="fw-bold"><?= eur(array_sum(array_column($a['lignes'], 'ca_ttc')), 2) ?></td></tr>
          <?php elseif ($a['type'] === 'produits'): ?>
            <tr><td class="text-muted">Produits vendus</td>
                <td class="fw-bold"><?= number_format(array_sum(array_column($a['lignes'], 'total')), 0, ',', ' ') ?></td></tr>
            <tr><td class="text-muted">Froids / périmés</td>
                <td><?= array_sum(array_column($a['lignes'], 'froids')) ?> / <?= array_sum(array_column($a['lignes'], 'perimes')) ?></td></tr>
          <?php else: ?>
            <tr><td class="text-muted">Ventes</td>
                <td class="fw-bold"><?= count($a['lignes']) ?>
                  (<?= eur(array_sum(array_column($a['lignes'], 'montant')), 2) ?>)</td></tr>
          <?php endif; ?>
        </table>
      <?php endforeach; ?>

      <form method="post" class="d-flex flex-wrap gap-3 align-items-center">
        <?= csrf_champ() ?>
        <input type="hidden" name="action" value="confirmer">
        <div class="form-check w-100">
          <input class="form-check-input" type="checkbox" name="remplacer_manuel" value="1" id="rm">
          <label class="form-check-label" for="rm">
            Remplacer aussi au tableau de bord les journées saisies à la main (sinon elles sont conservées)
          </label>
        </div>
        <button type="submit" class="btn btn-dark">Enregistrer</button>
      </form>
      <form method="post" class="mt-2">
        <?= csrf_champ() ?>
        <input type="hidden" name="action" value="annuler">
        <button type="submit" class="btn btn-link px-0">Annuler</button>
      </form>
    </div>
  </div>
<?php endif; ?>

<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
