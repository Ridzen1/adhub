# Tableau de bord multi-sociétés — démarrage local

## Prérequis
Docker Desktop (ou Docker Engine + Docker Compose) installé.

## Lancer le projet

```bash
docker compose up
```

Puis ouvrir :
- **http://localhost:8080** → l'application (page de test qui liste les types de projets et les projets)
- **http://localhost:8081** → Adminer (interface web pour voir les tables). Se connecter avec :
  - Système : MySQL
  - Serveur : `db`
  - Utilisateur : `root`
  - Mot de passe : `root`
  - Base de données : `dashboard`

Au premier démarrage, le fichier `database/schema.sql` est exécuté automatiquement et crée les tables `project_types`, `projects`, `project_links`, avec quelques données de démonstration.

## Arrêter le projet

```bash
docker compose down
```

Pour repartir d'une base vide (efface les données) :

```bash
docker compose down -v
rm -rf data
```

## Structure

```
src/config/db.php     → connexion PDO
src/inc/projects.php  → fonctions de la brique générique "projet"
src/pages/index.php   → page de test
database/schema.sql   → schéma + données de démo
```

## Interface

- Navigation en haut (plus de menu latéral) : vue d'ensemble, sélecteur de société avec recherche
  (taper un nom puis Entrée), menu Administration (direction) et menu du compte.
- Chaque société a ses onglets : tableau de bord, analyse des ventes, évolution, saisie, charges,
  documents, fiche. Seuls les onglets autorisés pour l'utilisateur s'affichent.
- Thème : `src/assets/adhub.css` (couleurs en variables en haut du fichier), réglages des graphiques
  et recherche du menu : `src/assets/adhub.js`. Briques d'affichage partagées (montants, variations,
  tuiles d'indicateurs, en-tête société) : `src/inc/ui.php`. Indicateurs consolidés : `src/inc/indicateurs.php`.
- Bootstrap 5.3.3, Chart.js 4.4.1 et la police Inter sont servis depuis `src/assets/` : plus aucun
  appel à un CDN, la page s'affiche même si un CDN est bloqué ou lent.

## Appliquer une migration

Le premier démarrage a déjà exécuté `database/schema.sql`. Pour les fichiers de migration suivants (ex. `002_financial_entries.sql`), la base tourne déjà donc ils ne s'exécutent pas tout seuls. Deux façons de les appliquer :

**Option 1 — en une commande**, depuis le dossier du projet :
```bash
docker compose exec -T db mysql -uroot -proot dashboard < database/002_financial_entries.sql
```

**Option 2 — via Adminer** (http://localhost:8081, connexion : serveur `db`, utilisateur `root`, mot de passe `root`, base `dashboard`) : onglet **Requête SQL**, coller le contenu du fichier, exécuter.

## Comptes utilisateurs

Après avoir appliqué `004_users_access.sql`, connecte-toi avec :

- **Email** : `arnaud@example.com`
- **Mot de passe** : `Admin2026!`

**À faire dès la première connexion** : va dans « Mon compte » et change ce mot de passe. Change aussi l'email dans la table `users` via Adminer pour mettre la vraie adresse d'Arnaud.

### Comment fonctionnent les accès

- Le rôle **Direction** voit toutes les sociétés automatiquement, plus la vue globale et l'administration. Aucun accès à attribuer manuellement.
- Tous les autres rôles ne voient **que** les sociétés explicitement attribuées dans « Utilisateurs ». Sans attribution, un compte ne voit rien.
- Chaque accès a un **droit** (lecture seule / lecture + modification) et une **portée** (tout, dashboard seulement, documents seulement).

### Tester le cloisonnement

1. Crée un utilisateur avec le rôle « Associé ».
2. Donne-lui accès à une seule société.
3. Déconnecte-toi, reconnecte-toi avec ce compte : il ne doit voir que cette société, et la vue globale ne doit pas apparaître dans le menu.
4. Essaie d'ouvrir directement l'URL d'une autre société (`/pages/project_dashboard.php?id=X`) : tu dois obtenir « Vous n'avez pas accès à cette société ».

L'étape 4 est la plus importante — c'est elle qui vérifie que le cloisonnement est réel et pas seulement visuel.

## Documents

Après avoir appliqué `005_documents.sql`, chaque société dispose d'une page Documents
(`/pages/project_documents.php?id=X`, accessible depuis le bouton « Documents » sur le dashboard ou la fiche).

- Chaque **catégorie** correspond à un dossier OneDrive : on renseigne son lien, l'outil ne stocke aucun fichier.
- Les catégories SCI sont pré-créées : Juridique, Compta, Notaire, Prévisionnel & Analyse, Devis, Plan & Diagnostique.
- Les catégories restaurants sont pré-remplies avec une proposition **à confirmer avec les équipes** — elles sont modifiables directement dans l'interface.
- Une catégorie peut être marquée **sensible** (RH, données personnelles) pour la repérer visuellement.

### Journalisation

Toute ouverture de dossier passe par `open_document.php`, qui vérifie les droits **avant** de révéler l'URL OneDrive, puis enregistre l'accès. La direction consulte l'historique via « Journal des accès ».

Limite à connaître : l'outil trace l'ouverture du lien depuis l'application. Ce qui se passe ensuite sur OneDrive (téléchargement, retransmission du lien) n'est pas visible ici — c'est à régler dans les paramètres de partage OneDrive.

## Saisie quotidienne (restaurants)

Après avoir appliqué `006_daily_entries.sql`, les sociétés de type « Restauration - Exploitation »
affichent un bouton **Saisie quotidienne** sur leur dashboard.

- Formulaire volontairement minimal : date, CA TTC, couverts. Le **ticket moyen se calcule** (CA / couverts), il n'est jamais stocké — comme ça une correction du CA ou des couverts reste toujours cohérente.
- Une seule ligne par restaurant et par jour : ressaisir une date déjà remplie **corrige** la valeur au lieu d'en créer une deuxième.
- La date est pré-remplie sur la veille si elle n'est pas encore saisie (cas le plus fréquent le matin).
- Les **jours manquants** du mois sont signalés. Pour un jour de fermeture, saisir 0 pour le marquer comme traité — l'outil ne peut pas deviner la différence entre « fermé » et « oublié ».
- Le dashboard du restaurant affiche : CA du jour, couverts, ticket moyen, cumul du mois, et un graphique des 7 derniers jours saisis.

### Prêt pour l'automatisation

La table `daily_entries` porte une colonne `source` (`manuel` / `email` / `api`). Les trois canaux
écrivent au même endroit, donc brancher plus tard l'import de fichier ou l'API Popina ne demandera
**aucun changement du dashboard** — juste un script qui appelle `upsert_daily_entry()` avec la bonne
valeur de `source`.

## Vue globale (refonte)

`007_mdb_et_kpi.sql` aligne l'application sur ce qui a été présenté à Arnaud :

- **Nouveau type « Marchand de biens »** (MDB), qui n'existait pas en base.
- **Trois familles** dans la vue globale, chacune avec ses propres colonnes :
  - *Immobilier locatif* → solde du compte bancaire · taux d'occupation en fraction (« 4/5 logements loués », pas de pourcentage)
  - *Restaurants* → trésorerie · CA du mois (calculé depuis les saisies quotidiennes)
  - *Marchands de biens* → trésorerie · nombre d'affaires en cours
- Une quatrième section **Autres structures** récupère les sociétés qui n'entrent dans aucune des trois (holding, nom propre). Elles restent visibles plutôt que d'être masquées.
- Les indicateurs se saisissent sur la fiche société, bloc « Indicateurs de pilotage ».
- Un solde arrêté à plus de 30 jours est marqué **ancien** dans la vue globale.

### Sociétés créées

Les sociétés relevées dans Pennylane sont insérées automatiquement (sans doublon avec les données de démonstration). **Quatre types sont déduits, pas certains** — voir les commentaires en fin de `007_mdb_et_kpi.sql` : `ARNAUD DUVIVIER`, `DU GENERAL DE GAULLE`, `JAURES`, ainsi que le classement de `ALD IMMO` et `DLM` en MDB. Le type se corrige depuis la fiche société, sans migration.

Les soldes et taux d'occupation insérés sont des **valeurs de démonstration**, à remplacer par les vrais chiffres.

## Double authentification (2FA)

Migration `012_double_authentification.sql`. Code à 6 chiffres d'une application d'authentification
(Google Authenticator, Microsoft Authenticator, 1Password, Bitwarden…), demandé après le mot de passe.

- **Activation** : menu du compte → *Double authentification* : QR code (dessiné dans le navigateur,
  le secret ne sort pas d'ADHUB) ou clé à saisir, puis confirmation par un premier code.
  10 **codes de secours** à usage unique sont alors affichés une seule fois (copier, télécharger, imprimer).
- **Obligatoire pour la direction** (`TOTP_ROLES_OBLIGATOIRES` dans `src/inc/double_auth.php`) :
  à sa prochaine connexion, un compte direction sans 2FA est conduit à l'activation et ne peut rien
  ouvrir d'autre avant. Facultative pour les autres rôles.
- **Sécurité** : un code ne sert qu'une fois (anti-rejeu), tolérance de ± 30 s, 5 essais par connexion,
  blocage de 15 min après 8 codes faux, seule une empreinte des codes de secours est stockée.
- **Téléphone perdu** : se connecter avec un code de secours, puis *Changer de téléphone*. Sans code
  de secours : un autre compte direction clique *Réinitialiser la 2FA* dans *Utilisateurs et accès*.
  En dernier recours (seul compte direction) : `UPDATE users SET totp_enabled = 0 WHERE email = '…';` via Adminer/phpMyAdmin.
- L'heure du serveur doit être juste (c'est le cas sur o2switch) : les codes dépendent de l'heure.

## Charges fixes et dates anniversaires

`008_charges_fixes.sql` ajoute le suivi des charges récurrentes, accessible via le bouton
**Charges** sur le dashboard de chaque société.

L'intérêt n'est pas de lister des montants, c'est de **prévenir avant la date limite de résiliation** :
un contrat à reconduction tacite se renouvelle tout seul si personne n'a résilié dans le délai de préavis.

- On saisit la **prochaine échéance connue** et la **fréquence** ; toutes les échéances suivantes se calculent automatiquement (le cas « 31 du mois » est géré : 31 janvier + 1 mois → 28/29 février, pas le 3 mars).
- Le champ **préavis en jours** déclenche les alertes. À 0, aucune surveillance.
- Trois niveaux : *préavis dépassé* (rouge, le contrat va se reconduire), *à résilier sous 30 jours* (rouge), *préavis dans moins de 90 jours* (orange).
- Les montants sont **annualisés** pour être comparables entre eux — 95 €/mois et 480 €/an s'additionnent correctement.
- Une charge peut être **désactivée** plutôt que supprimée, pour garder l'historique d'un contrat résilié.

Les alertes urgentes de **toutes les sociétés** remontent en haut de la vue globale d'Arnaud, avec un lien direct vers la charge concernée.

## Vues J-1 / hebdo / mensuel

Bouton **Évolution** sur le dashboard d'un restaurant (`pages/evolution.php`). Trois onglets :
hier, semaine en cours, mois en cours — chacun comparé à l'année précédente.

Aucune migration : la page s'appuie sur `daily_entries`, déjà en place.

### Comment la comparaison N-1 est calculée

Pour les vues **hier** et **semaine**, la référence est prise **364 jours plus tôt** (52 semaines
pile), et non à la même date. Raison : dans un restaurant, le jour de la semaine pèse plus que la
date. Le 7 août 2026 est un vendredi, le 7 août 2025 un jeudi — les comparer fausserait la lecture.
Reculer de 364 jours conserve toujours le jour de la semaine, au prix d'un décalage d'un seul jour
dans le calendrier.

Pour la vue **mois**, on compare au vrai mois calendaire de l'an dernier (août contre août), mais
**tronqué au même nombre de jours écoulés** : comparer 7 jours de août 2026 à 31 jours de août 2025
afficherait une chute spectaculaire et fausse.

### Garde-fous

- Si la période N-1 ne contient aucune saisie, les comparaisons sont **masquées** plutôt qu'affichées à 0 %.
- Une variation à partir de zéro n'affiche pas de pourcentage (« +100 % » à partir de rien n'a pas de sens).
- La méthode employée est rappelée en bas de page, pour qu'un lecteur sache ce qu'il compare.

## Import des rapports de caisse

`009_rapport_caisse.sql` ajoute les champs du rapport quotidien reçu par courriel.
Page **Importer un rapport**, depuis la saisie quotidienne : on colle le texte du courriel,
on vérifie ce qui a été lu, on enregistre.

### Vocabulaire

Le rapport de caisse distingue deux notions que l'outil reprend telles quelles, pour que les
chiffres portent le même nom des deux côtés :

- **Panier moyen** = CA / couvert (recalculé par l'outil et recoupé avec la valeur annoncée)
- **Ticket moyen** = CA / addition (fourni par la caisse, non recalculable)

Sont également repris : CA HT, remises, offerts, corrections après envoi en cuisine, et la
répartition **solide / liquide** issue du tableau des ventes. Les catégories inconnues ne sont pas
rangées arbitrairement : elles sont signalées à l'import.

### Journées atypiques

Le rapport ne couvre que les **services clôturés en caisse**. Un service oublié produit une journée
vide ou partielle, que la journée suivante peut absorber. L'historique signale donc les journées
dont le CA s'écarte fortement de la médiane du **même jour de la semaine** (au moins trois
références nécessaires) : CA nul, moitié moins, ou 1,8 fois plus.

L'outil **signale sans corriger** : il ne peut pas distinguer un oubli de clôture d'une mauvaise
journée ou d'un jour de fermeture. La décision reste humaine.

## Import de l'export L'Addition « Détails par service »

Pour un restaurant sur L'Addition dont on n'a pas les identifiants (ex. le Valentino), la
direction exporte depuis le back-office L'Addition le fichier Excel « Détails par service »
et le dépose dans Saisie quotidienne → **Importer un export L'Addition**
(`pages/import_laddition.php`, code dans `inc/export_laddition.php`).

- Une ligne de l'export = une clôture de caisse ; la journée retenue est celle de l'ouverture
  du service. Plusieurs clôtures le même jour sont additionnées.
- Chaque journée alimente `daily_entries` (source `email`) : CA TTC/HT, couverts, remises,
  offerts, ticket moyen par addition (CA / commandes), solide, liquide (alcool + sans alcool).
- Services marqués « test » et clôtures à 0 € ignorés. Un aperçu est montré avant d'écrire.
- Ré-importer une période met les journées à jour ; une journée saisie à la main est conservée
  sauf si la case « Remplacer aussi les journées saisies à la main » est cochée.
- La synchro caisse automatique (source `api`) n'écrase pas ces journées.
- Aucune migration nécessaire.

## Caisses : synchronisation L'Addition et Popina

En attendant les clés API officielles, deux scripts se connectent chaque nuit aux back-offices
avec l'identifiant et le mot de passe du restaurant, récupèrent le détail des ventes et
remplissent la **saisie quotidienne** (source `api`, sans jamais écraser une saisie manuelle).
Le détail reste stocké pour la page **Analyse des ventes** (bouton sur le dashboard d'une société).

Ce que la page montre au dirigeant : CA TTC/HT et variation N-1, couverts, panier et ticket moyens,
part solide / liquide, CA par jour et par heure, midi / soir, jours de la semaine, catégories,
top et flop produits, salles, TVA, et pour Popina seulement : encaissements, serveurs, pourboires,
offerts et annulations (et, pour L'Addition depuis la migration 025, couverts, serveurs, encaissements et offerts).

### Installation

1. Appliquer la migration : `database/011_caisses.sql`.
2. Copier `src/config/caisses.local.php.exemple` en `config/caisses.local.php` (à côté de
   `config.local.php`, `chmod 600`, jamais versionné) et remplir les comptes. La clé
   `etablissements` relie chaque n° d'établissement de la caisse à l'id de la société dans ADHUB.
3. Vérifier la connexion et lire les n° d'établissement :
   `php cron/caisses/test_reel_laddition.php` et `php cron/caisses/test_reel_popina.php`.
4. Lancer une première reprise : `php cron/caisses/popina_sync.php 2026-10-01 2026-10-24`
   (idem `laddition_sync.php`). Ajouter `--force` pour remplacer des saisies non automatiques.
5. Menu **Caisses** (direction) : classer les nouvelles catégories en solide / liquide / autre.
6. Tâches cron cPanel (sans date, le script reprend les 3 derniers jours, jusqu'à la veille :
   une nuit manquée se rattrape donc toute seule) :

```
30 5 * * * /usr/local/bin/php ~/adhub.fr/cron/caisses/laddition_sync.php >/dev/null 2>&1
40 5 * * * /usr/local/bin/php ~/adhub.fr/cron/caisses/popina_sync.php >/dev/null 2>&1
```

Une journée de L'Addition va jusqu'à 5 h le lendemain (`CAISSE_HEURE_BASCULE`), d'où un passage à 5 h 30.

**Popina, caisse rouverte le soir** : Popina range un Z au jour de son ouverture. Si l'équipe
ferme le Z puis rouvre la caisse avant minuit (ex. 14/11 à 23 h 40), tout le service du lendemain
était compté au 14 et le 15 restait vide. Depuis la PR « Popina : ranger chaque caisse au jour de
ses ventes », chaque Z est rangé au jour où il a réellement vendu (jour des tickets, coupé à 5 h) ;
le journal l'indique par « ↪ caisse ouverte le … : ventes du … ». Pour corriger une période déjà
importée, relancer la synchro en commençant la veille du jour vide
(`php cron/caisses/popina_sync.php 2026-11-14 2026-11-15`).

**Popina, Z fermé après la fenêtre de 3 jours** : Popina ne donne un Z qu'une fois la caisse
fermée, et le range au jour de son ouverture. Une caisse rouverte le vendredi soir et fermée le
lundi soir (restaurant fermé le week-end) n'apparaît donc qu'à l'export du vendredi, que la
synchro de nuit ne relisait plus : le service du lundi n'était jamais importé. Sans date, le script
demande maintenant aussi un export Comptabilité des 31 derniers jours (`POPINA_JOURS_CONTROLE`) et
reprend chaque journée dont le Z manque en base ou n'a plus le même montant (journal :
« Z du … absent ou modifié depuis l'import, journée reprise »).

**L'Addition depuis le 20/11/2026** : l'ancienne route `reporting-api…/dataExport/getOrderLines/`
a été supprimée par L'Addition (erreur 404). Le script se connecte toujours avec les mêmes
identifiants, puis télécharge l'export Excel « Lignes de ventes » du nouveau reporting
(`data.laddition.com/scripts/reporting/v1/SalesDocumentLines.php`, feuille `SalesDocumentLines`).
Les lignes d'une période sont remplacées à chaque passage, et les catégories nouvelles sont
classées solide / liquide d'après la typologie de L'Addition (un classement déjà fait reste).

Le même export contient les tickets : avec la migration `database/025_laddition_tickets.sql`,
le script garde aussi les couverts, le serveur, la table, les remises, les offerts et les moyens
de paiement (tables `laddition_tickets`, `laddition_paiements`). Le dashboard reçoit alors couverts,
ticket moyen, remises et offerts ; la page Analyse des ventes affiche serveurs, encaissements et
offerts comme pour Popina. Pour l'historique, relancer la synchro sur la période voulue.
Les scripts sont idempotents : les relancer sur une période ne crée pas de doublon.
Chaque passage est tracé dans `sync_runs` et visible dans le menu **Caisses**.

### Z quotidien L'Addition reçu par courriel (Valentino)

Chaque nuit, L'Addition envoie « Votre Z quotidien (Valentino | date) » à `contact@ad-hub.fr`.
`cron/caisses/z_quotidien_mail.php` lit ce courriel directement dans la boîte o2switch
(fichiers `~/mail/ad-hub.fr/contact`, aucun mot de passe, courriels laissés en place) et :

- écrit la journée dans la saisie quotidienne (source `email`) : CA TTC/HT, couverts, remises,
  offerts, ticket moyen, corrections cuisine, part solide / liquide ;
- garde les ventes par produit (table `laddition_z_ventes`) pour la page **Analyse des ventes** :
  catégories, top / flop produits, solide / liquide, TVA (pas d'heure, de salle ni de serveur dans le Z).

Une journée saisie à la main est conservée (`--force` pour la remplacer). Le restaurant est
trouvé par son nom (« Valentino » → SAS LE VALENTINO, la SCI est écartée) ; sinon
`'z_quotidien' => ['Valentino' => ID]` dans `config/caisses.local.php`.

Installation : migration `database/024_z_quotidien_laddition.sql`, puis
`php cron/caisses/z_quotidien_mail.php --test` (lit sans écrire), puis `--jours=60` pour reprendre
les Z encore dans la boîte, puis la tâche cron :

```
15 6 * * * /usr/local/bin/php ~/adhub.fr/cron/caisses/z_quotidien_mail.php >/dev/null 2>&1
```

Sans date, le script relit les courriels des 45 derniers jours et passe ceux déjà importés : une
nuit sans cron, ou un Z arrivé en retard, se rattrape au passage suivant. Un sujet encodé
(`=?UTF-8?Q?…?=`) et un Z sans ligne « Couvert(s) » (0 couvert) sont acceptés.

Chaque passage est tracé dans le menu **Caisses**. Un `.eml` enregistré s'importe aussi :
`php cron/caisses/z_quotidien_mail.php fichier.eml`.

### Limites

Ces back-offices n'ont pas d'API publique : un changement de leur site peut casser la
synchronisation (l'erreur apparaît alors dans le menu **Caisses**). Dès que les clés officielles
arrivent, `cron/sync_api.php` prend le relais.

### Tester sans les vrais comptes

`mock/` contient deux faux serveurs :
`php -S 127.0.0.1:8099 mock/laddition/router.php` et `php -S 127.0.0.1:8098 mock/popina/router.php`,
à pointer depuis un `caisses.local.php` de test (comptes `bellevue@test.fr` / `test123` et
`come@test.fr` / `popina123`).

## Distributeurs automatiques : synchronisation MyPizzaDoor

Les distributeurs (pizzas, paninis, tacos, burritos) sont gérés sur le back-office MyPizzaDoor
(https://prod.mypizzadoor-pro.com, éditeur Adial). Il n'y a pas d'API publique : le script
`src/cron/distributeurs/mypizzadoor_sync.php` se connecte avec les identifiants du back-office et lit
le même serveur de données que le site (`gdp.api.prod.adial-services.com`).

Chaque nuit, pour chaque compte et chaque machine :
- ventes consolidées du jour : CA TTC et HT, remises, CB sur la machine / CB en ligne, produits
  vendus par recette, vendus froids, périmés et invendus (tables `distributeur_jours`, `distributeur_produits`) ;
- détail des ventes à la minute (table `distributeur_ventes`) : ventes par heure, ticket moyen.

Toutes les machines d'une société (même venues de plusieurs comptes) sont additionnées dans
`daily_entries` (source `api`, « couverts » = nombre de ventes) : tableau de bord, évolution et
objectifs fonctionnent sans changement. L'onglet « Ventes des distributeurs » remplace « Analyse des
ventes » pour ces sociétés (`pages/analyse_distributeurs.php`).

### Installation
1. Passer la migration `database/029_distributeurs.sql`.
2. Copier `src/config/distributeurs.local.php.exemple` en `distributeurs.local.php` (droits 600),
   un bloc par compte MyPizzaDoor avec l'id de la société ADHUB (`project_id`).
3. Charger l'historique : `php ~/adhub.fr/cron/distributeurs/mypizzadoor_sync.php 2026-01-01 2026-11-29`.
4. Cron quotidien :
   `45 5 * * * /usr/local/bin/php ~/adhub.fr/cron/distributeurs/mypizzadoor_sync.php >/dev/null 2>&1`
   (sans date : les 3 derniers jours, une nuit manquée se rattrape seule).

### Import des exports Excel (en attendant l'accès Adial)
Le serveur Adial refuse les connexions qui ne viennent pas de son site (HTTP 403 « unidentified
request origin ») : tant qu'Adial n'a pas ouvert d'accès, les ventes se chargent à partir des fichiers
« Télécharger » du back-office, dans Saisie quotidienne → « Importer MyPizzaDoor »
(`pages/import_distributeurs.php`). Exports reconnus d'après leurs en-têtes : Ventes générales
(affichage Chiffre d'affaires, puis Produits, avec « Détail par distributeur ») et, en option, Ventes
détaillées (heures et ticket moyen). Les machines sont retrouvées par leur nom dans la société.

### Tester sans les vrais comptes
`php -S 127.0.0.1:8098 mock/mypizzadoor/router.php`, puis une config avec
`'mypizzadoor_api' => 'http://127.0.0.1:8098/'` et le compte `pizzas@test.fr` / `test123`
(variable `DISTRIBUTEURS_CONFIG` pour pointer vers cette config).

## Comptabilité : import Pennylane

> **Abandonné le 28/11/2026** : l'onglet Comptabilité et le menu Import Pennylane sont retirés
> (anciens liens redirigés vers Banque / Trésorerie). Banque, trésorerie et charges viennent de Qalimo.
> Les données Pennylane déjà importées restent en base ; le code d'import reste dans `inc/pennylane.php`.

Pas de connexion automatique à Pennylane : la direction exporte les données à la main et les dépose
dans **Administration → Import Pennylane** (migration `013_pennylane.sql`).

- Le fichier Excel doit contenir les feuilles « Factures fournisseurs », « Factures clients » et
  « Transactions bancaires ». Les colonnes sont repérées par leur titre.
- Chaque ligne est reconnue par son identifiant Pennylane : réimporter un export plus récent met à
  jour sans doublon. Le script SQL généré avec l'export peut aussi être passé dans phpMyAdmin.
- Chaque société Pennylane est reliée à une société ADHUB. Les noms évidents le sont d'office ;
  les noms ambigus restent à choisir sur la page d'import.
- Une société reliée gagne un onglet **Comptabilité** : fournisseurs à payer (dont échus), achats HT,
  flux bancaires, opérations à justifier, principaux fournisseurs, factures ouvertes.
  La vue d'ensemble affiche le total à payer et les sociétés avec des factures échues.
- **Restaurants** : l'onglet Comptabilité ne montre que les principaux fournisseurs (plus les comptes et
  la banque s'il y en a), sans aucune facture à payer ou en retard ; la vue d'ensemble les exclut du total
  à payer. Les achats fournisseurs n'entrent pas dans leurs charges mensuelles (saisie à la main possible).
  Si le script « Fournisseurs des restaurants » de l'export a été passé (table `pennylane_fournisseurs`),
  la liste montre tous les fournisseurs de l'annuaire, avec le TTC facturé quand les factures sont là.
  Ne pas passer `019_sans_factures_fournisseurs_restaurants.sql` : elle effaçait les factures, ce qui
  supprimait aussi la liste des fournisseurs (fichier gardé vide).

## Immobilier : synchronisation Qalimo

Les SCI sont gérées dans Qalimo (gestion locative). `cron/qalimo/qalimo_sync.php` lit chaque nuit
son API officielle, **en lecture seule** (GET uniquement) : profils bailleurs, biens actifs, baux
actifs et écritures de chaque bail. Migration : `database/018_qalimo.sql`.

- Chaque profil bailleur est relié à la société ADHUB du même nom (même rapprochement que Pennylane,
  restaurants exclus : « SCI VALENTINO » → SCI LE VALENTINO). Une correspondance peut être forcée
  dans `societes` de la config, un profil écarté dans `ignorer`.
- La synchro met à jour `lots_total` / `lots_loues` des sociétés reliées : la vue d'ensemble et le
  tableau de bord n'ont plus à être remplis à la main. Un lot = un bien actif, loué s'il a un bail actif.
- Le tableau de bord d'une société reliée gagne un bloc **Immobilier** : occupation, loyers appelés
  et encaissés du mois, impayés, prochaine échéance de bail, liste des biens, loyers sur 12 mois.
  La vue d'ensemble affiche le total des impayés.
- Convention Qalimo : appel négatif, paiement positif. Le solde d'un locataire = somme de ses
  écritures hors dépôt de garantie (`appel_dg`, `paiement_dg`) ; négatif = impayé.

### Installation

1. Passer `database/018_qalimo.sql`.
2. Copier `src/config/qalimo.local.php.exemple` en `config/qalimo.local.php` (`chmod 600`, jamais
   versionné) et y mettre le jeton créé dans Qalimo : **Mon compte → Agents IA (MCP)** (`qmcp_…`).
3. Vérifier l'accès : `php cron/qalimo/test_reel_qalimo.php`, puis lancer `php cron/qalimo/qalimo_sync.php`
   et contrôler les correspondances affichées.
4. Tâche cron cPanel :

```
30 6 * * * /usr/local/bin/php ~/adhub.fr/cron/qalimo/qalimo_sync.php >/dev/null 2>&1
```

Chaque passage est tracé dans `sync_runs` (source `qalimo`). Une synchro interrompue ne touche
pas aux données de la veille (tout est remplacé en une transaction). Faux serveur pour tester :
`php -S 127.0.0.1:8097 mock/qalimo/router.php` (jeton `qmcp_test`, `'api' => 'http://127.0.0.1:8097/api/v1'`).

## Banques : comptes et opérations lus dans Qalimo

Les banques des sociétés sont connectées dans Qalimo (agrégation Linxo).
`cron/qalimo/qalimo_banques_sync.php` les lit, sans rien modifier, par le **serveur MCP officiel**
de Qalimo (`https://api.qalimo.fr/mcp`, même jeton `qmcp_` que la synchro des biens) : outils
`list_banks` (solde, état de la connexion) et `list_transactions` par compte (entrées +, sorties −).
Le MCP n'a pas de filtre par date : tout l'historique est relu à chaque passage.
Secours : `'source' => 'web'` reprend l'ancienne connexion comme le site (e-mail + mot de passe).
Migration : `database/028_qalimo_banques.sql`.

- Chaque compte est relié à une société : correspondance forcée (`'comptes'` dans la config), sinon
  le profil bailleur déjà relié par la synchro des biens, sinon le nom du compte.
- Trésorerie d'une société (`solde_bancaire`) = somme de **ses** comptes, mise à jour à chaque
  passage ; l'import Pennylane ne l'écrase plus. Jamais de cumul entre sociétés.
- Onglet **Banque** de la société : solde par compte, entrées/sorties du mois et sur 12 mois,
  principales sorties, dernières opérations. Restaurants : pas de trésorerie, onglet réservé à la direction.
- Comptes non reliés : listés dans Administration → Trésorerie.
- **Depuis le 27/11/2026, la trésorerie ne vient plus de Pennylane** (`pennylane_maj_tresorerie()` ne
  fait plus rien) : seules les banques Qalimo comptent.
- Suivi mensuel des sociétés dont les banques sont dans Qalimo (hors restaurants) :
  `qalimo_alimenter_suivi_mensuel()` écrit `financial_entries` (notes `auto:qalimo`).
  Charges = toutes les sorties du mois (sauf virements entre deux comptes de la société) ;
  revenus = entrées hors virements internes, prêts, apports, notaire et virements d'une autre société
  du groupe. À partir du premier mois complet couvert par Qalimo ; saisies manuelles jamais écrasées,
  mois `auto:pennylane` remplacés ; l'import Pennylane ne touche plus ces sociétés.

### Installation

1. Passer `database/028_qalimo_banques.sql`.
2. Dans `config/qalimo.local.php`, ajouter `'email'`, `'mot_de_passe'` (et `'totp_secret'` si le
   compte Qalimo a la double authentification par appli) : voir `qalimo.local.php.exemple`.
3. Vérifier : `php cron/qalimo/qalimo_banques_sync.php --test` (connexion + comptes, rien n'est écrit).
4. Premier chargement (tout l'historique) : `php cron/qalimo/qalimo_banques_sync.php`. Les passages
   suivants relisent les 60 derniers jours ; `--tout` recharge tout.
5. Cron, après celui des biens :

```
45 6 * * * /usr/local/bin/php ~/adhub.fr/cron/qalimo/qalimo_banques_sync.php >/dev/null 2>&1
```

Test sans le vrai compte : le mock `mock/qalimo/router.php` répond aussi à `/token`, `/banks` et
`/transactions` (`'base' => 'http://127.0.0.1:8097'`, e-mail `test@adhub.local`, mot de passe `test`).

## Objectifs de CA des restaurants

Migration : `database/016_objectifs.sql` (table `objectifs_ca`). Sans elle, les pages s'affichent sans objectifs.

- La direction fixe un CA TTC par mois et par restaurant (onglet **Objectifs** du restaurant). Aucune saisie pour les équipes : la progression vient des ventes de caisse (`daily_entries`).
- Jauge sur le tableau de bord du restaurant et dans son cadre de la vue d'ensemble, paliers 50 / 75 / 100 / 120 %, série de mois atteints d'affilée, bilan de l'année mois par mois.
- Animation (`assets/adhub.js`) : message à chaque nouveau palier, confettis à 100 %. Le plus haut palier vu est retenu dans le navigateur (localStorage) pour ne pas rejouer l'animation ; clic sur le badge doré pour la revoir. Rien ne bouge si le système demande de réduire les animations (`prefers-reduced-motion`).
- Jamais de classement ni de comparaison entre restaurants : chacun face à son propre objectif.
- Code : `src/inc/objectifs.php`, `src/pages/objectifs.php`.

## Boîte à idées (problèmes et améliorations)

Migration : `database/020_boite_a_idees.sql` (table `retours`). Sans elle, les pages affichent un message d'activation.

- Tout utilisateur connecté envoie un message depuis **Une idée ?** dans la barre du haut (ou le menu du compte) :
  type Problème ou Amélioration, sujet, détails. La page d'où il venait est jointe pour aider à reproduire.
- Chacun ne voit que **ses propres messages**, avec leur statut et la réponse éventuelle de la direction.
- La direction traite tout dans **Administration → Boîte à idées** : filtres À traiter / Nouveaux / En cours /
  Traités / Tous et par type, réponse à l'auteur, changement de statut, suppression (spam, doublon).
  Une pastille dorée sur « Administration » compte les nouveaux messages.
- Pas de notification par e-mail pour l'instant : la pastille sert d'alerte.
- Code : `src/inc/retours.php`, `src/pages/remonter.php`, `src/pages/admin_retours.php`.

## Comptes des équipes restaurants

Migration : `database/021_comptes_restaurants.sql` (relançable sans doublon).

- Crée la société **JACS BOX** (Restauration - Exploitation), vide.
- Crée les comptes Gestionnaire, en lecture seule sur leurs restaurants : Bellevue (Olivier Forgas, Baptiste Gautier),
  Valentino (Romain Asselin, Baptiste Gautier), Chez Côme (Baptiste Gautier, Pierre Legrand, Mathieu Trognon).
  Arnaud Duvivier, rôle Direction, voit déjà tout.
- Aucun mot de passe dans le dépôt : les comptes naissent avec une empreinte invalide (badge « Mot de passe à définir »)
  et ne peuvent pas se connecter. La direction définit un mot de passe provisoire via **Modifier** dans
  Administration → Utilisateurs. Les e-mails sont les vrais (relancer la migration remplace d'anciennes adresses provisoires).

Migration : `database/022_comptes_lecture_seule.sql` (relançable sans doublon).

- Le compte de départ `arnaud@example.com` (Direction) est celui de Kader : il devient `ryad.haddad10@gmail.com` / « Ryad Haddad ».
- Arnaud Duvivier (`scihoteldieu@gmail.com`) et un compte de test de Kader (`ryad.haddad10+lecture@gmail.com`) :
  Gestionnaire, lecture seule sur toutes les sociétés existantes au lancement. Mots de passe à définir via **Modifier**.

## Prochaine étape

- Connecteur API Popina officiel (une clé par établissement).
- Déploiement sur l'hébergement.

## Patrimoine personnel d'Arnaud (vue « façon Finary »)

Page Patrimoine (accès réservé) : patrimoine net = ses actifs en propre + sa part des sociétés
(trésorerie + immobilier net) − ses dettes personnelles, avec répartition, courbe d'évolution
et performance de ses placements. Ses actifs se saisissent dans Patrimoine → Gérer ses actifs
(bourse, assurance-vie, crypto, comptes, immobilier perso, métaux, montres, dettes).

1. Passer la migration `database/033_patrimoine_personnel.sql` dans phpMyAdmin.
2. Tâche cron (cours crypto CoinGecko, puis photo du jour pour la courbe) :

```
15 7 * * * /usr/local/bin/php ~/adhub.fr/cron/patrimoine/patrimoine_photo.php >/dev/null 2>&1
```

`php cron/patrimoine/patrimoine_photo.php --test` affiche la synthèse sans rien écrire.
La page met aussi à jour la photo du jour à chaque visite.
