<?php

require_once __DIR__ . '/../config/db.php';

/**
 * Freine les essais de mots de passe sur la page de connexion (audit sécurité, décembre 2026).
 *
 * Sans ce frein, un robot pouvait essayer des milliers de mots de passe sur un compte :
 * la double authentification bloquait l'entrée, mais le robot apprenait le bon mot de
 * passe (et le titulaire recevait des codes par e-mail en rafale).
 *
 * Deux compteurs, gardés dans de petits fichiers du dossier temporaire (aucune migration) :
 *  - par adresse e-mail : CONNEXION_ECHECS_COMPTE erreurs en CONNEXION_FENETRE_SEC → pause ;
 *  - par adresse IP     : CONNEXION_ECHECS_IP erreurs en CONNEXION_FENETRE_SEC → pause.
 * Une connexion réussie remet à zéro le compteur du compte.
 */

const CONNEXION_FENETRE_SEC   = 900; // 15 minutes
const CONNEXION_ECHECS_COMPTE = 10;
const CONNEXION_ECHECS_IP     = 30;

function connexion_limite_fichier(string $type, string $valeur): string
{
    $conf = config_locale();
    $secret = (string) ($conf['secret'] ?? (get_db_config()['pass'] ?? ''));
    return sys_get_temp_dir() . '/adhub_connexion_' . $type . '_' . hash('sha256', $secret . '|' . $valeur);
}

/** Horodatages des échecs récents (dans la fenêtre) */
function connexion_limite_lire(string $fichier): array
{
    $brut = is_readable($fichier) ? @file_get_contents($fichier) : '';
    $liste = $brut ? json_decode($brut, true) : [];
    if (!is_array($liste)) {
        return [];
    }
    $depuis = time() - CONNEXION_FENETRE_SEC;
    return array_values(array_filter($liste, fn ($t) => is_int($t) && $t > $depuis));
}

/** Clés surveillées pour une tentative : [fichier, plafond] */
function connexion_limite_cles(string $email): array
{
    $cles = [[connexion_limite_fichier('compte', mb_strtolower(trim($email))), CONNEXION_ECHECS_COMPTE]];
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if ($ip !== '') {
        $cles[] = [connexion_limite_fichier('ip', $ip), CONNEXION_ECHECS_IP];
    }
    return $cles;
}

/** Minutes d'attente avant de pouvoir réessayer (0 = autorisé) */
function connexion_attente_minutes(string $email): int
{
    $attente = 0;
    foreach (connexion_limite_cles($email) as [$fichier, $plafond]) {
        $echecs = connexion_limite_lire($fichier);
        if (count($echecs) >= $plafond) {
            $reste = min($echecs) + CONNEXION_FENETRE_SEC - time();
            $attente = max($attente, (int) ceil($reste / 60));
        }
    }
    return $attente;
}

function connexion_noter_echec(string $email): void
{
    foreach (connexion_limite_cles($email) as [$fichier]) {
        $echecs = connexion_limite_lire($fichier);
        $echecs[] = time();
        @file_put_contents($fichier, json_encode($echecs), LOCK_EX);
    }
}

function connexion_noter_reussite(string $email): void
{
    @unlink(connexion_limite_fichier('compte', mb_strtolower(trim($email))));
}
