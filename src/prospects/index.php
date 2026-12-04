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
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=utf-8');
readfile(__DIR__ . '/page.html');
