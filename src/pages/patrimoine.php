<?php
require_once __DIR__ . '/../inc/access.php';
require_once __DIR__ . '/../inc/pennylane.php';
require_once __DIR__ . '/../inc/patrimoine.php';
require_once __DIR__ . '/../inc/patrimoine_perso.php';
require_once __DIR__ . '/../inc/ui.php';
require_login();

if (!voit_patrimoine()) {
    http_response_code(403);
    $pageTitle = 'Patrimoine';
    require __DIR__ . '/../inc/layout_header.php';
    echo page_header('Patrimoine', '', '', 'Accès réservé');
    echo '<div class="alert alert-secondary">Cette page est réservée.</div>';
    require __DIR__ . '/../inc/layout_footer.php';
    exit;
}

// Un export Pennylane passé par phpMyAdmin n'a pas déclenché le calcul : on le refait ici

$annee   = (int) date('Y');
$seuil   = in_array($_GET['seuil'] ?? '', ['controle', 'minoritaire', 'totale'], true) ? $_GET['seuil'] : 'tout';
$famille = in_array($_GET['famille'] ?? '', ['sci', 'restaurants', 'mdb', 'holding'], true) ? $_GET['famille'] : 'tout';

$racine = patrimoine_personne_id();
$toutes = $racine ? patrimoine_lignes($racine, $annee) : [];
$lignes = patrimoine_filtrer($toutes, $seuil, $famille);

// Vue « façon Finary » : patrimoine net (actifs perso + part des sociétés), répartition, évolution
$persoPret = patrimoine_perso_pret();
$synthese  = $persoPret ? patrimoine_synthese() : null;
if ($synthese) {
    patrimoine_photo_du_jour($synthese);
}
$periodesCourbe = ['3m' => ['3 mois', '-3 months'], '1a' => ['1 an', '-1 year'], 'tout' => ['Tout', null]];
$periodeCourbe  = isset($periodesCourbe[$_GET['courbe'] ?? '']) ? $_GET['courbe'] : '1a';
$photos = $persoPret ? patrimoine_photos($periodesCourbe[$periodeCourbe][1] ? date('Y-m-d', strtotime($periodesCourbe[$periodeCourbe][1])) : null) : [];
$varCourbe = count($photos) >= 2 ? (float) end($photos)['net'] - (float) $photos[0]['net'] : null;

$noms = [];
foreach (get_db()->query("SELECT id, name FROM projects")->fetchAll() as $p) {
    $noms[(int) $p['id']] = $p['name'];
}

/** Somme d'une colonne en ignorant les valeurs absentes ; null si aucune valeur. */
function somme_connue(array $lignes, string $cle): ?float
{
    $vals = array_filter(array_column($lignes, $cle), fn($v) => $v !== null);
    return $vals ? array_sum($vals) : null;
}

$totTreso    = somme_connue($lignes, 'qp_tresorerie');
$totResultat = somme_connue($lignes, 'qp_resultat');
$totValeur   = somme_connue($lignes, 'qp_valeur');
$totEmprunt  = somme_connue($lignes, 'qp_emprunt');
$sansSolde   = count(array_filter($lignes, fn($l) => $l['qp_tresorerie'] === null));
$sansResultat = count(array_filter($lignes, fn($l) => $l['qp_resultat'] === null));
$avecBiens   = $totValeur !== null || $totEmprunt !== null;
$totMensuel  = somme_connue($lignes, 'qp_mensualites');
// Net immobilier : seulement les sociétés qui possèdent des biens (un restaurant a des prêts
// mais son fonds de commerce n'est pas valorisé : le compter fausserait le net)
$totNetImmo = null;
foreach ($lignes as $l) {
    if ($l['qp_valeur'] !== null) {
        $totNetImmo = ($totNetImmo ?? 0.0) + $l['qp_valeur'] - (float) ($l['qp_emprunt'] ?? 0);
    }
}

function montant_ou_tiret(?float $v): string
{
    if ($v === null) {
        return '<span class="text-muted">—</span>';
    }
    return '<span class="' . ($v < 0 ? 'text-danger ' : '') . 'num">' . eur($v) . '</span>';
}

function lien_filtre(string $seuil, string $famille): string
{
    return '/pages/patrimoine.php?' . http_build_query(array_filter(['seuil' => $seuil, 'famille' => $famille], fn($v) => $v !== 'tout'));
}

$optionsSeuil = [
    'tout'        => 'Toutes',
    'totale'      => '100 %',
    'controle'    => '50 % ou plus',
    'minoritaire' => 'Moins de 50 %',
];
$optionsFamille = [
    'tout'        => 'Toutes',
    'sci'         => 'SCI',
    'restaurants' => 'Restaurants',
    'mdb'         => 'Marchand de biens',
    'holding'     => 'Holding',
];

$pageTitle = 'Patrimoine';
require __DIR__ . '/../inc/layout_header.php';
?>

<?= page_header(
    "Patrimoine d'Arnaud Duvivier",
    count($lignes) . ' société' . (count($lignes) > 1 ? 's' : '') . ' détenue' . (count($lignes) > 1 ? 's' : '')
        . ' · parts réelles calculées d\'après les liens de détention',
    '<a class="btn btn-dark btn-sm" href="/pages/patrimoine_actifs.php">Gérer ses actifs</a>',
    'Accès réservé'
) ?>


<?php if (!$persoPret): ?>
  <div class="alert alert-warning">Pour la vue complète de son patrimoine (placements, crypto, métaux, montres, évolution),
    passez la migration <code>033_patrimoine_personnel.sql</code> dans phpMyAdmin.</div>
<?php else: ?>

<div class="kpi-grid">
  <?= kpi('Patrimoine net', montant_ou_tiret($synthese['net']), [
        'hero' => true, 'icon' => 'pie',
        'foot' => ($varCourbe !== null ? delta_eur($varCourbe, 'sur ' . $periodesCourbe[$periodeCourbe][0]) : '<span>La courbe se remplit jour après jour</span>'),
      ]) ?>
  <?= kpi('Ses actifs personnels', montant_ou_tiret($synthese['actifs_perso']), [
        'icon' => 'wallet', 'href' => '/pages/patrimoine_actifs.php',
        'foot' => '<span>' . $synthese['nb_actifs'] . ' ligne' . ($synthese['nb_actifs'] > 1 ? 's' : '') . ' · gérer</span>',
      ]) ?>
  <?= kpi('Sa part des sociétés', montant_ou_tiret($synthese['parts_societes']), [
        'icon' => 'building',
        'foot' => '<span>Trésorerie ' . eur($synthese['societes']['tresorerie']) . ' + immobilier net ' . eur($synthese['societes']['immo_net']) . '</span>',
      ]) ?>
  <?= kpi('Dettes personnelles', montant_ou_tiret($synthese['dettes_perso'] > 0 ? -$synthese['dettes_perso'] : 0.0), [
        'icon' => 'key', 'foot' => '<span>Hors prêts des sociétés</span>',
      ]) ?>
</div>

<div class="row g-3 mb-4">
  <div class="col-lg-8">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">
        Évolution du patrimoine net
        <span class="d-flex gap-1">
          <?php foreach ($periodesCourbe as $cle => [$lib]): ?>
            <a class="btn btn-sm <?= $periodeCourbe === $cle ? 'btn-dark' : 'btn-outline-dark' ?>" href="?<?= h(http_build_query(array_filter(['courbe' => $cle, 'seuil' => $seuil !== 'tout' ? $seuil : null, 'famille' => $famille !== 'tout' ? $famille : null]))) ?>"><?= h($lib) ?></a>
          <?php endforeach; ?>
        </span>
      </div>
      <div class="card-body">
        <?php if (count($photos) < 2): ?>
          <p class="text-muted mb-0">Une photo du patrimoine est prise chaque jour : la courbe apparaîtra dès demain.</p>
        <?php else: ?>
          <div class="chart-box"><canvas id="chartPatrimoine"></canvas></div>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <div class="col-lg-4">
    <div class="card h-100">
      <div class="card-header">Répartition</div>
      <div class="card-body">
        <?php $totalRep = array_sum(array_filter($synthese['par_categorie'], fn($v) => $v > 0)); ?>
        <?php if ($totalRep <= 0): ?>
          <p class="text-muted mb-0">Rien à répartir pour l'instant. <a href="/pages/patrimoine_actifs.php">Ajouter ses actifs</a>.</p>
        <?php else: foreach ($synthese['par_categorie'] as $cat => $v): if ($v <= 0) continue; $pct = $v / $totalRep * 100; ?>
          <div class="mb-2">
            <div class="d-flex justify-content-between small">
              <span><?= h($cat === 'societes' ? 'Part des sociétés du groupe' : patrimoine_categorie_libelle($cat)) ?></span>
              <span class="num"><?= eur($v) ?> · <?= pourcent($pct, $pct < 10 ? 1 : 0) ?></span>
            </div>
            <div class="progress" style="height:6px"><div class="progress-bar" style="width:<?= round($pct, 1) ?>%"></div></div>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>
</div>

<?php if ($synthese['performance']): ?>
<div class="card mb-4">
  <div class="card-header">Performance de ses placements <span class="card-hint">Valeur actuelle face au prix payé</span></div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table mb-0 align-middle">
        <thead><tr><th>Actif</th><th>Catégorie</th><th class="text-end">Prix de revient</th><th class="text-end">Valeur</th><th class="text-end">Plus-value</th><th class="text-end">%</th></tr></thead>
        <tbody>
        <?php foreach ($synthese['performance'] as $p): ?>
          <tr>
            <td><?= h($p['nom']) ?><?php if ($p['etablissement']): ?><div class="small text-muted"><?= h($p['etablissement']) ?></div><?php endif; ?></td>
            <td class="small"><?= h(patrimoine_categorie_libelle($p['categorie'])) ?></td>
            <td class="text-end num"><?= eur((float) $p['prix_revient']) ?></td>
            <td class="text-end num fw-semibold"><?= eur((float) $p['valeur']) ?></td>
            <td class="text-end"><?= delta_eur($p['plus_value']) ?></td>
            <td class="text-end"><?= delta($p['plus_value_pct']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if (count($photos) >= 2): ?>
<script>
new Chart(document.getElementById('chartPatrimoine'), {
  type: 'line',
  data: {
    labels: <?= json_encode(array_map(fn($p) => date('d/m/Y', strtotime($p['jour'])), $photos)) ?>,
    datasets: [{ label: 'Patrimoine net', data: <?= json_encode(array_map(fn($p) => (float) $p['net'], $photos)) ?>,
      borderColor: ADHUB.colors.blue, backgroundColor: ADHUB.colors.blueSoft, fill: true, tension: .25, pointRadius: 0 }]
  },
  options: {
    plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (x) { return ' ' + ADHUB.eur(x.raw); } } } },
    scales: { x: { grid: { display: false }, ticks: { maxTicksLimit: 8 } },
              y: { ticks: { callback: function (v) { return ADHUB.eurShort(v); } } } }
  }
});
</script>
<?php endif; ?>

<h2 class="h5 mt-2 mb-3">Sa part des sociétés du groupe</h2>
<?php endif; ?>

<?php if (!$racine): ?>
  <div class="alert alert-warning">La fiche « ARNAUD DUVIVIER » est introuvable. Passez la migration <code>026_organigramme_2026.sql</code>.</div>
<?php elseif (!$toutes): ?>
  <div class="alert alert-warning">Aucun lien de détention depuis la fiche d'Arnaud Duvivier. Passez la migration <code>026_organigramme_2026.sql</code>.</div>
<?php else: ?>

<div class="d-flex flex-wrap gap-4 mb-3 align-items-center">
  <div class="d-flex flex-wrap gap-2 align-items-center">
    <span class="text-muted small">Part détenue</span>
    <?php foreach ($optionsSeuil as $cle => $label): ?>
      <a href="<?= h(lien_filtre($cle, $famille)) ?>" class="btn btn-sm <?= $seuil === $cle ? 'btn-dark' : 'btn-outline-dark' ?>"><?= h($label) ?></a>
    <?php endforeach; ?>
  </div>
  <div class="d-flex flex-wrap gap-2 align-items-center">
    <span class="text-muted small">Type</span>
    <?php foreach ($optionsFamille as $cle => $label): ?>
      <a href="<?= h(lien_filtre($seuil, $cle)) ?>" class="btn btn-sm <?= $famille === $cle ? 'btn-dark' : 'btn-outline-dark' ?>"><?= h($label) ?></a>
    <?php endforeach; ?>
  </div>
</div>

<div class="kpi-grid">
  <?= kpi('Sa part de la trésorerie', montant_ou_tiret($totTreso), [
        'hero' => true, 'icon' => 'bank',
        'foot' => '<span>Soldes bancaires × part réelle</span>'
                . ($sansSolde ? '<span>' . $sansSolde . ' sans solde</span>' : ''),
      ]) ?>
  <?= kpi('Sa part du résultat ' . $annee, montant_ou_tiret($totResultat), [
        'icon' => 'trend',
        'foot' => '<span>Estimé, avant salaires et prêts</span>'
                . ($sansResultat ? '<span>' . $sansResultat . ' sans chiffres</span>' : ''),
      ]) ?>
  <?php if ($avecBiens): ?>
    <?= kpi('Patrimoine immobilier net', montant_ou_tiret($totNetImmo), ['icon' => 'home', 'foot' => '<span>Sa part des biens moins sa part des prêts qui les financent</span>']) ?>
    <?= kpi('Sa part des biens', montant_ou_tiret($totValeur), ['icon' => 'building', 'foot' => '<span>Valeur des biens × part réelle</span>']) ?>
    <?= kpi('Sa part des prêts', montant_ou_tiret($totEmprunt), ['icon' => 'key', 'foot' => '<span>Capital restant dû × part réelle</span>'
            . ($totMensuel !== null ? '<span>' . eur($totMensuel) . ' de mensualités</span>' : '')]) ?>
  <?php else: ?>
    <?= kpi('Biens et emprunts', '<span class="text-muted">—</span>', ['icon' => 'home', 'foot' => '<span>En attente du fichier des prêts</span>']) ?>
  <?php endif; ?>
</div>

<div class="card mb-4">
  <div class="card-header">
    Détail par société
    <span class="card-hint">Montants de la société, puis ce qui revient à Arnaud</span>
  </div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table mb-0 align-middle">
        <thead>
          <tr>
            <th>Société</th>
            <th class="text-end">Part réelle</th>
            <th class="text-end">Trésorerie</th>
            <th class="text-end">Sa part</th>
            <th class="text-end">Résultat <?= $annee ?></th>
            <th class="text-end">Sa part</th>
            <?php if ($avecBiens): ?>
              <th class="text-end">Biens (sa part)</th>
              <th class="text-end">Restant dû (sa part)</th>
            <?php endif; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($lignes as $l):
            $via = array_map(function ($c) use ($noms) {
                $inter = array_slice($c, 0, -1);
                return $inter ? implode(' → ', array_map(fn($id) => $noms[$id] ?? ('#' . $id), $inter)) : 'en direct';
            }, $l['chemins']);
            $pct = $l['part'] * 100;
          ?>
            <tr>
              <td>
                <a class="row-link" href="<?= lien_societe((int) $l['id']) ?>"><?= h($l['name']) ?></a>
                <?= type_chip($l['type_code'], $l['type_label']) ?>
                <div class="text-muted small">
                  <?= $l['nom_propre'] ? 'En nom propre' : ($via === ['en direct'] ? 'En direct' : 'Via ' . h(implode(' ; ', $via))) ?>
                </div>
              </td>
              <td class="text-end fw-semibold num"><?= pourcent($pct, abs($pct - round($pct)) < 0.05 ? 0 : 1) ?></td>
              <td class="text-end"><?= montant_ou_tiret($l['solde_bancaire'] !== null ? (float) $l['solde_bancaire'] : null) ?></td>
              <td class="text-end fw-semibold"><?= montant_ou_tiret($l['qp_tresorerie']) ?></td>
              <td class="text-end"><?= montant_ou_tiret($l['resultat']) ?></td>
              <td class="text-end fw-semibold"><?= montant_ou_tiret($l['qp_resultat']) ?></td>
              <?php if ($avecBiens): ?>
                <td class="text-end"><?= montant_ou_tiret($l['qp_valeur']) ?></td>
                <td class="text-end"><?= montant_ou_tiret($l['qp_emprunt']) ?></td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          <?php if (!$lignes): ?>
            <tr><td colspan="8" class="text-muted">Aucune société pour ce filtre.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<div class="text-muted small mb-4">
  <p class="mb-1"><strong>Part réelle</strong> : les parts se multiplient le long de la chaîne de détention
    (ex. 100 % d'AD Holding × 34 % de SCI DTL × 75 % de Chez Côme = 25,5 %). Les liens se modifient sur la fiche de chaque société.</p>
  <p class="mb-1"><strong>Résultat estimé</strong> : revenus moins charges suivis dans ADHUB. Les salaires, charges sociales et
    remboursements de prêts n'y sont pas encore : le chiffre est au-dessus de la réalité. Ce n'est pas ce qu'Arnaud perçoit
    (dividendes, rémunération de gérant).</p>
  <p class="mb-0">Les montants d'une holding peuvent déjà contenir ce qu'elle reçoit de ses filiales : la part du résultat d'AD Holding
    peut faire en partie double emploi avec celle des sociétés qu'elle détient.</p>
</div>

<?php endif; ?>

<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
