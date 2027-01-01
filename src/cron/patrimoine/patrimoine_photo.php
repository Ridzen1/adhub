<?php
/**
 * Patrimoine personnel d'Arnaud : cours crypto du jour puis photo du patrimoine net.
 *
 * Usage :
 *   php cron/patrimoine/patrimoine_photo.php          met à jour les crypto « cours auto » et prend la photo du jour
 *   php cron/patrimoine/patrimoine_photo.php --test   affiche la synthèse sans rien écrire
 *
 * Cron (tous les jours à 7h15, après les synchros Qalimo de 6h30/6h45) :
 *   15 7 * * * php ~/adhub.fr/cron/patrimoine/patrimoine_photo.php >> ~/logs/patrimoine.log 2>&1
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
date_default_timezone_set('Europe/Paris');

require_once __DIR__ . '/../../inc/patrimoine_perso.php';

$test = in_array('--test', $argv, true);
$t0   = date('Y-m-d H:i:s');

if (!patrimoine_perso_pret()) {
    fwrite(STDERR, "[$t0] Tables absentes : passez la migration 033_patrimoine_personnel.sql.\n");
    exit(1);
}

if (!$test) {
    try {
        $maj = patrimoine_maj_cours_crypto();
        echo "[$t0] Cours crypto : " . count($maj) . " ligne(s) revalorisée(s).\n";
    } catch (Throwable $e) {
        // On garde les dernières valeurs connues et on prend quand même la photo
        echo "[$t0] " . $e->getMessage() . "\n";
    }
}

$s = patrimoine_synthese();
printf("[%s] Actifs perso %.2f €, dettes %.2f €, part des sociétés %.2f €, net %.2f €\n",
    $t0, $s['actifs_perso'], $s['dettes_perso'], $s['parts_societes'], $s['net']);
foreach ($s['par_categorie'] as $cat => $v) {
    printf("    %-28s %12.2f €\n", $cat === 'societes' ? 'Part des sociétés' : patrimoine_categorie_libelle($cat), $v);
}

if (!$test) {
    patrimoine_prendre_photo($s);
    echo "[$t0] Photo du " . date('d/m/Y') . " enregistrée.\n";
}
