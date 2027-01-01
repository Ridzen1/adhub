<?php
require_once __DIR__ . '/../inc/access.php';
require_once __DIR__ . '/../inc/double_auth.php';
require_once __DIR__ . '/../inc/patrimoine_perso.php';
require_once __DIR__ . '/../inc/ui.php';
require_login();

/**
 * Patrimoine → Gérer ses actifs : ce qu'Arnaud possède en propre, hors sociétés du groupe.
 * Même accès réservé que la page Patrimoine.
 */
if (!voit_patrimoine()) {
    http_response_code(403);
    $pageTitle = 'Patrimoine';
    require __DIR__ . '/../inc/layout_header.php';
    echo page_header('Patrimoine', '', '', 'Accès réservé');
    echo '<div class="alert alert-secondary">Cette page est réservée.</div>';
    require __DIR__ . '/../inc/layout_footer.php';
    exit;
}

if (!patrimoine_perso_pret()) {
    $pageTitle = 'Ses actifs';
    require __DIR__ . '/../inc/layout_header.php';
    echo page_header('Ses actifs', '', '', 'Patrimoine');
    echo '<div class="alert alert-warning">Passez d\'abord la migration <code>033_patrimoine_personnel.sql</code> '
       . 'dans phpMyAdmin (base de production), puis rechargez cette page.</div>';
    require __DIR__ . '/../inc/layout_footer.php';
    exit;
}

$erreur  = null;
$message = $_SESSION['patrimoine_message'] ?? null;
unset($_SESSION['patrimoine_message']);
$edition = isset($_GET['modifier']) ? patrimoine_actif((int) $_GET['modifier']) : null;
$saisie  = $edition ?? [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!csrf_valide()) {
        $erreur = 'La page a expiré, recommencez.';
    } elseif ($action === 'enregistrer') {
        $id = (int) ($_POST['id'] ?? 0) ?: null;
        try {
            patrimoine_enregistrer_actif($_POST, $id);
            $_SESSION['patrimoine_message'] = $id ? 'Ligne mise à jour.' : 'Ligne ajoutée.';
            header('Location: /pages/patrimoine_actifs.php');
            exit;
        } catch (InvalidArgumentException $e) {
            $erreur = $e->getMessage();
            $saisie = $_POST;
            $edition = $id ? ['id' => $id] + $_POST : null;
        }
    } elseif ($action === 'supprimer') {
        patrimoine_supprimer_actif((int) ($_POST['id'] ?? 0));
        $_SESSION['patrimoine_message'] = 'Ligne supprimée.';
        header('Location: /pages/patrimoine_actifs.php');
        exit;
    } elseif ($action === 'cours') {
        try {
            $maj = patrimoine_maj_cours_crypto();
            patrimoine_prendre_photo();
            $_SESSION['patrimoine_message'] = count($maj) . ' crypto revalorisée(s) au cours du jour.';
        } catch (Throwable $e) {
            $_SESSION['patrimoine_message'] = $e->getMessage();
        }
        header('Location: /pages/patrimoine_actifs.php');
        exit;
    }
}

$actifs = patrimoine_actifs(true);
$parCat = [];
foreach ($actifs as $a) {
    $parCat[$a['categorie']][] = $a;
}
$aCrypto = (bool) array_filter($actifs, fn($a) => (int) $a['cours_auto'] === 1);

function valeur_saisie(array $s, string $cle): string
{
    $v = $s[$cle] ?? '';
    if ($v === null || $v === '') {
        return '';
    }
    if (in_array($cle, ['quantite', 'prix_revient', 'valeur'], true) && is_numeric($v)) {
        return rtrim(rtrim(number_format((float) $v, 8, ',', ''), '0'), ',');
    }
    return (string) $v;
}

$pageTitle = 'Ses actifs';
require __DIR__ . '/../inc/layout_header.php';
?>

<?= page_header(
    'Ses actifs personnels',
    "Ce qu'Arnaud possède en propre, hors sociétés du groupe. Sa part des sociétés est ajoutée d'office sur la page Patrimoine.",
    '<a class="btn btn-outline-dark btn-sm" href="/pages/patrimoine.php">Retour au patrimoine</a>',
    'Patrimoine'
) ?>

<?php if ($message): ?><div class="alert alert-success"><?= h($message) ?></div><?php endif; ?>
<?php if ($erreur): ?><div class="alert alert-danger"><?= h($erreur) ?></div><?php endif; ?>

<div class="card mb-4" id="formulaire">
  <div class="card-header"><?= $edition ? 'Modifier la ligne' : 'Ajouter une ligne' ?></div>
  <div class="card-body">
    <form method="post" class="row g-3">
      <?= csrf_champ() ?>
      <input type="hidden" name="action" value="enregistrer">
      <?php if ($edition): ?><input type="hidden" name="id" value="<?= (int) $edition['id'] ?>"><?php endif; ?>
      <div class="col-md-4">
        <label class="form-label">Catégorie</label>
        <select name="categorie" class="form-select" required id="categorie">
          <option value="">Choisir…</option>
          <?php foreach (PATRIMOINE_CATEGORIES as $code => [$libelle]): ?>
            <option value="<?= h($code) ?>" <?= ($saisie['categorie'] ?? '') === $code ? 'selected' : '' ?>><?= h($libelle) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-4">
        <label class="form-label">Nom</label>
        <input name="nom" class="form-control" required maxlength="150" value="<?= h(valeur_saisie($saisie, 'nom')) ?>" placeholder="ex. ETF S&amp;P 500, Rolex Oyster, Zcash">
      </div>
      <div class="col-md-4">
        <label class="form-label">Établissement</label>
        <input name="etablissement" class="form-control" maxlength="100" value="<?= h(valeur_saisie($saisie, 'etablissement')) ?>" placeholder="ex. Trade Republic, eToro">
      </div>
      <div class="col-md-3">
        <label class="form-label">Valeur actuelle (€)</label>
        <input name="valeur" class="form-control" inputmode="decimal" value="<?= h(valeur_saisie($saisie, 'valeur')) ?>">
        <div class="form-text">Pour une dette : le capital restant dû.</div>
      </div>
      <div class="col-md-3">
        <label class="form-label">Prix de revient (€)</label>
        <input name="prix_revient" class="form-control" inputmode="decimal" value="<?= h(valeur_saisie($saisie, 'prix_revient')) ?>">
        <div class="form-text">Total payé, pour calculer la plus-value.</div>
      </div>
      <div class="col-md-3">
        <label class="form-label">Quantité</label>
        <input name="quantite" class="form-control" inputmode="decimal" value="<?= h(valeur_saisie($saisie, 'quantite')) ?>">
      </div>
      <div class="col-md-3">
        <label class="form-label">ISIN, ticker ou identifiant</label>
        <input name="code" class="form-control" maxlength="60" value="<?= h(valeur_saisie($saisie, 'code')) ?>" placeholder="ex. IE00B3WJKG14, bitcoin">
      </div>
      <div class="col-md-6">
        <label class="form-label">Notes</label>
        <input name="notes" class="form-control" maxlength="255" value="<?= h(valeur_saisie($saisie, 'notes')) ?>">
      </div>
      <div class="col-md-6 d-flex flex-column justify-content-end gap-1">
        <div class="form-check">
          <input class="form-check-input" type="checkbox" name="cours_auto" value="1" id="cours_auto" <?= !empty($saisie['cours_auto']) ? 'checked' : '' ?>>
          <label class="form-check-label" for="cours_auto">Crypto : valeur recalculée chaque nuit (quantité × cours CoinGecko, identifiant en minuscules, ex. <code>bitcoin</code>, <code>zcash</code>, <code>tron</code>)</label>
        </div>
        <?php if ($edition): ?>
          <input type="hidden" name="actif" value="0">
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="actif" value="1" id="actif" <?= ($saisie['actif'] ?? 1) ? 'checked' : '' ?>>
            <label class="form-check-label" for="actif">Toujours détenu (décocher si vendu ou clos)</label>
          </div>
        <?php endif; ?>
      </div>
      <div class="col-12 d-flex gap-2">
        <button class="btn btn-dark"><?= $edition ? 'Enregistrer' : 'Ajouter' ?></button>
        <?php if ($edition): ?><a class="btn btn-outline-secondary" href="/pages/patrimoine_actifs.php">Annuler</a><?php endif; ?>
      </div>
    </form>
    <p class="text-muted small mt-3 mb-0">Ne saisissez pas ici les biens et prêts déjà présents dans le fichier de suivi des emprunts
      (Administration → Biens et prêts) : ils sont déjà comptés dans sa part des sociétés ou en nom propre.</p>
  </div>
</div>

<?php if ($aCrypto): ?>
  <form method="post" class="mb-3">
    <?= csrf_champ() ?>
    <input type="hidden" name="action" value="cours">
    <button class="btn btn-sm btn-outline-dark">Mettre à jour les cours crypto maintenant</button>
  </form>
<?php endif; ?>

<?php if (!$actifs): ?>
  <div class="alert alert-secondary">Aucune ligne pour l'instant. Commencez par ses comptes de bourse, ses crypto, ses métaux et ses montres.</div>
<?php endif; ?>

<?php foreach (PATRIMOINE_CATEGORIES as $code => [$libelle, $dette]): if (empty($parCat[$code])) continue; ?>
  <div class="card mb-3">
    <div class="card-header"><?= h($libelle) ?>
      <span class="card-hint num"><?= eur(array_sum(array_map(fn($a) => $a['actif'] ? (float) $a['valeur'] : 0, $parCat[$code]))) ?></span>
    </div>
    <div class="card-body p-0">
      <div class="table-responsive">
        <table class="table mb-0 align-middle">
          <thead><tr>
            <th>Nom</th><th>Établissement</th><th class="text-end">Quantité</th>
            <th class="text-end">Prix de revient</th><th class="text-end"><?= $dette ? 'Restant dû' : 'Valeur' ?></th>
            <th class="text-end">Plus-value</th><th>Mise à jour</th><th></th>
          </tr></thead>
          <tbody>
          <?php foreach ($parCat[$code] as $a):
            $pv = ($a['prix_revient'] !== null && $a['valeur'] !== null && !$dette) ? (float) $a['valeur'] - (float) $a['prix_revient'] : null; ?>
            <tr class="<?= $a['actif'] ? '' : 'text-muted' ?>">
              <td><?= h($a['nom']) ?><?= $a['actif'] ? '' : ' <span class="badge text-bg-light">vendu / clos</span>' ?>
                <?php if ($a['code']): ?><div class="small text-muted"><?= h($a['code']) ?><?= $a['cours_auto'] ? ' · cours auto' : '' ?></div><?php endif; ?>
                <?php if ($a['notes']): ?><div class="small text-muted"><?= h($a['notes']) ?></div><?php endif; ?>
              </td>
              <td><?= h($a['etablissement'] ?? '') ?></td>
              <td class="text-end num"><?= $a['quantite'] !== null ? h(valeur_saisie($a, 'quantite')) : '' ?></td>
              <td class="text-end num"><?= $a['prix_revient'] !== null ? eur((float) $a['prix_revient']) : '' ?></td>
              <td class="text-end num fw-semibold"><?= $a['valeur'] !== null ? eur((float) $a['valeur']) : '—' ?></td>
              <td class="text-end"><?= $pv !== null ? delta_eur($pv) : '' ?></td>
              <td class="small text-muted"><?= $a['valeur_maj_le'] ? h(date('d/m/Y', strtotime($a['valeur_maj_le']))) : '' ?></td>
              <td class="text-end text-nowrap">
                <a class="btn btn-sm btn-outline-dark" href="/pages/patrimoine_actifs.php?modifier=<?= (int) $a['id'] ?>#formulaire">Modifier</a>
                <form method="post" class="d-inline" onsubmit="return confirm('Supprimer définitivement cette ligne ?');">
                  <?= csrf_champ() ?>
                  <input type="hidden" name="action" value="supprimer">
                  <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger">Supprimer</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
<?php endforeach; ?>

<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
