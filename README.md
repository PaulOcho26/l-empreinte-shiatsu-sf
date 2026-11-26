# L'EMPREINTE 🌿

**Framework de services numériques pour praticiens de santé holistique.**

Ce projet est une application Symfony 8 conçue pour offrir une autonomie totale aux praticiens (gestion de catalogue, lexique thérapeutique, blog saisonnier) tout en garantissant la souveraineté des données de santé.

## 🛠 Environnement Technique

- **PHP :** 8.4 (Typage strict)
- **Framework :** Symfony 8.0.\*
- **Serveur d'application :** FrankenPHP (Docker)
- **Base de données :** PostgreSQL 14
- **Gestion des actifs :** Symfony AssetMapper (Zéro Node.js)
- **CSS :** Tailwind CSS v4

## 🚀 Installation (Développement)

1. **Lancer l'infrastructure :**

    ```bash
    docker compose up -d

     Installer les dépendances :
     code Bash

     docker compose exec php composer install

     Préparer la base de données :
     code Bash

     docker compose exec php php bin/console doctrine:database:create
     docker compose exec php php bin/console doctrine:migrations:migrate --no-interaction
     docker compose exec php php bin/console doctrine:fixtures:load --no-interaction

     Compiler les styles :
     code Bash

     docker compose exec php php bin/console tailwind:build
    ```

🔐 Sécurité & Confidentialité

    Identifiants : Usage systématique d'UUID pour l'anonymisation des dossiers patients dans les URLs.

    Hachage : Mots de passe sécurisés via l'algorithme natif de Symfony.

    RGPD : Gestion native du droit à l'oubli via les suppressions en cascade.

📅 Algorithme de Réservation

Le système garantit une "respiration" thérapeutique :

    Amont : 30 minutes de préparation de l'espace.

    Aval : 15 minutes de transition entre deux patients.

code Code

---

### 3. Petit conseil pour la suite

Une fois que tu as déplacé le fichier et collé le texte, n'oublie pas de faire un petit commit Git pour acter cette création :

```bash
git add README.md
git commit -m "docs: ajout du README professionnel"
```

### Livraison des cartes cadeaux

Après application des migrations, configurer `MAILER_DSN` dans `.env.local` avec le transport SMTP de test, puis lancer le worker dédié dans le même environnement que l’application.

```bash
php bin/console messenger:consume gift_cards
```

Le worker utilise la table Messenger existante. Après épuisement des tentatives automatiques, identifier le message `DeliverGiftCard` dans la file d’échec, corriger l’incident puis relancer ce message par son identifiant.

```bash
php bin/console messenger:failed:show
php bin/console messenger:failed:retry <id>
```

La reprise utilise la carte émise et son PDF de référence s’il est déjà enregistré. Un envoi réussi indique que le transport a accepté le message. En cas d’arrêt entre cette acceptation et l’enregistrement du succès, un nouvel envoi du même PDF reste possible.

### Remboursements des cartes cadeaux en test

Depuis la fiche de la carte, un administrateur peut demander le remboursement intégral d’un paiement Stripe de test. La carte est bloquée pendant la vérification. Si Stripe confirme l’échec ou l’annulation, la carte retrouve son état précédent, sauf remboursement partiel externe à examiner.

Pour la mise à jour automatique des remboursements, ajouter `refund.created`, `refund.updated` et `refund.failed` au webhook Stripe de test déjà configuré pour les cartes cadeaux. La fiche permet également de vérifier une demande en attente. Un remboursement effectué directement dans Stripe est pris en compte à la réception de son webhook. Si la carte a déjà été utilisée, le journal signale le conflit.
