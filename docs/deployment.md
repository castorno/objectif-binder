# Mise en ligne

L'application tourne en production sur un seul serveur, avec Docker Compose : un conteneur FrankenPHP qui sert à la fois le frontend compilé et l'API, et un conteneur PostgreSQL. Ce qui reste à faire avant et après la mise en ligne est dans la [feuille de route](#feuille-de-route).

## Architecture

```
navigateur ──HTTPS──▶ FrankenPHP (Caddy + PHP)        PostgreSQL
                       ├─ /api/*   → Symfony  ───────▶ (réseau interne,
                       ├─ /assets/* → fichiers compilés   aucun port publié)
                       └─ le reste → index.html (routeur React)
```

- **Une seule origine** : l'image de production embarque le frontend, compilé pendant son build (étape `frontend_build` du `Dockerfile`). Ni CORS ni proxy de confiance à configurer.
- **HTTPS automatique** : Caddy obtient et renouvelle le certificat Let's Encrypt du domaine donné par `SERVER_NAME`. Il faut que le DNS pointe vers le serveur et que les ports 80 et 443 soient ouverts.
- **Cache** : les fichiers de `/assets` ont une empreinte dans leur nom et sont gardés un an ; les pages sont revérifiées à chaque visite, pour qu'une nouvelle version soit vue tout de suite.

## Configuration

Les valeurs propres au serveur vont dans un fichier d'environnement **sur le serveur**, jamais dans Git, lisible par son seul propriétaire (`chmod 600`). `compose.prod.yaml` refuse de démarrer si une valeur obligatoire manque.

| Variable | Obligatoire | Rôle |
|---|---|---|
| `SERVER_NAME` | oui | Domaine du site, sans `https://` (ex. `binder.example.org`). |
| `APP_SECRET` | oui | Secret de Symfony. `openssl rand -hex 32` |
| `JWT_PASSPHRASE` | oui | Phrase qui chiffre la clé privée JWT. `openssl rand -hex 32` |
| `POSTGRES_PASSWORD` | oui | Mot de passe de la base. `openssl rand -hex 32` |
| `IMAGES_PREFIX` | non | Préfixe du nom de l'image (registre). |

Les options du catalogue (`CARD_IMAGE_CACHE`, `CARD_PRICES`…) restent désactivées par défaut : voir [`import.md`](./import.md).

**Ne changez pas `JWT_PASSPHRASE` ni `POSTGRES_PASSWORD` après le premier démarrage** : la clé privée JWT et la base ont été créées avec ces valeurs.

## Données persistantes

Tout ce qui doit survivre à un déploiement est dans un volume Docker :

| Volume | Contenu |
|---|---|
| `database_data` | La base PostgreSQL. |
| `jwt_keys` | Les clés qui signent les JWT, créées au premier démarrage. De nouvelles clés déconnecteraient tous les utilisateurs. |
| `caddy_data` | Les certificats HTTPS. Les perdre oblige à en redemander, avec un nombre de demandes limité par Let's Encrypt. |
| `card_images`, `set_images`, `custom_card_images` | Les images gardées par l'application. |

`docker compose down -v` supprime ces volumes : ne l'utilisez jamais en production.

## Publication de l'image

La CI (`.github/workflows/ci.yml`) construit l'image de production à chaque exécution. Sur `main`, une fois les tests, l'analyse statique et le lint passés, elle la publie sur le registre de GitHub (GHCR) sous deux étiquettes : `latest` et le SHA du commit.

```
push sur main ─▶ tests, lint, PHPStan ─▶ build de l'image ─▶ ghcr.io/<propriétaire>/<dépôt>/app-php-prod
                                                                       │
serveur : ./deploy.sh ─▶ git pull + docker compose pull + up ◀─────────┘
```

Le serveur ne construit jamais d'image : il fait tourner celle que la CI a construite et testée. GitHub n'a aucun accès au serveur : c'est le serveur qui va chercher l'image, quand on lance le déploiement.

## Première installation

Sur un serveur avec Docker, le DNS du domaine et les ports 80 et 443 ouverts :

```bash
git clone https://github.com/<propriétaire>/<dépôt>.git objectif-binder
cd objectif-binder
touch .env.prod.local && chmod 600 .env.prod.local
```

Remplir `.env.prod.local` avec les variables de la section [Configuration](#configuration), plus :

```bash
IMAGES_PREFIX=ghcr.io/<propriétaire>/<dépôt>/
```

L'image doit être publique sur GitHub pour que le serveur la télécharge sans identifiants. Celle de ce dépôt, public, l'a été dès sa première publication ; sinon, la rendre publique depuis la page du paquet (*Package settings*, *Change visibility*). Pour vérifier : `docker manifest inspect ghcr.io/<propriétaire>/<dépôt>/app-php-prod:latest` sans être connecté au registre. Elle ne contient aucun secret : les clés JWT et les fichiers `.env.*.local` sont exclus du build.

Puis lancer `./deploy.sh`. Les migrations s'appliquent au démarrage du conteneur (`frankenphp/docker-entrypoint.sh`).

L'inscription est fermée par défaut (`REGISTRATION_ENABLED`, voir [`authentication.md`](./authentication.md#inscription)) : créer son compte, administrateur, en console. Le mot de passe est demandé, jamais passé en argument, pour ne rester ni dans l'historique du shell ni dans la liste des processus.

```bash
docker compose --project-name objectif-binder --project-directory backend --env-file .env.prod.local \
  -f backend/compose.yaml -f backend/compose.prod.yaml \
  exec php bin/console app:user:create <e-mail> --admin
```

## Déployer, revenir en arrière

```bash
./deploy.sh                      # la dernière image publiée depuis main
IMAGE_TAG=<sha du commit> ./deploy.sh   # une version précédente
```

Le script met à jour les fichiers compose (`git pull`), télécharge l'image, recrée les conteneurs qui ont changé et attend qu'ils soient sains. Les commandes `docker compose` à la main doivent reprendre les mêmes options que le script, en particulier `--project-name objectif-binder` : le nom du projet préfixe les volumes, donc les données.

Revenir à une version précédente ne défait pas ses migrations : une migration qui supprime ou transforme des données doit être pensée pour que l'ancienne version fonctionne encore, ou s'accompagner d'une sauvegarde.

`compose.override.yaml`, la configuration de développement, n'est pas lu quand des fichiers sont donnés avec `-f` : aucun port de PostgreSQL n'est publié. C'est important, car Docker ouvre les ports publiés en passant outre le pare-feu du serveur (ufw).

## Limites connues

- **Coupure de quelques secondes à chaque déploiement** : un seul conteneur web, recréé puis migré. Acceptable pour ce projet ; l'éviter demanderait deux instances derrière un répartiteur.
- **Pas de sauvegarde automatique de la base** : à mettre en place avant d'avoir de vrais utilisateurs.
- **Build sans cache en CI** : quelques minutes de plus par exécution, en échange d'aucune action tierce dans le workflow.

## Feuille de route

Pour un usage personnel avec, plus tard, une démonstration publique. Les étapes sont classées par ordre de réalisation ; ✅ marque ce qui est fait.

### Principe

- **L'instance personnelle est fermée** : pas d'inscription publique, et rien de lisible sans être connecté. Ouverte, elle permettrait à n'importe qui de créer un compte, et, si `CARD_IMAGE_CACHE` ou `CARD_PRICES` sont activés, de récupérer par le serveur des images et des données de tiers : ce serait les rediffuser publiquement.
- **Une démonstration publique, si besoin, est une autre instance** (sous-domaine `demo.`, base séparée), avec le jeu fictif de `app:demo:seed` et les options de tiers désactivées.

### 1. Fermer l'instance ✅

- Inscription fermée par défaut (`REGISTRATION_ENABLED`), comptes créés en console (`app:user:create`) : voir [`authentication.md`](./authentication.md#inscription).
- Tout `/api` exige un utilisateur connecté, sauf l'authentification, `/api/health` et les images, dont les adresses ne se devinent pas (une balise `<img>` ne peut pas envoyer de jeton) : voir [`authentication.md`](./authentication.md).

### 2. Construire le frontend pour la production ✅

Image unique : voir [Architecture](#architecture).

### 3. Configuration de production

- ✅ `POSTGRES_PASSWORD`, `SERVER_NAME`, `APP_SECRET` et `JWT_PASSPHRASE` obligatoires dans `compose.prod.yaml`.
- ✅ Clés JWT gardées dans un volume, valeurs dans un fichier présent seulement sur le serveur, `compose.override.yaml` jamais lu en production : voir [Configuration](#configuration) et [Données persistantes](#données-persistantes).
- Retirer `CORS_ALLOW_ORIGIN` (le frontend est sur la même origine).
- Vérifier l'en-tête `Origin` sur `refresh` et `logout`.
- `trusted_proxies` : inutile tant que Caddy reçoit directement les requêtes ; nécessaire si un proxy (Cloudflare…) est placé devant, sinon toutes les requêtes partagent les mêmes limites de débit.
- ✅ Taille des journaux Docker limitée sur le serveur (`/etc/docker/daemon.json`).

### 4. Domaine et HTTPS

- ✅ DNS : enregistrement A vers le serveur ; `SERVER_NAME=<domaine>` et ports 80/443 fixés dans `compose.prod.yaml`. Caddy obtient et renouvelle seul le certificat Let's Encrypt. HTTPS est obligatoire, le cookie de rafraîchissement étant `Secure`.
- En-têtes dans le Caddyfile : `Strict-Transport-Security`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, `Content-Security-Policy` (le script de thème en ligne de `frontend/index.html` demandera un hash ou d'être déplacé dans un fichier), `X-Robots-Tag: noindex`.
- `robots.txt` (`User-agent: *` / `Disallow: /`) : une politesse pour les moteurs de recherche, pas une protection. Les robots malveillants l'ignorent, et le fichier est public : n'y lister aucun chemin sensible.

### 5. Serveur ✅

- SSH par clé uniquement, connexion root et mot de passe désactivés.
- Pare-feu : 22, 80, 443 (et 443/udp pour HTTP/3). Attention : Docker écrit ses propres règles iptables, un port publié par `ports:` contourne `ufw`. D'où l'importance de ne publier que Caddy.
- Mises à jour de sécurité automatiques (`unattended-upgrades`).

### 6. Sauvegardes et tâches planifiées

- `pg_dump` planifié, copié hors du serveur ; plus les volumes `set_images` et `custom_card_images` (les autres se reconstruisent). Tester une restauration au moins une fois.
- Planifier `gesdinet:jwt:clear` (jetons de rafraîchissement expirés).

### 7. Procédure de déploiement ✅

Voir [Publication de l'image](#publication-de-limage) et les sections qui suivent.

### Plus tard

#### Ouvrir à quelques personnes : invitations plutôt que validation

Une inscription soumise à validation demande un état sur l'utilisateur, un écran d'administration, l'envoi d'e-mails (`symfony/mailer` et un SMTP, absents aujourd'hui), et laisse une porte publique que des robots rempliraient, avec des e-mails d'inconnus à gérer (RGPD). Une invitation (lien à usage unique, avec expiration, transmis à la main) n'ouvre la porte qu'à quelqu'un de connu : une table d'invitations et une vérification à l'inscription. Modification du modèle de données : à proposer avant de l'implémenter.

#### Démonstration pour les recruteurs

Sur une démo publique, on suppose les visiteurs hostiles : les identifiants seront publics.

1. **D'abord** : captures d'écran et courte vidéo dans le README. Peu d'effort, aucun risque.
2. **Ensuite, si utile** : instance `demo.` séparée, compte de démonstration remis à zéro chaque nuit (`app:demo:reset` planifié, à partir de `app:demo:seed`), sans possibilité de changer son mot de passe ni de supprimer le compte, prix et images de tiers désactivés. Un compte en lecture seule ne montrerait pas la gestion de collection, cœur de l'application.

#### Autres

- Retirer le code des visiteurs devenu inutile depuis la fermeture du catalogue : `PriceEstimate`, `CardSearchPage`, `IdentityResults` et `OwnedCardPanel` (invitation à se connecter) traitent encore le cas d'un utilisateur absent, qui n'atteint plus ces pages.
- Surveillance de disponibilité sur `/api/health` (service externe, au choix).
- Obligations légales (mentions légales LCEN, RGPD) : non vérifiées. Faibles pour un site fermé et personnel ; une page de confidentialité deviendrait nécessaire si d'autres personnes peuvent s'inscrire. Pas de bandeau cookies : le seul cookie est strictement nécessaire.
