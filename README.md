# L'EMPREINTE 🌿

Framework de services numériques pour praticiens de santé holistique.

Application Symfony destinée à la gestion des rendez-vous,
des cartes cadeaux, des prestations, des contenus et des espaces
personnels, avec une attention particulière portée à la protection
des données.

## 1. Environnement technique

- PHP 8.4
- Symfony 8.0
- FrankenPHP
- Docker Compose
- PostgreSQL 14
- Symfony AssetMapper
- Tailwind CSS v4
- Symfony Messenger
- Stripe Checkout
- Python 3 et ReportLab pour la génération des PDF
- Mailpit pour les courriels de test

## 2. Configuration locale confidentielle

Les fichiers suivants sont exclus de Git et doivent être
configurés individuellement sur chaque environnement.

### .env.docker.local

- POSTGRES_PASSWORD
- DATABASE_URL

La connexion Docker utilise le service `database`,
le port 5432, la base `l_empreinte` et le rôle `sandrine`.

Sur une base existante, modifier POSTGRES_PASSWORD ne suffit
pas à changer le mot de passe du rôle PostgreSQL.

### .env.pgadmin.local

- PGADMIN_DEFAULT_PASSWORD

### .env.local

- DATABASE_URL
- MAILER_DSN
- GIFT_CARD_MAIL_FROM (surcharge facultative pour les cartes cadeaux)
- Les variables Stripe décrites dans [Paiements des cartes cadeaux](#paiements-des-cartes-cadeaux)

La connexion PostgreSQL hors Docker est distincte de celle
utilisée dans Docker.

### .env.dev.local

- APP_SECRET

Générer un secret aléatoire lors de la première installation,
sans écraser un secret déjà configuré.

Les secrets réels ne doivent jamais être enregistrés dans Git.
La production devra disposer de ses propres secrets.

## 3. Installation et démarrage

Préparer les fichiers d'environnement confidentiels,
puis démarrer l'infrastructure :

```bash
docker compose up -d database php pgadmin
```

Installer les dépendances :

```bash
docker compose exec php composer install
```

Appliquer les migrations :

```bash
docker compose exec php php bin/console doctrine:migrations:migrate --no-interaction
```

Compiler les styles :

```bash
docker compose exec php php bin/console tailwind:build
```

Les fixtures ne doivent être chargées que sur une base
de développement dédiée dont les données peuvent être effacées.

## 4. Accès locaux

- Application : http://localhost:8000
- Administration : http://localhost:8000/admin
- Cartes cadeaux : http://localhost:8000/cartes-cadeaux
- Gestion des cartes : http://localhost:8000/admin/cartes-cadeaux
- Gestion des achats : http://localhost:8000/admin/cartes-cadeaux/achats
- pgAdmin : http://localhost:5050
- Mailpit : http://localhost:8025

Les ports de l'application et de pgAdmin sont actuellement
restreints à l'ordinateur local.

## 5. Cartes cadeaux

Le parcours comprend :

- Achat sans obligation de créer un compte.
- Paiement sécurisé par Stripe Checkout.
- Confirmation du paiement par webhook.
- Émission automatique de la carte.
- Génération du PDF selon le modèle K.
- Envoi automatique par courriel.
- Suivi administratif des achats.
- Utilisation unique de la carte.
- Annulation et remboursement.
- Journalisation des opérations.
- Protection contre les traitements multiples.

L'intégration Stripe actuelle est exclusivement réservée
aux paiements de test.

## 6. Stripe CLI

Démarrer l'écoute des événements dans un terminal dédié :

```bash
stripe listen \
  --project-name=empreinte-test \
  --device-name=empreinte-dev \
  --events checkout.session.completed,checkout.session.async_payment_succeeded,checkout.session.async_payment_failed,checkout.session.expired,refund.created,refund.updated,refund.failed \
  --forward-to http://localhost:8000/webhooks/stripe/cartes-cadeaux
```

Le secret de signature doit être renseigné dans le fichier
.env.local et ne jamais être publié.

Utiliser exclusivement les cartes bancaires fictives Stripe
dans cet environnement.

## 7. Livraison automatique des cartes cadeaux

Symfony Messenger utilise une file dédiée : `gift_cards`.

Le worker `gift_cards` génère le PDF et l’envoie à l’acheteur
de façon synchrone via le transport configuré par `MAILER_DSN`.

En production sur PlanetHoster, l’adresse `GIFT_CARD_MAIL_FROM`
est `contact@cartes-cadeaux.sandrinetribhou-shiatsu.fr` par défaut.
Toute surcharge doit être disponible dans l’environnement du worker.
Si le déploiement utilise un fichier `.env.local.php` généré, le
régénérer après modification des fichiers `.env`. Redémarrer le worker
après le déploiement ou un changement de configuration.

Le nom affiché est « L’Empreinte – Sandrine Tribhou ». Le `Message-ID`
suit le format `gift-card-<id>@<domaine-expéditeur>` et reste identique
pour une même carte tant que le domaine configuré reste le même.
SPF, DKIM et DMARC ont été validés sur des envois réels depuis Symfony.
Le classement en spam reste à surveiller.

### Développement avec Mailpit

Vérifier préalablement que Mailpit fonctionne sur la machine
hôte, avec son interface sur le port 8025 et son serveur SMTP
sur le port 1025, accessible depuis Docker.

Le worker Docker utilise `smtp://host.docker.internal:1025`.
L’environnement `dev` utilise `cartes-cadeaux@example.test` comme expéditeur.
Pour l’exécution locale hors Docker, régler `MAILER_DSN` sur
`smtp://127.0.0.1:1025` dans `.env.dev.local`.

Démarrer le worker Docker :

```bash
docker compose up -d worker
```

Consulter son état :

```bash
docker compose logs --tail=80 worker
docker compose exec php php bin/console messenger:stats
```

Examiner les messages en échec :

```bash
docker compose exec php php bin/console messenger:failed:show
```

Après correction de la cause, relancer uniquement le message
concerné en remplaçant ID par son identifiant :

```bash
docker compose exec php php bin/console messenger:failed:retry ID
```

La reprise conserve la carte émise et son PDF de référence.

Un envoi réussi signifie que le transport SMTP a accepté
le message. En cas d'interruption entre cette acceptation
et l'enregistrement du succès, un nouvel envoi du même PDF
reste possible.

Mailpit intercepte les courriels de test sans les envoyer
aux destinataires réels.

## 8. Remboursements

Un administrateur peut demander le remboursement intégral
d'un paiement Stripe de test.

La carte est bloquée pendant la vérification du remboursement.

Une carte utilisée ne peut pas être remboursée depuis
l'administration.

Les remboursements externes sont pris en compte par webhook.
Un remboursement externe partiel ou concernant une carte
déjà utilisée nécessite une vérification administrative.

## 9. Réservation des rendez-vous

La gestion des créneaux prend en compte la durée des séances
et les intervalles nécessaires entre les rendez-vous.

Les règles précises de disponibilité et leurs tests doivent
être vérifiés avant la mise en production.

### Paiements des cartes cadeaux

Chaque instance choisit un seul mode Stripe côté serveur, indépendamment de
`APP_ENV`. L’origine de retour et les secrets se règlent pour PHP web et PHP CLI.

| Variable | Valeur attendue |
| --- | --- |
| `STRIPE_MODE` | `test` par défaut, ou `live` explicitement. |
| `STRIPE_SECRET_KEY` | Clé serveur du même mode. Préférer une clé à permissions restreintes. |
| `STRIPE_WEBHOOK_SECRET` | Secret de signature de la destination Stripe de cette instance. |
| `STRIPE_RETURN_BASE_URL` | Origine canonique HTTPS, sans chemin ni requête. HTTP est accepté sur localhost en mode test. |
| `STRIPE_LIVE_PURCHASES_ENABLED` | `0` par défaut. `1` ouvre les nouveaux achats en mode réel. |

En mode `test`, une variable Stripe vide peut reprendre sa valeur
`STRIPE_TEST_*` historique. En mode `live`, les variables historiques sont
ignorées. Les secrets Stripe doivent rester hors Git. Les valeurs d’API et de
signature sont vérifiées avant leur utilisation. Le préfixe du secret de
signature ne distingue pas les modes. Utiliser une destination et un secret
différents pour chaque instance.

Le mode est fixé lors de la réservation et protégé contre les mises à jour
dans PostgreSQL. La migration `Version20261209100000` classe les achats
Stripe historiques en `test`, avec leurs références, livraisons et
remboursements intacts. Les paiements hors cartes cadeaux gardent un mode nul.
Les anciennes cartes sans paiement associé restent utilisables. Leur
provenance dépend de la base de l’instance.

Séparer les domaines, bases, files Doctrine, processus Cron et transports
e-mail entre test et réel. Avant un changement de mode sur une base
historiquement utilisée pour le test, terminer les sessions, livraisons et
remboursements de test, ou organiser leur traitement sur l’instance de test.
Arrêter les anciens processus web et Cron pendant la migration, puis les
relancer avec le nouveau code et la même configuration Stripe. La migration
n’a pas de retour arrière automatique. Une ancienne version applicative ne
pourrait plus réserver un achat sur le nouveau schéma.

Avec les ventes réelles fermées, les tentatives déjà démarrées restent
rejouables avec la même clé d’idempotence. Les sessions existantes, retours,
annulations, webhooks, remboursements et livraisons continuent sur une
instance configurée en `live`. Pour suspendre les ventes, régler
`STRIPE_LIVE_PURCHASES_ENABLED=0` en conservant le mode et les clés réels.

Le SDK Stripe PHP 23.1.0 utilise l’API `2026-11-18.endive`. Le parcours
utilise `allowed_payment_method_types=['card']`. Adaptive Pricing est
explicitement désactivé sur les nouvelles sessions réelles pour conserver le
montant attendu en EUR. La destination doit envoyer des événements au
format snapshot à `POST /webhooks/stripe/cartes-cadeaux`, avec les événements
de session Checkout `completed`, `async_payment_succeeded`,
`async_payment_failed`, `expired` et les événements `refund.created`,
`refund.updated`, `refund.failed`. Vérifier la réception depuis Stripe
Workbench après réglage du filtre IP PlanetHoster.

Laisser les ventes réelles fermées jusqu’à la recette de l’hébergement et
aux prochains lots sur les remboursements hors ordre et la prise en charge
durable des webhooks. Les tests de mode réel utilisent uniquement des
doubles et des données fictives.

#### Rapprochement des remboursements

La migration `Version20261209110000` ajoute le suivi des remboursements par
référence Stripe et l’état `REFUND_HOLD` pour un paiement encaissé dont la
carte n’a pas encore été émise. Elle conserve les anciens achats, les
références, les tentatives et l’historique des opérations. Appliquer la
migration avant de relancer les processus web et Messenger avec ce code.

Le rapprochement relit les remboursements paginés du PaymentIntent, vérifie
leur montant, devise et mode, puis additionne les montants aboutis et en cours
par référence. Un remboursement en cours ou abouti bloque l’émission,
l’utilisation et l’envoi. Le blocage prend fin quand Stripe confirme que
les tentatives ont échoué ou ont été annulées, et qu’il ne reste aucun
remboursement actif ou abouti. Lorsque le cumul abouti atteint le montant
encaissé, l’achat devient remboursé. Une carte déjà utilisée conserve son
historique d’utilisation, et l’administration affiche le conflit à traiter.
Un remboursement partiel historique qui ne peut pas être retrouvé chez
Stripe maintient le blocage et demande une vérification manuelle.

Le rôle administrateur peut lancer **Rapprocher avec Stripe** dans la liste
des achats lorsque la session Checkout est enregistrée. Cette action relit
le paiement et les remboursements, et peut reprendre l’émission d’un achat
éligible. Elle ne crée ni paiement ni remboursement. Si la session n’est
pas encore enregistrée, renvoyer l’événement Stripe concerné. Les événements
`refund.created`, `refund.updated` et `refund.failed` peuvent retrouver
l’achat avant sa confirmation locale via le PaymentIntent et la session.
La clé API restreinte doit permettre la lecture des sessions Checkout
(y compris la recherche par PaymentIntent), des PaymentIntents et des
remboursements paginés, ainsi que l’écriture des remboursements pour
l’action d’administration.

Pour une demande de remboursement interne dont la réponse est inconnue,
la carte reste bloquée. La reprise utilise la même tentative et la même clé
Stripe tant que le délai le permet. Après 22 heures, elle recherche seulement
le remboursement existant. Si Stripe ne confirme ni succès ni échec,
vérifier le PaymentIntent dans Workbench et conserver le blocage jusqu’au
rapprochement.

La réception des webhooks reste synchrone. Une panne Stripe bloque la
transition et la livraison concernées, et un webhook en échec doit pouvoir
être rejoué. Les opérations effectuées directement dans Workbench peuvent
survenir entre la dernière vérification Stripe et une utilisation ou un envoi
local. Limiter ces interventions et examiner les conflits dans
l’administration. Le traitement durable des événements est prévu au lot 3.
Garder les ventes réelles fermées jusqu’à sa validation et à la recette
PlanetHoster.

## 10. Tests automatisés

Les tests utilisent une base PostgreSQL distincte :

    l_empreinte_test

Vérifier son isolation avant toute exécution.

L’environnement `test` utilise `cartes-cadeaux@tests.example.test`
comme expéditeur. Les tests de livraison simulent l’acceptation et
l’échec SMTP. La commande ci-dessous désactive le transport réel.

```bash
docker compose exec -T \
  -e APP_ENV=test \
  -e STRIPE_MODE=test \
  -e STRIPE_LIVE_PURCHASES_ENABLED=0 \
  -e STRIPE_SECRET_KEY= \
  -e STRIPE_WEBHOOK_SECRET= \
  -e STRIPE_TEST_SECRET_KEY= \
  -e STRIPE_TEST_WEBHOOK_SECRET= \
  -e MAILER_DSN=null://null \
  php php bin/phpunit
```

Pour cibler les tests cartes cadeaux et la séparation PostgreSQL, ajouter
`tests/GiftCard tests/Repository/GiftCardPaymentModeTest.php tests/Repository/GiftCardRefundReconciliationTest.php` à la commande PHPUnit.
La base de tests doit avoir les migrations appliquées.

Le scénario manuel utilise une file Mailpit de test vide et exécute le
traitement de livraison avec le client Stripe fictif dans le même processus :

    tests/manual/gift-card-mailpit.php

## 11. Sécurité

- Aucun secret actif dans les fichiers versionnés.
- Séparation des environnements de développement,
  de test et de production.
- Contrôle des accès administratifs.
- Vérification des signatures des webhooks Stripe.
- Vérification des données de paiement auprès de Stripe.
- Protection contre les opérations multiples.
- Sauvegarde de la base avant toute migration importante.

### Création du premier administrateur

Depuis une console Linux autorisée, vérifier l'environnement et la base
ciblée. Ouvrir un terminal interactif (TTY) et lancer, sur l'application
déjà déployée et dont le schéma est à jour :

```bash
APP_ENV=prod APP_DEBUG=0 php bin/console app:create-admin
```

Renseigner l'identité et l'adresse d'une boîte dédiée et contrôlée par le
titulaire. Attendre chaque invite avant de saisir ou de confirmer un mot
de passe unique généré par un gestionnaire. La saisie exige un terminal
avec `stty` et PHP CLI avec `pcntl`. La commande refuse une adresse déjà
utilisée, y compris si seule la casse diffère. Après le message de succès,
vérifier la connexion via `/login` et l'accès à `/admin`.

### Corrections de sécurité avant l'ouverture publique

- Exiger une session authentifiée correspondant au compte avant de lui
  rattacher un échange. Le formulaire public rattache actuellement un
  message à un compte existant à partir de la seule adresse fournie.
- Mettre en place et vérifier la limitation des tentatives de connexion.
  Le pare-feu Symfony principal ne la configure pas actuellement.
- Activer une protection CSRF spécifique à la déconnexion. La route
  `/logout` accepte actuellement la déconnexion sans vérifier de jeton.
- Garantir en base l'unicité des adresses sans distinction de casse.
  La commande recherche les adresses sans distinction de casse avant
  insertion. Deux écritures concurrentes avec des casses différentes
  peuvent passer ce contrôle.
  L'index actuel garantit uniquement l'unicité des valeurs exactes.

## 12. Déploiement et raccordement à WordPress

Priorité : permettre la commercialisation des cartes cadeaux
depuis le site WordPress actuel de Sandrine Tribhou,
sans attendre la finalisation générale de L'Empreinte.

Le moteur Symfony doit rester unique et réutilisable
lors du remplacement ultérieur de WordPress.

Travaux restant à réaliser :

- Vérification des possibilités d'hébergement chez PlanetHoster.
- Déploiement sécurisé du parcours cartes cadeaux.
- Adaptation de l'intégration Stripe aux paiements réels.
- Nouveau secret de signature du webhook.
- Configuration durable du worker sur l'hébergement.
- Vérification responsive sur ordinateur et smartphone.
- Raccordement au site WordPress.
- Validation d'un premier paiement réel.
- Ouverture de la vente.

L'application complète n'est pas encore en bêta publique.

## 13. Arrêt de l'environnement local

Arrêter Stripe CLI avec Ctrl+C dans son terminal dédié.

Puis :

```bash
docker compose stop
```

Les données PostgreSQL sont conservées.
