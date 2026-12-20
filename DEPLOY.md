# Déploiement — baby-krebs-api

Domaine : **https://baby-footenor.tenorsolutions.com**, partagé avec
baby-krebs-client. Ce service prend `/api` et `/sanctum`, le client sert tout
le reste. **Les deux stacks doivent tourner.**

Prérequis sur la VM : Docker + Docker Compose et le projet **`infra`** en
place (`/srv/infra`). Il fournit :

- **Traefik** : réseau `traefik_network`, entrypoint `websecure`, resolver
  `letsencrypt`.
- **Postgres partagé** : conteneur `infra-postgres`, réseau `db_network`.

## 0. DNS (avant tout)

Enregistrement **A** `baby-footenor.tenorsolutions.com` → IP publique de la VM.
Vérifier la propagation avant de lancer les stacks, sinon Let's Encrypt
échoue :

```bash
dig +short baby-footenor.tenorsolutions.com
```

## 1. Accès GitHub depuis la VM

Une *deploy key* par dépôt (GitHub interdit la même clé sur deux dépôts),
lecture seule :

```bash
ssh-keygen -t ed25519 -f ~/.ssh/baby-krebs-api-deploy -N "" -C "vm-baby-krebs-api"
ssh-keygen -t ed25519 -f ~/.ssh/baby-krebs-client-deploy -N "" -C "vm-baby-krebs-client"
cat ~/.ssh/baby-krebs-api-deploy.pub     # → GitHub baby-krebs-api    : Settings → Deploy keys
cat ~/.ssh/baby-krebs-client-deploy.pub  # → GitHub baby-krebs-client : Settings → Deploy keys
```

Ajouter dans `~/.ssh/config` :

```
Host github-baby-krebs-api
  HostName github.com
  User git
  IdentityFile ~/.ssh/baby-krebs-api-deploy
  IdentitiesOnly yes

Host github-baby-krebs-client
  HostName github.com
  User git
  IdentityFile ~/.ssh/baby-krebs-client-deploy
  IdentitiesOnly yes
```

## 2. Base de données

```bash
cd /srv/infra && ./scripts/create-database.sh babykrebs
```

Le script affiche **une seule fois** les valeurs `DB_*`, mot de passe compris.
Garde-les sous la main pour l'étape suivante.

## 3. Cloner et configurer

Les projets vivent dans `/srv/apps`, avec l'utilisateur `ubuntu`. Ne jamais
utiliser `sudo git` : il écrirait des fichiers en root et bloquerait les
mises à jour faites ensuite par RoPloy.

```bash
cd /srv/apps
git clone git@github-baby-krebs-api:RomainFon/baby-krebs-api.git
cd baby-krebs-api
cp .env.prod.example .env.prod
```

Dans `.env.prod`, renseigner `DB_PASSWORD` (étape 2). Le domaine est déjà
prérempli. Laisser `APP_KEY` vide pour l'instant.

## 4. Clé d'application

```bash
docker compose -f docker-compose.prod.yml --env-file .env.prod build api
docker compose -f docker-compose.prod.yml --env-file .env.prod run --rm --no-deps --entrypoint php api artisan key:generate --show
```

Copier la valeur affichée (`base64:...`) dans `APP_KEY=` de `.env.prod`, et
la sauvegarder hors de la VM (gestionnaire de mots de passe).

## 5. Lancer

```bash
docker compose -f docker-compose.prod.yml --env-file .env.prod up -d --build
docker compose -f docker-compose.prod.yml --env-file .env.prod logs -f api
```

Attendre `INFO  Running migrations.` puis `ready to handle connections`
(Ctrl+C pour quitter les logs). Si Postgres n'est pas encore joignable, `api`
redémarre tout seul jusqu'à ce qu'il le soit.

## 6. Compte admin

```bash
docker compose -f docker-compose.prod.yml --env-file .env.prod exec api php artisan baby:create-admin --email=<email Microsoft de l'admin> --name=Romain
```

Le mot de passe (8 caractères minimum) est demandé en interactif, il ne
passe donc pas par l'historique du shell. En production il ne sert qu'en
secours (voir « Connexion Microsoft ») : l'admin se connecte avec Microsoft,
avec l'email donné ici. **Ne jamais lancer `db:seed` en
prod** : le seeder crée un admin de dev au mot de passe connu, plus des
tournois de démo.

## 7. Lancer le client

Voir le `DEPLOY.md` de baby-krebs-client.

## Vérification finale

```bash
curl -s https://baby-footenor.tenorsolutions.com/api/session   # → {"data":null,"password_login":false}
curl -s https://baby-footenor.tenorsolutions.com/api/tournaments
```

Puis sur le site : « Se connecter avec Microsoft » avec le compte de l'étape 6 (configurer
d'abord Microsoft, section suivante), et créer les
joueurs et le premier tournoi depuis l'admin.

## Connexion Microsoft (SSO)

Les joueurs se connectent avec Microsoft, **uniquement si un admin leur a
créé un compte** (Admin › Joueurs (bouton « Donner l’accès ») : email + joueur rattaché). Un compte
Microsoft inconnu est refusé, quel que soit le tenant. Un compte joueur peut
saisir et confirmer ses matchs de ligue, rien de plus. Les admins (créés
avec `baby:create-admin`, ou dans Admin › Joueurs (bouton « Donner l’accès »)) gardent la main sur le
reste.

La connexion par mot de passe est **désactivée en production**. En secours
(secret Azure expiré, panne Microsoft), ajouter `PASSWORD_LOGIN=true` dans
`.env.prod` puis `./deploy.sh` : le formulaire réapparaît, pour les admins
seulement. Pour définir ou changer un mot de passe : `baby:create-admin`
(étape 6) avec l'email du compte. Retirer la ligne ensuite.

`MICROSOFT_TENANT_ID` : de préférence l'**ID de l'annuaire** de
l'entreprise (seuls ses comptes peuvent même s'authentifier). Ce n'est plus
obligatoire : la liste blanche des comptes s'applique dans tous les cas.

### 1. Inscrire l'application dans Azure

Sur https://portal.azure.com, ouvrir **Microsoft Entra ID**, puis
**Inscriptions d'applications** → **Nouvelle inscription** :

- **Nom** : `Baby FooTenor`.
- **Types de comptes pris en charge** :
  *Comptes dans cet annuaire organisationnel uniquement*, et mettre l'**ID
  de l'annuaire (locataire)** dans `MICROSOFT_TENANT_ID` (recommandé, voir
  plus haut).
- **URI de redirection** : plateforme **Web**, valeur
  `https://baby-footenor.tenorsolutions.com/api/auth/microsoft/callback`.

Ensuite, dans l'application créée :

- **Authentification** → ajouter une 2e URI de redirection Web pour le dev
  local : `http://localhost:5196/api/auth/microsoft/callback`.
- **Certificats et secrets** → **Nouveau secret client** → copier la
  **Valeur**, qui n'est affichée qu'une fois. Un secret expire au plus tard
  après 24 mois : noter la date pour le renouveler.
- **Autorisations d'API** : la permission déléguée `User.Read` (Microsoft
  Graph), présente par défaut, suffit.

### 2. Configurer la VM

Dans `/srv/apps/baby-krebs-api/.env.prod` :

```
MICROSOFT_CLIENT_ID=<ID d'application (client)>
MICROSOFT_CLIENT_SECRET=<valeur du secret>
MICROSOFT_TENANT_ID=<ID de l'annuaire (locataire)>
```

Puis redéployer (code à jour via RoPloy, puis `./deploy.sh`) : la migration
(colonne `users.microsoft_id`) est appliquée et la configuration rechargée.

### 3. Vérifier

« Se connecter avec Microsoft » depuis https://baby-footenor.tenorsolutions.com/login :

- avec un compte admin, on arrive sur l'admin ;
- avec un compte joueur créé dans Admin › Joueurs (bouton « Donner l’accès »), on arrive sur la ligue ;
- avec un compte de l'entreprise sans compte créé, le site refuse (« Ce
  compte n'est pas autorisé ») ;
- avec un compte hors entreprise, Microsoft refuse la connexion.

Le rattachement se fait sur l'email, comparé sans tenir compte des
majuscules. Microsoft fournit l'adresse dans `mail` ou dans
`userPrincipalName`, et les deux sont testés. À la première connexion,
l'identifiant Microsoft est mémorisé sur le compte.

## Mise à jour

La mise à jour du code (git) est faite par **RoPloy**. Une fois le code à
jour, `deploy.sh` reconstruit les images et redémarre les conteneurs ; les
migrations tournent au démarrage de `api`. Le script ne fait aucune
commande git.

```bash
cd /srv/apps/baby-krebs-api && ./deploy.sh
```

## Sauvegardes

```bash
cd /srv/infra && ./scripts/backup.sh
```

Le script produit un dump par base, dont `babykrebs`, dans
`/srv/infra/dumps/`. À rapatrier hors de la VM. Ne jamais lancer `down -v` :
cela effacerait les volumes.
