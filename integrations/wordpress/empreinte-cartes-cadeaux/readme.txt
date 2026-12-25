L'Empreinte - Cartes cadeaux
Version 1.0.0

INSTALLATION
1. Dans WordPress : Extensions > Ajouter une extension > Téléverser une extension.
2. Sélectionner empreinte-cartes-cadeaux.zip.
3. Installer puis activer le plugin.
4. Le plugin crée la page "Offrir une carte cadeau".
5. Il ajoute un lien aux menus dont l'emplacement contient primary, main, header ou top, ainsi qu'au contenu de la page d'accueil.

CONFIGURATION SERVEUR
Ajouter dans wp-config.php, avant la ligne "That's all, stop editing":

define('EMPREINTE_GIFT_CARD_API_URL', 'https://DOMAINE-SYMFONY');
define('EMPREINTE_GIFT_CARD_API_TOKEN', 'JETON_HEXADECIMAL_DE_64_CARACTERES');

L'URL doit être l'origine HTTPS du serveur Symfony, sans /api ni chemin.
Le jeton doit être identique à WORDPRESS_GIFT_CARD_API_TOKEN côté Symfony.

CONFIGURATION SYMFONY
Définir côté serveur Symfony :
WORDPRESS_GIFT_CARD_API_TOKEN=<le même jeton>
WORDPRESS_GIFT_CARD_RETURN_BASE_URL=https://DOMAINE-WORDPRESS

Le domaine de retour doit être l'origine HTTPS du site WordPress, sans chemin.

FONCTIONNEMENT
- Le navigateur ne reçoit jamais le jeton API.
- WordPress ne conserve ni carte, ni solde, ni historique de débit.
- Symfony et son webhook Stripe restent les seules autorités de paiement et de solde.
- Le retour Stripe est traité par /cartes-cadeaux/{requestKey}/retour.
- Le shortcode [empreinte_gift_card_form] affiche le formulaire.
- Le shortcode [empreinte_gift_card_button] affiche le bouton d'achat.
