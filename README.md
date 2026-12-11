# GSB — Gestion des frais (PHP MVC, CodeIgniter 4) — version sécurisée

Projet BTS SIO — option SLAM — Situation 5.2 — Groupe 4 — **Mattéo Martins**
Lycée Notre-Dame de la Paix, Ploemeur — année 2026-2027

Application web permettant aux visiteurs médicaux du laboratoire Galaxy Swiss Bourdin
de saisir et de consulter leurs fiches de frais, au service comptable de les valider
et de les rembourser, et à un administrateur de gérer les comptes.

Ce dépôt reprend l'application de la situation 5 (migration MVC sous CodeIgniter 4) et
la **sécurise** pour une mise en ligne publique : un commit par faille traitée.

---

## Contenu du dépôt

| Dossier | Contenu |
|---|---|
| `gsb-mvc/` | L'application sécurisée (CodeIgniter 4.6) |
| `SQL/` | Scripts de la base `gsbV2` : création des tables, jeu d'essai, comptes et droits |

---

## Architecture

L'application respecte la structure imposée par le sujet :

- **3 routes seulement** (`app/Config/Routes.php`) — `/`, `postdata` (POST) et `getdata` (GET),
  qui aboutissent toutes à `Controleur::index()` ;
- **un contrôleur frontal** — `index()` lit l'action demandée, la session et le rôle,
  refuse l'action si elle ne correspond pas au profil, puis appelle la bonne fonction ;
- **un modèle unique** — `app/Models/Modele.php` regroupe toutes les requêtes SQL,
  une requête par fonction, en requêtes préparées ;
- **des vues d'affichage seul** — `app/Views/`, avec un en-tête, un menu adapté au profil
  et un pied de page communs (`app/Views/templates/`).

```
gsb-mvc/
├── app/
│   ├── Config/       Routes.php, Filters.php (CSRF), Database.php
│   ├── Controllers/  Controleur.php   → index() = contrôleur frontal
│   ├── Models/       Modele.php       → toutes les requêtes SQL
│   └── Views/        vueConnexion, vueAccueil, vueConsulter, vueSaisie,
│                     vueComptable, vueComptableFiche, vueAdmin,
│                     vueMessage, vueMentions + templates/
├── public/           index.php, .htaccess, css/gsb.css, images/   ← DocumentRoot
├── writable/         cache, logs, sessions
└── system/           noyau de CodeIgniter (non modifié)
```

## Les trois profils

| Profil | Ce qu'il peut faire |
|---|---|
| Visiteur médical | Saisir et consulter ses fiches, puis les clôturer |
| Comptable | Consulter toutes les fiches, les valider, les marquer remboursées |
| Administrateur | Créer, modifier et supprimer les comptes des trois profils |

Cycle de vie d'une fiche : **CR** (saisie en cours) → **CL** (clôturée) → **VA** (validée
et mise en paiement) → **RB** (remboursée).

---

## Installation

1. **Base de données** — exécuter dans l'ordre, avec un compte administrateur MySQL :

   ```sql
   SOURCE SQL/gsb_creation_tables.sql;     -- structure de gsbV2
   SOURCE SQL/Script_Insert.sql;           -- jeu d'essai
   SOURCE SQL/gsb_utilisateurs_droits.sql; -- comptes MySQL et droits
   ```

2. **Serveur web** — faire pointer le DocumentRoot Apache sur `gsb-mvc/public`
   et activer le module `rewrite`.

3. **Configuration** — copier `gsb-mvc/env` en `gsb-mvc/.env` et renseigner :

   ```
   CI_ENVIRONMENT = production
   app.baseURL = 'http://adresse-du-site/'

   database.default.database = gsbV2
   database.default.username = gsb_app
   database.default.password = ********

   database.admin.database  = gsbV2
   database.admin.username  = gsb_admin_app
   database.admin.password  = ********
   ```

4. **Hachage des mots de passe du jeu d'essai** — le script d'insertion contient des mots de passe
   en clair : les hacher une fois avec la commande fournie (dans `gsb-mvc/`) :

   ```bash
   php spark gsb:hacher-mdp
   ```

5. **Droits** — `writable/` doit appartenir en écriture à l'utilisateur du serveur web :

   ```bash
   chown -R www-data:www-data gsb-mvc/writable
   chmod -R 775 gsb-mvc/writable
   ```

Le fichier `.env` n'est **pas** versionné : il contient les mots de passe de la base.

## Sécurité

Mesures ajoutées dans cette version (situation 5.2) :

- **Force brute** : connexion bloquée 15 minutes après 5 échecs (par login et adresse IP).
- **Captcha** : calcul de vérification demandé après 3 échecs.
- **Session** : nouvel identifiant à chaque connexion (contre la fixation de session), expiration après 30 minutes d'inactivité.
- **Mots de passe** : plus aucune comparaison en clair ; règle de complexité à la création (12 caractères, majuscule, minuscule, chiffre, caractère spécial).
- **CRLF** : retours à la ligne neutralisés avant écriture dans le journal.
- **En-têtes HTTP** : filtre `secureheaders` activé (X-Frame-Options, X-Content-Type-Options, Referrer-Policy…).

Mesures déjà présentes depuis la situation 5 :

- Mots de passe stockés hachés (`password_hash` / `password_verify`), jamais en clair.
- Requêtes préparées pour toutes les requêtes SQL.
- Protection CSRF de CodeIgniter active sur tous les formulaires.
- Sorties échappées avec `esc()`.
- **Deux comptes MySQL distincts** selon le principe du moindre privilège :
  `gsb_app` (aucun droit d'écriture sur les tables de comptes) pour l'application,
  `gsb_admin_app` pour le seul espace d'administration.
- Contrôle du profil avant chaque action, dans le contrôleur frontal.

## Recette

Le cahier de recette (tests de non-régression et tests de sécurité, 27 cas) a été rejoué
avant et après la sécurisation : 20 / 27 avant, **27 / 27 après**. Le détail figure dans le
dossier « Les failles du Web ».
