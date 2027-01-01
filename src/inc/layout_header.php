<?php
/**
 * En-tête commun. Usage :
 *   $pageTitle = "Mon titre";
 *   require __DIR__ . '/../inc/layout_header.php';
 *
 * Suppose que require_login() a déjà été appelé par la page.
 * Navigation en haut : vue d'ensemble, sélecteur de société (avec recherche),
 * administration (direction) et menu du compte.
 */
require_once __DIR__ . '/access.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/retours.php';
require_once __DIR__ . '/onedrive_reserve.php';
require_once __DIR__ . '/patrimoine.php';
require_once __DIR__ . '/prospects.php';
require_once __DIR__ . '/agenda.php';

$navUser     = current_user();
$navProjects = get_visible_projects();

// Regroupement par type pour le sélecteur de société
$navGroups = [];
foreach ($navProjects as $np) {
    $navGroups[$np['type_label']][] = $np;
}

$navPage = basename($_SERVER['SCRIPT_NAME'] ?? '', '.php');
$currentProjectId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$pagesSociete = ['project_dashboard', 'project_detail', 'project_documents', 'charges', 'saisie_quotidienne',
                 'evolution', 'analyse_caisse', 'analyse_distributeurs', 'import_distributeurs', 'import_caisse', 'import_laddition', 'comptabilite', 'objectifs'];
$pagesAdmin   = ['projects', 'admin_users', 'admin_logs', 'admin_caisses', 'admin_pennylane', 'admin_tresorerie', 'admin_biens', 'admin_retours'];
$enSociete    = in_array($navPage, $pagesSociete, true) && $currentProjectId > 0;

$nomSocieteCourante = null;
foreach ($navProjects as $np) {
    if ((int) $np['id'] === $currentProjectId) {
        $nomSocieteCourante = $np['name'];
    }
}

// Boîte à idées : nombre de messages non lus, affiché à la direction seule
$navRetoursNouveaux = is_direction() ? retours_nouveaux() : 0;

// Version des fichiers statiques : force le rechargement après une mise à jour
$assetV = @filemtime(__DIR__ . '/../assets/adhub.css') ?: 1;
?>
<!DOCTYPE html>
<html lang="fr"<?= theme_html_attr() ?>>
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="light dark">
  <?= theme_head_script() ?>
  <title><?= h($pageTitle ?? "AD'HUB") ?> · AD'HUB</title>
  <link rel="icon" href="/favicon.ico" sizes="any">
  <link rel="icon" type="image/png" href="/assets/img/favicon-32.png">
  <link rel="apple-touch-icon" href="/assets/img/apple-touch-icon.png">
<?php require __DIR__ . '/pwa_head.php'; ?>
  <link href="/assets/vendor/bootstrap.min.css" rel="stylesheet">
  <link href="/assets/adhub.css?v=<?= $assetV ?>" rel="stylesheet">
  <script src="/assets/vendor/chart.umd.min.js"></script>
  <script src="/assets/adhub.js?v=<?= $assetV ?>"></script>
</head>
<body>

<header class="hub-topbar" id="hubTopbar">
  <div class="hub-topbar-inner">
    <a class="hub-brand" href="/pages/accueil.php">
      <img class="hub-brand-logo" src="/assets/img/adhub-logo-entete.png" alt="AD'Hub" width="73" height="44">
    </a>

    <button class="hub-menu-toggle" type="button" aria-label="Menu" onclick="document.getElementById('hubTopbar').classList.toggle('open')">
      <?= icon('menu', 22) ?>
    </button>

    <nav class="hub-nav">
      <?php if (is_direction()): ?>
        <a href="/pages/vue_globale.php" class="<?= $navPage === 'vue_globale' ? 'active' : '' ?>">
          <?= icon('grid', 16) ?> Vue d'ensemble
        </a>
      <?php else: ?>
        <a href="/pages/accueil.php" class="<?= $navPage === 'accueil' ? 'active' : '' ?>">
          <?= icon('grid', 16) ?> Mes sociétés
        </a>
      <?php endif; ?>

      <div class="dropdown">
        <button type="button" class="<?= $enSociete ? 'active' : '' ?>" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
          <?= icon('building', 16) ?>
          <span class="hub-nav-societe"><?= $enSociete && $nomSocieteCourante ? h($nomSocieteCourante) : 'Sociétés' ?></span>
          <span class="hub-caret"><?= icon('chevron', 14) ?></span>
        </button>
        <div class="dropdown-menu hub-companies-menu">
          <div class="hub-companies-search">
            <input type="search" class="form-control" placeholder="Rechercher une société…" data-company-search autocomplete="off">
          </div>
          <div class="hub-companies-grid">
            <?php foreach ($navGroups as $groupLabel => $groupProjects): ?>
              <div class="hub-companies-group" data-company-group>
                <div class="dropdown-header">
                  <span class="type-chip <?= type_famille($groupProjects[0]['type_code'] ?? null) ?>" style="padding:0;background:none"><span class="type-dot"></span></span>
                  <?= h($groupLabel) ?>
                </div>
                <?php foreach ($groupProjects as $gp): ?>
                  <a class="dropdown-item <?= $currentProjectId === (int) $gp['id'] && $enSociete ? 'current' : '' ?>"
                     data-company-name="<?= h(mb_strtolower($gp['name'])) ?>"
                     href="<?= lien_societe((int) $gp['id']) ?>">
                    <span><?= h($gp['name']) ?></span>
                  </a>
                <?php endforeach; ?>
              </div>
            <?php endforeach; ?>
            <?php if (!$navGroups): ?>
              <div class="text-muted p-3">Aucune société accessible</div>
            <?php endif; ?>
          </div>
          <div class="hub-companies-empty" data-company-empty>Aucune société ne correspond.</div>
        </div>
      </div>

      <?php if (is_direction()): ?>
        <div class="dropdown">
          <button type="button" class="<?= in_array($navPage, $pagesAdmin, true) ? 'active' : '' ?>" data-bs-toggle="dropdown" aria-expanded="false">
            <?= icon('settings', 16) ?> Administration
            <?php if ($navRetoursNouveaux > 0): ?><span class="hub-pill" title="Nouveaux messages dans la boîte à idées"><?= $navRetoursNouveaux ?></span><?php endif; ?>
            <span class="hub-caret"><?= icon('chevron', 14) ?></span>
          </button>
          <div class="dropdown-menu">
            <a class="dropdown-item <?= $navPage === 'projects' ? 'active' : '' ?>" href="/pages/projects.php">Gérer les sociétés</a>
            <a class="dropdown-item <?= $navPage === 'admin_users' ? 'active' : '' ?>" href="/pages/admin_users.php">Utilisateurs et accès</a>
            <a class="dropdown-item <?= $navPage === 'admin_caisses' ? 'active' : '' ?>" href="/pages/admin_caisses.php">Caisses</a>
            <a class="dropdown-item <?= $navPage === 'admin_tresorerie' ? 'active' : '' ?>" href="/pages/admin_tresorerie.php">Trésorerie</a>
            <a class="dropdown-item <?= $navPage === 'admin_biens' ? 'active' : '' ?>" href="/pages/admin_biens.php">Biens et prêts</a>
            <a class="dropdown-item d-flex align-items-center justify-content-between gap-3 <?= $navPage === 'admin_retours' ? 'active' : '' ?>" href="/pages/admin_retours.php">
              Boîte à idées
              <?php if ($navRetoursNouveaux > 0): ?><span class="hub-pill"><?= $navRetoursNouveaux ?></span><?php endif; ?>
            </a>
            <div class="dropdown-divider"></div>
            <a class="dropdown-item <?= $navPage === 'admin_logs' ? 'active' : '' ?>" href="/pages/admin_logs.php">Journal des accès</a>
          </div>
        </div>
      <?php endif; ?>

      <?php if (voit_patrimoine()): ?>
        <a href="/pages/patrimoine.php" class="<?= in_array($navPage, ['patrimoine', 'patrimoine_actifs'], true) ? 'active' : '' ?>">
          <?= icon('pie', 16) ?> Patrimoine
        </a>
      <?php endif; ?>

      <?php if (voit_prospects()): ?>
        <a href="/prospects/" title="CRM prospects immobiliers" aria-label="Prospects">
          <?= icon('users', 16) ?> <span class="hub-nav-label">Prospects</span>
        </a>
      <?php endif; ?>

      <?php if (voit_agenda()): ?>
        <a href="/pages/agenda.php" class="<?= $navPage === 'agenda' ? 'active' : '' ?>" title="Agenda partagé" aria-label="Agenda">
          <?= icon('calendar', 16) ?> <span class="hub-nav-label">Agenda</span>
        </a>
      <?php endif; ?>

      <?php if (voit_onedrive_reserve()): ?>
        <a href="<?= h(ONEDRIVE_RESERVE_URL) ?>" target="_blank" rel="noopener noreferrer" title="Ouvrir le dossier OneDrive (nouvel onglet)" aria-label="OneDrive">
          <?= icon('layers', 16) ?> <span class="hub-nav-label">OneDrive</span>
        </a>
      <?php endif; ?>

      <a href="/pages/guide.php" class="<?= $navPage === 'guide' ? 'active' : '' ?>" title="Guide d'utilisation" aria-label="Guide">
        <?= icon('file', 16) ?> <span class="hub-nav-label">Guide</span>
      </a>

      <a href="/pages/remonter.php" class="<?= $navPage === 'remonter' ? 'active' : '' ?>" title="Signaler un problème ou proposer une amélioration" aria-label="Une idée ?">
        <?= icon('bulb', 16) ?> <span class="hub-nav-label">Une idée ?</span>
      </a>
    </nav>

    <button type="button" class="hub-theme-btn" data-theme-toggle title="Passer en thème sombre / clair" aria-label="Changer de thème (clair ou sombre)">
      <span class="hub-theme-moon"><?= icon('moon', 18) ?></span>
      <span class="hub-theme-sun"><?= icon('sun', 18) ?></span>
    </button>

    <div class="hub-user dropdown">
      <button type="button" class="hub-user-btn" data-bs-toggle="dropdown" aria-expanded="false">
        <span class="hub-avatar"><?= h(initiales($navUser['name'] ?? '')) ?></span>
        <span class="d-none d-xl-inline"><?= h($navUser['name'] ?? '') ?></span>
        <span class="hub-caret"><?= icon('chevron', 14) ?></span>
      </button>
      <div class="dropdown-menu dropdown-menu-end">
        <div class="px-2 py-1">
          <div class="fw-semibold"><?= h($navUser['name'] ?? '') ?></div>
          <div class="text-muted small"><?= is_direction() ? 'Direction' : 'Accès société' ?></div>
        </div>
        <div class="dropdown-divider"></div>
        <a class="dropdown-item d-flex align-items-center gap-2" href="/pages/mon_compte.php"><?= icon('users', 15) ?> Mon compte</a>
        <a class="dropdown-item d-flex align-items-center gap-2" href="/pages/double_authentification.php"><?= icon('key', 15) ?> Double authentification</a>
        <a class="dropdown-item d-flex align-items-center gap-2" href="/pages/remonter.php"><?= icon('message', 15) ?> Mes messages à la direction</a>
        <a class="dropdown-item d-flex align-items-center gap-2" href="/pages/logout.php"><?= icon('logout', 15) ?> Déconnexion</a>
      </div>
    </div>
  </div>
</header>

<main class="hub-main">
<?php if (!empty($_SESSION['flash_mdp'])): unset($_SESSION['flash_mdp']); ?>
  <div class="alert alert-success">Votre mot de passe est enregistré. Utilisez-le avec votre adresse e-mail pour vos prochaines connexions.</div>
<?php endif; ?>
<?php if (isset($_SESSION['flash_secours'])): $restantsSecours = (int) $_SESSION['flash_secours']; unset($_SESSION['flash_secours']); ?>
  <div class="alert alert-warning">
    Vous vous êtes connecté avec un code de secours. Il vous en reste <strong><?= $restantsSecours ?></strong>.
    Si vous avez perdu votre téléphone, <a href="/pages/double_authentification.php">changez d'appareil</a> dès que possible
    (le code par e-mail reste toujours disponible à la connexion).
  </div>
<?php endif; ?>
