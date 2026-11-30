<?php
require_once __DIR__ . '/../inc/access.php';
require_once __DIR__ . '/../inc/projects.php';
require_once __DIR__ . '/../inc/periodes.php';
require_once __DIR__ . '/../inc/distributeurs.php';
require_login();

$id = (int) ($_GET['id'] ?? 0);
$project = get_project($id);

if (!$project) {
    http_response_code(404);
    echo "Projet introuvable.";
    exit;
}

require_project_access($id, 'dashboard');

/**
 * Ventes des distributeurs automatiques d'une société (MyPizzaDoor), toutes machines.
 * Pour le dirigeant : combien rapporte le parc, quelles machines et quelles recettes
 * marchent, à quelle heure, et ce qui se perd (périmés, vendus froids, remises).
 */

// --- Période ---------------------------------------------------------------
$aujourdhui = new DateTimeImmutable('today');
$presets = [
    'hier'    => ['Hier', $aujourdhui->modify('-1 day'), $aujourdhui->modify('-1 day')],
    '7j'      => ['7 derniers jours', $aujourdhui->modify('-7 days'), $aujourdhui->modify('-1 day')],
    'mois'    => ['Mois en cours', $aujourdhui->modify('first day of this month'), $aujourdhui],
    'mois_m1' => ['Mois dernier', $aujourdhui->modify('first day of last month'), $aujourdhui->modify('last day of last month')],
    '30j'     => ['30 derniers jours', $aujourdhui->modify('-30 days'), $aujourdhui->modify('-1 day')],
];

$periode = $_GET['periode'] ?? '7j';
$du = $_GET['du'] ?? '';
$au = $_GET['au'] ?? '';
$dateValide = fn($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;

if ($periode === 'perso' && $dateValide($du) && $dateValide($au)) {
    if ($du > $au) {
        [$du, $au] = [$au, $du];
    }
} else {
    if (!isset($presets[$periode])) {
        $periode = '7j';
    }
    $du = $presets[$periode][1]->format('Y-m-d');
    $au = $presets[$periode][2]->format('Y-m-d');
}

// --- Données ---------------------------------------------------------------
$dispo     = distributeurs_disponibles();
$tot       = $dispo ? distributeur_totaux($id, $du, $au) : null;
$n1        = $dispo ? distributeur_totaux_n1($id, $du, $au) : null;
$parJour   = $dispo ? distributeur_par_jour($id, $du, $au) : [];
$machines  = $dispo ? distributeur_par_machine($id, $du, $au) : [];
$produits  = $dispo ? distributeur_produits_periode($id, $du, $au) : [];
$parHeure  = $dispo ? distributeur_par_heure($id, $du, $au) : [];
$semaine   = $dispo ? distributeur_par_jour_semaine($id, $du, $au) : [];
$synchro   = $dispo ? distributeur_derniere_synchro() : null;

$aN1 = $n1 && $n1['ca_ttc'] > 0;
$var = fn(string $k) => $aN1 ? variation((float) $tot[$k], (float) $n1[$k]) : null;
$nb  = fn($v) => number_format((float) $v, 0, ',', "\u{202F}");

const DIST_NOMS_JOURS = [1 => 'Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'];

$avecVentes = $tot && $tot['ventes'] > 0;   // détail des ventes importé ou synchronisé
$nbMachines = count(array_filter($machines, fn($m) => !(int) $m['retire']));
$pageTitle = $project['name'] . ' — Ventes des distributeurs';
require __DIR__ . '/../inc/layout_header.php';
?>

<?= company_header($project, 'analyse',
      can_edit_project($id) ? '<a href="/pages/import_distributeurs.php?id=' . $id . '" class="btn btn-sm btn-dark">Importer des exports MyPizzaDoor</a>' : '',
      $nbMachines ? h($nbMachines . ' distributeur' . ($nbMachines > 1 ? 's' : '') . ' MyPizzaDoor')
                    . ($synchro ? ' · ' . h('mis à jour le ' . date('d/m à H\hi', strtotime($synchro))) : '')
                  : '') ?>

<div class="d-flex flex-wrap gap-2 align-items-center mb-4">
  <ul class="nav nav-pills">
    <?php foreach ($presets as $k => [$lab]): ?>
      <li class="nav-item">
        <a class="nav-link py-1 <?= $periode === $k ? 'active' : '' ?>"
           href="?id=<?= $id ?>&periode=<?= $k ?>"><?= $lab ?></a>
      </li>
    <?php endforeach; ?>
  </ul>
  <form method="get" class="d-flex gap-1 align-items-center ms-md-3 date-range">
    <input type="hidden" name="id" value="<?= $id ?>">
    <input type="hidden" name="periode" value="perso">
    <input type="date" name="du" value="<?= h($du) ?>" class="form-control form-control-sm">
    <span class="text-muted small">au</span>
    <input type="date" name="au" value="<?= h($au) ?>" class="form-control form-control-sm">
    <button class="btn btn-sm btn-dark">OK</button>
  </form>
</div>

<p class="text-muted">
  Du <?= date('d/m/Y', strtotime($du)) ?> au <?= date('d/m/Y', strtotime($au)) ?>
  <?php if ($aN1): ?>
    &middot; comparé au <?= date('d/m/Y', strtotime($n1['du'])) ?> – <?= date('d/m/Y', strtotime($n1['au'])) ?>
  <?php endif; ?>
</p>

<?php if (!$dispo || !$machines): ?>
  <div class="alert alert-secondary">
    Aucun distributeur n'est encore relié à cette société.
    <?php if (is_direction()): ?>
      Ils apparaîtront après la première synchronisation (migration 029 et
      <code>config/distributeurs.local.php</code>).
    <?php endif; ?>
  </div>
<?php elseif ($tot['ca_ttc'] <= 0 && $tot['perimes'] <= 0): ?>
  <div class="alert alert-warning">Aucune vente sur cette période.</div>
<?php else: ?>

<!-- Indicateurs -->
<div class="kpi-grid">
  <?= kpi("Chiffre d'affaires TTC", eur($tot['ca_ttc']), [
        'hero' => true, 'icon' => 'receipt',
        'foot' => delta($var('ca_ttc'), false, 'vs N-1') . '<span>HT ' . eur($tot['ca_ht']) . '</span>',
      ]) ?>
  <?= kpi('CA moyen par jour', eur($tot['jours'] > 0 ? $tot['ca_ttc'] / $tot['jours'] : null), [
        'icon' => 'calendar',
        'foot' => '<span>' . eur($tot['jours'] > 0 && $nbMachines > 0 ? $tot['ca_ttc'] / $tot['jours'] / $nbMachines : null)
                . ' par machine</span>',
      ]) ?>
  <?php if ($tot['ventes'] > 0): ?>
    <?= kpi('Ventes', $nb($tot['ventes']), [
          'icon' => 'users',
          'foot' => delta($var('ventes'), false, 'vs N-1')
                  . '<span>Ticket moyen <strong class="text-body">' . eur($tot['ticket_moyen'], 2) . '</strong></span>',
        ]) ?>
  <?php endif; ?>
  <?= kpi('Produits vendus', $nb($tot['produits']), [
        'icon' => 'utensils',
        'foot' => delta($var('produits'), false, 'vs N-1')
                . ($tot['produits_par_vente'] ? '<span>' . number_format($tot['produits_par_vente'], 2, ',', ' ') . ' par vente</span>'
                   : ($tot['produits'] > 0 ? '<span>Prix moyen <strong class="text-body">' . eur($tot['ca_ttc'] / $tot['produits'], 2) . '</strong></span>' : '')),
      ]) ?>
  <?= kpi('Périmés (pertes)', $nb($tot['perimes']), [
        'icon' => 'alert',
        'foot' => '<span>' . ($tot['perimes_montant'] > 0 ? eur($tot['perimes_montant']) . ' · ' : '')
                . pourcent($tot['produits'] + $tot['perimes'] > 0 ? $tot['perimes'] / ($tot['produits'] + $tot['perimes']) * 100 : null, 1)
                . ' des produits</span>',
      ]) ?>
  <?= kpi('Vendus froids', $nb($tot['froids']), [
        'icon' => 'flame',
        'foot' => '<span>' . pourcent($tot['produits'] > 0 ? $tot['froids'] / $tot['produits'] * 100 : null, 1) . ' des produits vendus</span>',
      ]) ?>
  <?php if ($tot['remises'] > 0): ?>
    <?= kpi('Remises', eur($tot['remises']), [
          'icon' => 'percent',
          'foot' => '<span>' . pourcent($tot['ca_ttc'] + $tot['remises'] > 0 ? $tot['remises'] / ($tot['ca_ttc'] + $tot['remises']) * 100 : null, 1) . ' du CA brut</span>',
        ]) ?>
  <?php endif; ?>
  <?php if ($tot['cb_web'] > 0): ?>
    <?= kpi('Commandes en ligne', eur($tot['cb_web']), [
          'icon' => 'wallet',
          'foot' => '<span>' . pourcent($tot['ca_ttc'] > 0 ? $tot['cb_web'] / $tot['ca_ttc'] * 100 : null, 1) . ' du CA</span>',
        ]) ?>
  <?php endif; ?>
</div>

<!-- CA par jour -->
<?php if (count($parJour) > 1): ?>
<div class="card mb-4">
  <div class="card-header">Chiffre d'affaires jour par jour</div>
  <div class="card-body"><div class="chart-box"><canvas id="chartJours"></canvas></div></div>
</div>
<?php endif; ?>

<!-- Machines -->
<div class="card mb-4">
  <div class="card-header">Par distributeur</div>
  <div class="card-body p-0">
    <div class="table-responsive">
    <table class="table table-sm mb-0">
      <thead>
        <tr>
          <th>Distributeur</th>
          <th class="text-end">CA TTC</th>
          <th class="text-end">Part</th>
          <th class="text-end">CA / jour</th>
          <?php if ($avecVentes): ?>
          <th class="text-end">Ventes</th>
          <th class="text-end">Ticket moyen</th>
          <?php endif; ?>
          <th class="text-end">Prix moyen / produit</th>
          <th class="text-end">Produits</th>
          <th class="text-end">Froids</th>
          <th class="text-end">Périmés</th>
        </tr>
      </thead>
      <tbody>
        <?php $nbJours = max(1, (int) ((strtotime($au) - strtotime($du)) / 86400) + 1);
        foreach ($machines as $m): ?>
          <tr>
            <td>
              <?= h(($m['numero'] ? $m['numero'] . ' – ' : '') . $m['nom']) ?>
              <?php if ((int) $m['retire']): ?><span class="badge text-bg-secondary ms-1">retiré</span><?php endif; ?>
              <?php if ((float) $m['ca_ttc'] <= 0): ?><span class="badge text-bg-warning ms-1">aucune vente</span><?php endif; ?>
            </td>
            <td class="text-end fw-semibold"><?= eur((float) $m['ca_ttc']) ?></td>
            <td class="text-end"><?= pourcent($tot['ca_ttc'] > 0 ? (float) $m['ca_ttc'] / $tot['ca_ttc'] * 100 : null, 1) ?></td>
            <td class="text-end"><?= eur((float) $m['ca_ttc'] / $nbJours) ?></td>
            <?php if ($avecVentes): ?>
            <td class="text-end"><?= (int) $m['ventes'] > 0 ? $nb($m['ventes']) : '—' ?></td>
            <td class="text-end"><?= (int) $m['ventes'] > 0 ? eur((float) $m['ca_avec_ventes'] / (int) $m['ventes'], 2) : '—' ?></td>
            <?php endif; ?>
            <td class="text-end"><?= (int) $m['produits'] > 0 ? eur((float) $m['ca_ttc'] / (int) $m['produits'], 2) : '—' ?></td>
            <td class="text-end"><?= $nb($m['produits']) ?></td>
            <td class="text-end"><?= (int) $m['froids'] ? $nb($m['froids']) : '—' ?></td>
            <td class="text-end<?= (int) $m['perimes'] ? ' text-danger' : '' ?>"><?= (int) $m['perimes'] ? $nb($m['perimes']) : '—' ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr class="fw-semibold">
          <td>Total</td>
          <td class="text-end"><?= eur($tot['ca_ttc']) ?></td>
          <td></td>
          <td class="text-end"><?= eur($tot['ca_ttc'] / $nbJours) ?></td>
          <?php if ($avecVentes): ?>
          <td class="text-end"><?= $tot['ventes'] > 0 ? $nb($tot['ventes']) : '—' ?></td>
          <td class="text-end"><?= eur($tot['ticket_moyen'], 2) ?></td>
          <?php endif; ?>
          <td class="text-end"><?= $tot['produits'] > 0 ? eur($tot['ca_ttc'] / $tot['produits'], 2) : '—' ?></td>
          <td class="text-end"><?= $nb($tot['produits']) ?></td>
          <td class="text-end"><?= $nb($tot['froids']) ?></td>
          <td class="text-end"><?= $nb($tot['perimes']) ?></td>
        </tr>
      </tfoot>
    </table>
    </div>
  </div>
</div>

<div class="row g-3 mb-4">
  <!-- Heures -->
  <?php if ($parHeure): ?>
  <div class="col-lg-8">
    <div class="card h-100">
      <div class="card-header">Ventes par heure</div>
      <div class="card-body"><div class="chart-box sm"><canvas id="chartHeures"></canvas></div></div>
    </div>
  </div>
  <?php endif; ?>
  <!-- Jours de la semaine -->
  <?php if (count($semaine) > 1): ?>
  <div class="col-lg-4">
    <div class="card h-100">
      <div class="card-header">Moyenne par jour de la semaine</div>
      <div class="card-body p-0">
        <table class="table table-sm mb-0">
          <thead><tr><th>Jour</th><th class="text-end">CA moyen</th><th class="text-end">Ventes</th></tr></thead>
          <tbody>
            <?php foreach ($semaine as $j): ?>
              <tr>
                <td><?= DIST_NOMS_JOURS[(int) $j['jour_semaine']] ?></td>
                <td class="text-end"><?= eur((float) $j['ca_moyen']) ?></td>
                <td class="text-end"><?= (float) $j['ventes_moyennes'] > 0 ? $nb($j['ventes_moyennes']) : '—' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
  <?php endif; ?>
</div>

<!-- Produits -->
<?php if ($produits):
  $totVendus = array_sum(array_map(fn($p) => (int) $p['vendus'], $produits)); ?>
<div class="card mb-4">
  <div class="card-header">Recettes</div>
  <div class="card-body p-0">
    <div class="table-responsive">
    <table class="table table-sm mb-0">
      <thead>
        <tr>
          <th>Produit</th>
          <th class="text-end">Vendus</th>
          <th class="text-end">Part</th>
          <th class="text-end">dont froids</th>
          <th class="text-end">Périmés</th>
          <th class="text-end">Taux de perte</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($produits as $p):
          $v = (int) $p['vendus']; $pe = (int) $p['perimes']; ?>
          <tr>
            <td><?= h($p['produit']) ?></td>
            <td class="text-end fw-semibold"><?= $nb($v) ?></td>
            <td class="text-end"><?= pourcent($totVendus > 0 ? $v / $totVendus * 100 : null, 1) ?></td>
            <td class="text-end"><?= (int) $p['froids'] ? $nb($p['froids']) : '—' ?></td>
            <td class="text-end<?= $pe ? ' text-danger' : '' ?>"><?= $pe ? $nb($pe) : '—' ?></td>
            <td class="text-end"><?= $v + $pe > 0 && $pe ? pourcent($pe / ($v + $pe) * 100, 1) : '—' ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <div class="small text-muted p-2">
      Froids : vendus sans être réchauffés. Périmés : jetés par la machine en fin de vie.
      Taux de perte = périmés ÷ (vendus + périmés).
    </div>
  </div>
</div>
<?php endif; ?>

<?php if (count($parJour) > 1 || $parHeure): ?>
<script>
<?php if (count($parJour) > 1): ?>
new Chart(document.getElementById('chartJours'), {
  type: 'bar',
  data: {
    labels: <?= json_encode(array_map(fn($j) => date('d/m', strtotime($j['jour'])), $parJour)) ?>,
    datasets: [{ label: 'CA TTC', data: <?= json_encode(array_map(fn($j) => (float) $j['ca_ttc'], $parJour)) ?>,
                 backgroundColor: ADHUB.colors.blue, maxBarThickness: 26 }]
  },
  options: { plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (x) { return ' ' + ADHUB.eur(x.raw); } } } },
             scales: { x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkipPadding: 12 } },
                       y: { beginAtZero: true, ticks: { callback: function (v) { return ADHUB.eurShort(v); } } } } }
});
<?php endif; ?>

<?php if ($parHeure):
  $heures = array_fill(0, 24, 0.0);
  foreach ($parHeure as $hr) { $heures[(int) $hr['heure']] = (float) $hr['ttc']; } ?>
new Chart(document.getElementById('chartHeures'), {
  type: 'bar',
  data: {
    labels: <?= json_encode(array_map(fn($x) => $x . 'h', range(0, 23))) ?>,
    datasets: [{ label: 'CA TTC', data: <?= json_encode(array_values($heures)) ?>,
                 backgroundColor: ADHUB.colors.gold, maxBarThickness: 34 }]
  },
  options: { plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (x) { return ' ' + ADHUB.eur(x.raw); } } } },
             scales: { x: { grid: { display: false } }, y: { beginAtZero: true, ticks: { callback: function (v) { return ADHUB.eurShort(v); } } } } }
});
<?php endif; ?>
</script>
<?php endif; ?>

<?php endif; ?>

<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
