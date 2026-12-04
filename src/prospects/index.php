<?php
/**
 * Page du CRM prospects (onglet « Prospects »). Connexion ADHUB obligatoire,
 * réservée aux comptes de PROSPECTS_ACCES (inc/prospects.php).
 */
require_once __DIR__ . '/../inc/prospects.php';
require_login();
if (!voit_prospects()) {
    http_response_code(403);
    exit('Accès refusé.');
}
// Crée la clé de chiffrement dès la première ouverture (config/crm_cle.local.php),
// pour qu'elle puisse être sauvegardée avant la saisie des premières fiches.
try {
    prospects_cle();
} catch (Throwable $e) {
    error_log('[crm-prospects] ' . $e->getMessage());
}
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=utf-8');
readfile(__DIR__ . '/page.html');
