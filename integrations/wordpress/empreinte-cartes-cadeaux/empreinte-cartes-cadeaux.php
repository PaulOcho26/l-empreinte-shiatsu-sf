<?php
/**
 * Plugin Name: L'Empreinte - Cartes cadeaux
 * Description: Achat de cartes cadeaux via l'API Symfony centrale de L'Empreinte.
 * Version: 1.2.0
 * Requires PHP: 7.4
 * Author: L'Empreinte
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Empreinte_Gift_Cards
{
    private const PAGE_SLUG = 'offrir-carte-cadeau';
    private const API_PATH = '/api/v1/gift-cards';

    public static function boot()
    {
        add_action('init', [self::class, 'register_rewrite']);
        add_filter('query_vars', [self::class, 'query_vars']);
        add_action('template_redirect', [self::class, 'handle_return']);
        add_action('rest_api_init', [self::class, 'register_webhook_route']);

        add_shortcode('empreinte_gift_card_form', [self::class, 'render_form']);
        add_shortcode('empreinte_gift_card_button', [self::class, 'render_button']);

        add_filter('wp_nav_menu_items', [self::class, 'menu_cta'], 20, 2);
        add_filter('the_content', [self::class, 'homepage_cta']);

        add_action('admin_post_empreinte_gift_card_checkout', [self::class, 'handle_checkout']);
        add_action('admin_post_nopriv_empreinte_gift_card_checkout', [self::class, 'handle_checkout']);

        add_action('wp_enqueue_scripts', [self::class, 'styles']);
        add_action('admin_notices', [self::class, 'configuration_notice']);
    }

    public static function activate()
    {
        self::create_purchase_page();
        self::register_rewrite();
        flush_rewrite_rules();
    }

    public static function deactivate()
    {
        flush_rewrite_rules();
    }

    private static function create_purchase_page()
    {
        $page = get_page_by_path(self::PAGE_SLUG, OBJECT, 'page');

        if (!$page) {
            $id = wp_insert_post([
                'post_title' => 'Offrir une carte cadeau',
                'post_name' => self::PAGE_SLUG,
                'post_content' => '[empreinte_gift_card_form]',
                'post_status' => 'publish',
                'post_type' => 'page',
            ]);

            if (!is_wp_error($id) && $id) {
                update_option('empreinte_gift_card_page_id', (int) $id);
            }
        } else {
            update_option('empreinte_gift_card_page_id', (int) $page->ID);
        }
    }

    public static function register_rewrite()
    {
        add_rewrite_rule(
            '^cartes-cadeaux/([a-f0-9]{32})/retour/?$',
            'index.php?empreinte_gift_card_return=$matches[1]',
            'top'
        );
    }

    public static function query_vars($vars)
    {
        $vars[] = 'empreinte_gift_card_return';
        return $vars;
    }

    public static function styles()
    {
        wp_enqueue_style(
            'empreinte-gift-cards',
            plugins_url('assets/gift-cards.css', __FILE__),
            [],
            '1.0.0'
        );
    }

    public static function configuration_notice()
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (!self::configured()) {
            echo '<div class="notice notice-warning"><p><strong>L’Empreinte – Cartes cadeaux :</strong> configurez EMPREINTE_GIFT_CARD_API_URL et EMPREINTE_GIFT_CARD_API_TOKEN dans wp-config.php avant toute vente.</p></div>';
        }
    }

    private static function configured()
    {
        return defined('EMPREINTE_GIFT_CARD_API_URL')
            && defined('EMPREINTE_GIFT_CARD_API_TOKEN')
            && is_string(EMPREINTE_GIFT_CARD_API_URL)
            && is_string(EMPREINTE_GIFT_CARD_API_TOKEN)
            && preg_match('/\A[a-f0-9]{64}\z/i', EMPREINTE_GIFT_CARD_API_TOKEN)
            && preg_match('#\Ahttps://[a-z0-9.-]+(?::[0-9]+)?\z#i', rtrim(EMPREINTE_GIFT_CARD_API_URL, '/'));
    }

    /**
     * Point d'entrée public Stripe. La signature est vérifiée par Symfony.
     */
    public static function register_webhook_route()
    {
        register_rest_route('empreinte-gift-cards/v1', '/stripe-webhook', [
            'methods' => 'POST',
            'callback' => [self::class, 'relay_stripe_webhook'],
            'permission_callback' => '__return_true',
        ]);
    }

    /**
     * Relais serveur-à-serveur : le corps et la signature restent intacts.
     */
    public static function relay_stripe_webhook($request)
    {
        if (!self::configured()
            || !defined('EMPREINTE_GIFT_CARD_BASIC_USER')
            || !defined('EMPREINTE_GIFT_CARD_BASIC_PASSWORD')
            || !is_string(EMPREINTE_GIFT_CARD_BASIC_USER)
            || !is_string(EMPREINTE_GIFT_CARD_BASIC_PASSWORD)
            || EMPREINTE_GIFT_CARD_BASIC_USER === ''
            || EMPREINTE_GIFT_CARD_BASIC_PASSWORD === '') {
            return new WP_REST_Response(['error' => 'webhook_relay_not_configured'], 503);
        }

        $body = $request->get_body();
        $signature = $request->get_header('stripe-signature');

        if (!is_string($body) || $body === '' || strlen($body) > 1048576) {
            return new WP_REST_Response(['error' => 'invalid_payload'], 400);
        }

        if (!is_string($signature) || $signature === '' || strlen($signature) > 4096) {
            return new WP_REST_Response(['error' => 'missing_or_invalid_signature'], 400);
        }

        $url = rtrim(EMPREINTE_GIFT_CARD_API_URL, '/') .
            '/webhooks/stripe/cartes-cadeaux';

        $response = wp_remote_request($url, [
            'method' => 'POST',
            'timeout' => 7,
            'redirection' => 0,
            'sslverify' => true,
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode(
                    EMPREINTE_GIFT_CARD_BASIC_USER . ':' . EMPREINTE_GIFT_CARD_BASIC_PASSWORD
                ),
                'Stripe-Signature' => $signature,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'body' => $body,
        ]);

        if (is_wp_error($response)) {
            return new WP_REST_Response(['error' => 'webhook_upstream_unavailable'], 503);
        }

        $status = wp_remote_retrieve_response_code($response);

        if ($status === 204) {
            return new WP_REST_Response(null, 204);
        }

        if ($status === 400) {
            return new WP_REST_Response(['error' => 'invalid_stripe_signature'], 400);
        }

        return new WP_REST_Response(['error' => 'webhook_upstream_unavailable'], 503);
    }

    /**
     * Appels exclusivement serveur-à-serveur.
     * Le jeton n'est jamais transmis au navigateur.
     */
    private static function api_request($method, $path, $payload = null)
    {
        if (!self::configured()) {
            return new WP_Error('api_not_configured', 'Le service de cartes cadeaux n’est pas encore configuré.');
        }

        $url = rtrim(EMPREINTE_GIFT_CARD_API_URL, '/') . self::API_PATH . $path;

        if (!defined('EMPREINTE_GIFT_CARD_BASIC_USER')
            || !defined('EMPREINTE_GIFT_CARD_BASIC_PASSWORD')
            || EMPREINTE_GIFT_CARD_BASIC_USER === ''
            || EMPREINTE_GIFT_CARD_BASIC_PASSWORD === '') {
            return new WP_Error(
                'api_basic_auth_not_configured',
                'L’accès sécurisé à la bêta Symfony n’est pas configuré.'
            );
        }

        $args = [
            'method' => $method,
            'timeout' => 20,
            'redirection' => 0,
            'sslverify' => true,
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode(
                    EMPREINTE_GIFT_CARD_BASIC_USER . ':' . EMPREINTE_GIFT_CARD_BASIC_PASSWORD
                ),
                'X-Gift-Card-Api-Token' => EMPREINTE_GIFT_CARD_API_TOKEN,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ];

        if ($payload !== null) {
            $args['body'] = wp_json_encode($payload);
        }

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            return $response;
        }

        $status = wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);

        if (!is_array($data)) {
            return new WP_Error('api_invalid_response', 'Réponse invalide du service de cartes cadeaux.');
        }

        if ($status < 200 || $status >= 300) {
            return new WP_Error(
                'api_error',
                'Le service de cartes cadeaux a refusé la demande.',
                [
                    'api_error' => $data['error'] ?? 'api_error',
                    'http_status' => $status,
                ]
            );
        }

        return $data;
    }

    private static function purchase_page_url()
    {
        $pageId = (int) get_option('empreinte_gift_card_page_id');

        return $pageId && get_permalink($pageId)
            ? get_permalink($pageId)
            : home_url('/' . self::PAGE_SLUG . '/');
    }

    public static function render_button($attributes = [])
    {
        $attributes = shortcode_atts([
            'text' => 'Offrir une carte cadeau',
        ], $attributes);

        return '<a class="empreinte-gc-button" href="' .
            esc_url(self::purchase_page_url()) . '">' .
            esc_html($attributes['text']) . '</a>';
    }

    public static function menu_cta($items, $args)
    {
        $location = isset($args->theme_location) ? $args->theme_location : '';

        if (
            !$location
            || !preg_match('/primary|main|header|top/i', $location)
            || strpos($items, 'empreinte-gc-menu-item') !== false
        ) {
            return $items;
        }

        $items .= '<li class="menu-item empreinte-gc-menu-item">' .
            self::render_button() .
            '</li>';

        return $items;
    }

    public static function homepage_cta($content)
    {
        if (
            is_front_page()
            && in_the_loop()
            && is_main_query()
            && strpos($content, 'empreinte-gc-home-cta') === false
            && strpos($content, 'empreinte-gc-button') === false
        ) {
            $content .= '<div class="empreinte-gc-home-cta">' .
                self::render_button() .
                '</div>';
        }

        return $content;
    }

    public static function render_form()
    {
        $terms = self::api_request('GET', '/terms');

        if (is_wp_error($terms) || empty($terms['termsVersion'])) {
            return '<div class="empreinte-gc-message empreinte-gc-error">Le formulaire de commande est momentanément indisponible. Merci de réessayer ultérieurement.</div>';
        }

        try {
            $requestKey = bin2hex(random_bytes(16));
        } catch (Throwable $exception) {
            return '<p>Impossible de préparer la commande. Merci de réessayer.</p>';
        }

        $error = isset($_GET['gc_error'])
            ? sanitize_key(wp_unslash($_GET['gc_error']))
            : '';

        ob_start();
        ?>
        <div class="empreinte-gc-wrap">
            <h2>Offrir une carte cadeau</h2>
            <p>Offrez un moment de bien-être et de détente avec une carte cadeau à valoir sur les séances de Shiatsu.</p>
            <p>Choisissez librement le montant de votre cadeau, indiquez le nom du bénéficiaire et ajoutez un message personnel pour accompagner votre attention.</p>
            <div class="empreinte-gc-howto">
                <h3>Votre carte cadeau en quelques étapes</h3>
                <ul>
                    <li>Choisissez le montant.</li>
                    <li>Renseignez vos coordonnées et le nom du bénéficiaire.</li>
                    <li>Personnalisez votre cadeau avec un message, si vous le souhaitez.</li>
                    <li>Consultez et acceptez les conditions générales de vente.</li>
                    <li>Procédez au paiement sécurisé.</li>
                </ul>
            </div>

            <?php if ($error): ?>
                <div class="empreinte-gc-message empreinte-gc-error">
                    <?php echo esc_html(self::error_message($error)); ?>
                </div>
            <?php endif; ?>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                  onsubmit="if(this.dataset.submitted==='1'){return false;} this.dataset.submitted='1'; var b=this.querySelector('button[type=submit]'); if(b){b.disabled=true; b.textContent='Redirection vers le paiement…';}">
                <input type="hidden" name="action" value="empreinte_gift_card_checkout">
                <?php wp_nonce_field('empreinte_gift_card_checkout', 'empreinte_gc_nonce'); ?>
                <input type="hidden" name="requestKey" value="<?php echo esc_attr($requestKey); ?>">
                <input type="hidden" name="termsVersion" value="<?php echo esc_attr($terms['termsVersion']); ?>">

                <label for="empreinte-gc-amount">Montant de la carte (€)</label>
                <input id="empreinte-gc-amount" name="amount" type="number" min="0.01" step="0.01" required>

                <label for="empreinte-gc-buyer">Votre nom</label>
                <input id="empreinte-gc-buyer" name="purchaserName" type="text" maxlength="150" required>

                <label for="empreinte-gc-email">Votre adresse e-mail</label>
                <input id="empreinte-gc-email" name="purchaserEmail" type="email" maxlength="180" required>

                <label for="empreinte-gc-recipient">Nom du bénéficiaire</label>
                <input id="empreinte-gc-recipient" name="recipientName" type="text" maxlength="150" required>

                <label for="empreinte-gc-message">Votre message (facultatif)</label>
                <textarea id="empreinte-gc-message" name="message" rows="3" maxlength="2000"></textarea>

                <details class="empreinte-gc-terms">
                    <summary>Lire les conditions générales de vente</summary>
                    <div><?php echo nl2br(esc_html($terms['terms'])); ?></div>
                </details>

                <label class="empreinte-gc-consent">
                    <input type="checkbox" name="termsAccepted" value="1" required>
                    J’ai lu et j’accepte les conditions générales de vente.
                </label>

                <button class="empreinte-gc-submit" type="submit">Commander et payer</button>
                <p class="empreinte-gc-secure">Le paiement est traité par Stripe. Votre carte est créée après confirmation du paiement et son solde est suivi par L’Empreinte.</p>
            </form>
            <div class="empreinte-gc-delivery">
                <h3>Après confirmation du paiement</h3>
                <p>Votre carte cadeau est créée automatiquement. Son document PDF vous est envoyé par e-mail. Vous pourrez l'imprimer ou le transmettre à son bénéficiaire.</p>
                <p>La carte est valable six mois à compter de son émission. Les conditions complètes sont consultables dans les CGV avant votre commande.</p>
                <p class="empreinte-gc-signature">Un cadeau simple à offrir, un moment précieux à recevoir.</p>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    public static function handle_checkout()
    {
        check_admin_referer('empreinte_gift_card_checkout', 'empreinte_gc_nonce');

        $amount = isset($_POST['amount'])
            ? str_replace(',', '.', trim(sanitize_text_field(wp_unslash($_POST['amount']))))
            : '';

        $buyer = isset($_POST['purchaserName'])
            ? sanitize_text_field(wp_unslash($_POST['purchaserName']))
            : '';

        $email = isset($_POST['purchaserEmail'])
            ? sanitize_email(wp_unslash($_POST['purchaserEmail']))
            : '';

        $recipient = isset($_POST['recipientName'])
            ? sanitize_text_field(wp_unslash($_POST['recipientName']))
            : '';

        $message = isset($_POST['message'])
            ? sanitize_textarea_field(wp_unslash($_POST['message']))
            : '';

        $requestKey = isset($_POST['requestKey'])
            ? sanitize_text_field(wp_unslash($_POST['requestKey']))
            : '';

        $termsVersion = isset($_POST['termsVersion'])
            ? sanitize_text_field(wp_unslash($_POST['termsVersion']))
            : '';

        if (!preg_match('/\A\d{1,5}(?:\.\d{1,2})?\z/', $amount)
            || $buyer === ''
            || !is_email($email)
            || $recipient === ''
            || !preg_match('/\A[a-f0-9]{32}\z/', $requestKey)
            || !preg_match('/\A[a-f0-9]{64}\z/', $termsVersion)
            || !isset($_POST['termsAccepted'])
            || wp_unslash($_POST['termsAccepted']) !== '1') {
            self::redirect_error('invalid_form');
        }

        $payload = [
            'amount' => $amount,
            'purchaserName' => $buyer,
            'purchaserEmail' => $email,
            'recipientName' => $recipient,
            'message' => $message,
            'termsAccepted' => true,
            'termsVersion' => $termsVersion,
            'requestKey' => $requestKey,
        ];

        $result = self::api_request('POST', '/checkout', $payload);

        if (is_wp_error($result)) {
            $details = $result->get_error_data();
            $apiError = is_array($details) && isset($details['api_error'])
                ? $details['api_error']
                : $result->get_error_code();

            self::redirect_error($apiError);
        }

        $checkoutUrl = isset($result['checkoutUrl']) ? $result['checkoutUrl'] : '';
        $parts = wp_parse_url($checkoutUrl);

        if (empty($parts['scheme']) || $parts['scheme'] !== 'https'
            || empty($parts['host']) || strtolower($parts['host']) !== 'checkout.stripe.com') {
            self::redirect_error('invalid_checkout_url');
        }

        wp_redirect($checkoutUrl, 303, 'Empreinte Gift Cards');
        exit;
    }

    private static function redirect_error($code)
    {
        wp_safe_redirect(
            add_query_arg('gc_error', sanitize_key($code), self::purchase_page_url()),
            303
        );
        exit;
    }

    private static function error_message($code)
    {
        $messages = [
            'invalid_form' => 'Vérifiez les informations saisies et votre acceptation des conditions.',
            'terms_version_mismatch' => 'Les conditions ont été mises à jour. Rechargez le formulaire avant de commander.',
            'terms_acceptance_required' => 'Vous devez accepter les conditions générales de vente.',
            'purchase_rejected' => 'La commande n’a pas été acceptée. Vérifiez le montant et les informations fournies.',
            'purchases_temporarily_unavailable' => 'Les achats sont momentanément indisponibles.',
            'wordpress_return_url_not_configured' => 'Le parcours de paiement est en cours de configuration.',
            'legal_documents_unavailable' => 'Les documents contractuels sont momentanément indisponibles.',
            'invalid_checkout_url' => 'Le lien de paiement reçu est invalide.',
        ];

        return $messages[$code] ?? 'La commande n’a pas pu aboutir. Merci de réessayer.';
    }

    public static function handle_return()
    {
        $key = get_query_var('empreinte_gift_card_return');

        if (!is_string($key) || !preg_match('/\A[a-f0-9]{32}\z/', $key)) {
            return;
        }

        nocache_headers();
        $result = self::api_request('GET', '/purchases/' . rawurlencode($key));

        get_header();
        echo '<main class="empreinte-gc-wrap empreinte-gc-return">';

        if (is_wp_error($result)) {
            echo '<h1>Suivi de votre carte cadeau</h1>';
            echo '<p>Le statut de votre commande ne peut pas encore être récupéré. Merci de réessayer.</p>';
        } else {
            self::render_purchase_status($result);
        }

        echo '<p><a class="empreinte-gc-button" href="' . esc_url(self::purchase_page_url()) . '">Retour aux cartes cadeaux</a></p>';
        echo '</main>';
        get_footer();
        exit;
    }

    private static function render_purchase_status($data)
    {
        $status = isset($data['status']) ? $data['status'] : '';
        $card = isset($data['card']) && is_array($data['card']) ? $data['card'] : null;
        $cancelled = isset($_GET['annulation']);

        echo '<h1>Suivi de votre carte cadeau</h1>';

        if ($status === 'CONFIRMED' && $card) {
            echo '<div class="empreinte-gc-message empreinte-gc-success">';
            echo '<h2>Paiement confirmé : votre carte cadeau est créée.</h2>';
            echo '<p>Code de votre carte : <strong><code>' . esc_html($card['code']) . '</code></strong></p>';
            echo '<p>Montant initial : ' . esc_html(self::format_amount($card['amountCents'])) . '</p>';
            echo '<p>Solde disponible : ' . esc_html(self::format_amount($card['remainingAmountCents'])) . '</p>';

            if (!empty($card['expiresAt'])) {
                echo '<p>Valable jusqu’au : ' . esc_html(wp_date('d/m/Y', strtotime($card['expiresAt']))) . '</p>';
            }

            echo '<p>Les documents de votre carte sont transmis à l’adresse e-mail indiquée lors de la commande.</p>';
            echo '</div>';
            return;
        }

        if ($cancelled) {
            echo '<p>Le paiement a été interrompu. Aucune confirmation de paiement n’a été reçue. Vous pouvez recommencer votre commande.</p>';
        } elseif ($status === 'PENDING') {
            echo '<p>Votre paiement est en attente de confirmation par Stripe. Actualisez cette page pour consulter son état.</p>';
        } elseif ($status === 'FAILED' || $status === 'EXPIRED' || $status === 'CANCELLED') {
            echo '<p>Le paiement n’a pas abouti. Vous pouvez recommencer votre commande.</p>';
        } elseif ($status === 'REFUNDED' || $status === 'REFUND_HOLD') {
            echo '<p>Votre commande fait l’objet d’un traitement de remboursement. Contactez-nous pour toute question.</p>';
        } else {
            echo '<p>Le statut de votre commande est momentanément indisponible.</p>';
        }

        echo '<p><a href="' . esc_url(add_query_arg([], self::purchase_page_url())) . '">Revenir au formulaire de commande</a></p>';
    }

    private static function format_amount($cents)
    {
        return number_format(((int) $cents) / 100, 2, ',', ' ') . ' €';
    }
}

register_activation_hook(__FILE__, ['Empreinte_Gift_Cards', 'activate']);
register_deactivation_hook(__FILE__, ['Empreinte_Gift_Cards', 'deactivate']);
Empreinte_Gift_Cards::boot();
