<?php
/**
 * Social sign-in for any site: Google, through Site Kit's "Sign in with Google" module, and
 * Discord (class-discord-signin.php), which shares the hooks below.
 *
 * Site Kit does the sign-in itself (wp-login.php?action=googlesitekit_auth). This class makes
 * that usable from a site's own sign-up and log-in UI and tidies what Site Kit leaves rough:
 *
 * - A lazy script (public/social-signin.js) that loads Google's library only when a button is
 *   about to be shown, so guests are not served it on every page.
 * - New accounts get a handle built from their name, never their email address as the
 *   username (Site Kit's default, which would publish the address in author and member URLs).
 * - Hooks so the site decides whether new accounts may be created, where people land, and
 *   what happens when an account is created.
 *
 * The plugin's own login block and login page can show the buttons themselves
 * (includes/frontend/class-social-buttons.php, switched on per provider under Settings). A site
 * can also enqueue the `ace-social-signin` script (or read google_config()) and mount the
 * button where it wants it.
 *
 * A provider proves who someone is; it does not replace this plugin's own rules. Every
 * provider sign-in passes admit(): the lockout is checked first, and an account that needs a
 * second step is sent to the login form with a single-use proof in place of its password, so
 * the usual two-factor prompt, trusted devices, verification and redirects all still apply.
 *
 * Filters: acemedia_social_signin_allow_registration, acemedia_social_signin_username,
 *          acemedia_social_signin_redirect, acemedia_social_signin_send_core_email,
 *          acemedia_social_signin_lazy, acemedia_social_signin_require_second_factor,
 *          acemedia_social_signin_show_buttons.
 * Actions: acemedia_social_signin_registered, acemedia_social_signin_login.
 */
namespace AceLoginBlock\Auth;

defined('ABSPATH') || exit;

final class Social_Signin {
    public const SCRIPT = 'ace-social-signin';
    public const PROVIDER_META = '_ace_signin_provider';
    public const OPTION = 'acemedia_social_signin';
    /** Marks a proof so the passkey token filter leaves it to this class. */
    public const PROOF_PREFIX = 'sp';
    private const PROOF_TRANSIENT = 'ace_social_proof_';
    private const PROOF_TTL = 300;
    private const GOOGLE_ACTION = 'googlesitekit_auth';
    private const GOOGLE_MODULE = 'sign-in-with-google';
    private const GOOGLE_SETTINGS = 'googlesitekit_sign-in-with-google_settings';
    private const GOOGLE_AUTH_CLASS = '\\Google\\Site_Kit\\Modules\\Sign_In_With_Google\\Authenticator';

    /** User id created during this request by a provider sign-in, or 0. */
    private static $created = 0;
    /** Provider whose proof was accepted as the first factor in this request, or ''. */
    private static $proved_by = '';

    public static function boot() {
        add_action('wp_enqueue_scripts', [self::class, 'register_script'], 5);
        add_action('login_enqueue_scripts', [self::class, 'register_script'], 5);
        add_action('login_init', [self::class, 'guard_google_request'], 1);
        add_action('login_form_ace_google_disconnect', [self::class, 'handle_google_disconnect']);
        add_filter('authenticate', [self::class, 'authenticate_with_proof'], 15, 3);
        add_filter('wp_login_errors', [self::class, 'login_page_messages']);
        add_filter('googlesitekit_' . self::GOOGLE_MODULE . '_tag_blocked', [self::class, 'maybe_block_eager_tag']);
    }

    /**
     * What a page needs to show a Google button, or null when Google sign-in is not available
     * (Site Kit missing, the module off, or no client ID). Every value is public and the same
     * for every visitor, so it is safe in cached guest HTML.
     */
    public static function google_config() {
        if (!class_exists(self::GOOGLE_AUTH_CLASS)) {
            return null;
        }
        if (!in_array(self::GOOGLE_MODULE, (array) get_option('googlesitekit_active_modules', []), true)) {
            return null;
        }
        $settings = (array) get_option(self::GOOGLE_SETTINGS, []);
        $client_id = trim((string) ($settings['clientID'] ?? ''));
        if ('' === $client_id) {
            return null;
        }
        $auth = self::GOOGLE_AUTH_CLASS;
        // Site Kit's own names. If a later Site Kit drops one, offer nothing rather than fail.
        foreach (['COOKIE_NONCE', 'NONCE_TTL', 'COOKIE_REDIRECT_TO', 'CONNECT_EXISTING_USER_NONCE_ACTION'] as $name) {
            if (!defined($auth . '::' . $name)) {
                return null;
            }
        }
        if (!is_callable([$auth, 'get_cookie_path'])) {
            return null;
        }
        return [
            'clientID' => $client_id,
            'loginURI' => add_query_arg('action', self::GOOGLE_ACTION, wp_login_url()),
            'nonceCookie' => constant($auth . '::COOKIE_NONCE'),
            'nonceTTL' => (int) constant($auth . '::NONCE_TTL'),
            'redirectCookie' => constant($auth . '::COOKIE_REDIRECT_TO'),
            'cookiePath' => (string) $auth::get_cookie_path(),
            'errorPrefix' => 'googlesitekit_auth',
        ];
    }

    /** Why Google sign-in is or is not available: 'ready', 'no-sitekit', 'module-off' or 'no-client'. */
    public static function google_status() {
        if (!class_exists(self::GOOGLE_AUTH_CLASS)) {
            return 'no-sitekit';
        }
        if (!in_array(self::GOOGLE_MODULE, (array) get_option('googlesitekit_active_modules', []), true)) {
            return 'module-off';
        }
        return self::google_config() ? 'ready' : 'no-client';
    }

    /**
     * Which providers the plugin adds to its login block and login page by itself. Both are off
     * until a site owner ticks them, so an update never puts a new button on a site.
     */
    public static function settings() {
        $raw = get_option(self::OPTION, []);
        $raw = is_array($raw) ? $raw : [];
        return [
            'google' => !empty($raw['google']),
            'discord' => !empty($raw['discord']),
        ];
    }

    /**
     * Whether the plugin itself should draw this provider's button. $context is 'block' (added
     * under the login block), 'login' (wp-login.php) or 'placed' (a Social sign-in block someone
     * put on the page, which is its own opt-in and needs no tick box).
     */
    public static function shows($provider, $context = 'block') {
        $config = self::config();
        $show = !empty($config[$provider]) && ('placed' === $context || !empty(self::settings()[$provider]));
        return (bool) apply_filters('acemedia_social_signin_show_buttons', $show, $provider, $context);
    }

    /** The login form people use: the chosen login page when there is one, else wp-login.php. */
    public static function login_page_url(array $args = []) {
        $page_id = (int) get_option('acemedia_login_block_custom_page', 0);
        $url = $page_id && 'publish' === get_post_status($page_id) ? get_permalink($page_id) : '';
        $url = $url ?: wp_login_url();
        return $args ? add_query_arg(array_map('rawurlencode', $args), $url) : $url;
    }

    /* ------------------------------------------------------- the login process */

    /**
     * Every provider sign-in comes through here once the provider has proved who the person is
     * and before any cookie is set. Returns true to let them in now, or the address to send
     * them to instead: the login form for their second step, or with a "locked" notice.
     */
    public static function admit(\WP_User $user, $provider, $redirect = '') {
        if (self::locked($user)) {
            return self::login_page_url(['ace_signin' => sanitize_key($provider) . '-locked']);
        }
        $step = self::second_step_url($user, $provider, $redirect);
        return '' === $step ? true : $step;
    }

    /** Whether the lockout holds this account or address back, as it would a correct password. */
    public static function locked(\WP_User $user) {
        $locked = Login_Lockout::instance()->check_lockout($user, $user->user_login, '');
        if (!is_wp_error($locked)) {
            return false;
        }
        // Lets the lockout log record the blocked attempt, as it does for a password.
        do_action('wp_login_failed', $user->user_login, $locked);
        return true;
    }

    /**
     * '' when this account may be let in now. Otherwise the login form's address, carrying a
     * single-use proof that stands in for the password while the second step is completed.
     */
    public static function second_step_url(\WP_User $user, $provider, $redirect = '') {
        $provider = sanitize_key($provider);
        $needs = Two_Factor::get_instance()->needs_second_step($user);
        if (!apply_filters('acemedia_social_signin_require_second_factor', $needs, $user, $provider)) {
            return '';
        }
        $token = self::PROOF_PREFIX . bin2hex(random_bytes(24));
        set_transient(self::PROOF_TRANSIENT . $token, ['user_id' => (int) $user->ID, 'provider' => $provider], self::PROOF_TTL);
        $args = ['ace_proof' => $token, 'ace_user' => $user->user_login];
        $redirect = wp_validate_redirect((string) $redirect, '');
        if ('' !== $redirect) {
            $args['redirect_to'] = $redirect;
        }
        return self::login_page_url($args);
    }

    /** True when a client address is locked out, before a provider is even asked. */
    public static function address_locked() {
        return is_wp_error(Login_Lockout::instance()->check_lockout(null, '', ''));
    }

    private static function proof($token) {
        $token = is_string($token) ? $token : '';
        if (0 !== strpos($token, self::PROOF_PREFIX) || !preg_match('/^[a-z0-9]{20,80}$/', $token)) {
            return null;
        }
        $data = get_transient(self::PROOF_TRANSIENT . $token);
        return is_array($data) && !empty($data['user_id']) ? $data : null;
    }

    private static function proof_matches(\WP_User $user, $username) {
        $username = (string) $username;
        return '' !== $username && (hash_equals((string) $user->user_login, $username) || hash_equals((string) $user->user_email, $username));
    }

    /** Read-only look at a proof, for the request that decides which second step to offer. */
    public static function inspect_proof($token, $username) {
        $data = self::proof($token);
        $user = $data ? get_user_by('id', (int) $data['user_id']) : false;
        return $user && self::proof_matches($user, $username) ? $user : false;
    }

    /**
     * The final login request: a provider's proof stands in for the password, once. Everything
     * after this in the authenticate chain (lockout, verification, the second factor) runs as usual.
     */
    public static function authenticate_with_proof($user, $username, $password) {
        if (is_wp_error($user)) {
            return $user;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the single-use proof is the credential, as a password would be.
        $token = isset($_POST['acemedia_passkey_password_token']) ? sanitize_text_field(wp_unslash($_POST['acemedia_passkey_password_token'])) : '';
        if (0 !== strpos($token, self::PROOF_PREFIX)) {
            return $user;
        }
        $data = self::proof($token);
        $target = $data ? get_user_by('id', (int) $data['user_id']) : false;
        // delete_transient() is true for one request only, so a proof cannot be replayed.
        if (!$target || !self::proof_matches($target, $username) || !delete_transient(self::PROOF_TRANSIENT . $token)) {
            return new \WP_Error('ace_social_proof_invalid', __('That sign-in has expired. Please start again.', 'acemedia-login-block'));
        }
        self::$proved_by = (string) $data['provider'];
        add_action('wp_login', [self::class, 'after_proof_login'], 20, 2);
        add_filter('login_redirect', [self::class, 'after_proof_redirect'], 99, 3);
        return apply_filters('wp_authenticate_user', $target, $password);
    }

    public static function after_proof_login($login, $user) {
        if ('' !== self::$proved_by && $user instanceof \WP_User) {
            do_action('acemedia_social_signin_login', $user, self::$proved_by, false);
        }
    }

    public static function after_proof_redirect($to, $requested, $user) {
        if ('' === self::$proved_by || !$user instanceof \WP_User) {
            return $to;
        }
        $to = (string) apply_filters('acemedia_social_signin_redirect', $to, $user, false, self::$proved_by);
        return wp_validate_redirect($to, home_url('/'));
    }

    /** What to tell someone after a provider round trip. '' for results that need no words. */
    public static function messages() {
        return [
            'second-step' => __('One more step: confirm it is you to finish signing in.', 'acemedia-login-block'),
            'google-linked' => __('Google is now connected to your account.', 'acemedia-login-block'),
            'google-unlinked' => __('Google has been disconnected from your account.', 'acemedia-login-block'),
            'google-failed' => __('Google sign-in did not work. Please try again.', 'acemedia-login-block'),
            'google-closed' => __('Google sign-in did not find an account, and new accounts are not being created at the moment.', 'acemedia-login-block'),
            'google-locked' => __('Too many failed login attempts. Please try again later.', 'acemedia-login-block'),
            'discord-locked' => __('Too many failed login attempts. Please try again later.', 'acemedia-login-block'),
            'discord-linked' => __('Discord is now connected to your account.', 'acemedia-login-block'),
            'discord-unlinked' => __('Discord has been disconnected from your account.', 'acemedia-login-block'),
            'discord-taken' => __('That Discord account is already connected to another account here.', 'acemedia-login-block'),
            'discord-login-first' => __('Log in first, then connect Discord from your account.', 'acemedia-login-block'),
            'discord-cancelled' => __('Discord sign-in was cancelled.', 'acemedia-login-block'),
            'discord-expired' => __('That sign-in took too long. Please try again.', 'acemedia-login-block'),
            'discord-failed' => __('Discord sign-in did not work. Please try again.', 'acemedia-login-block'),
            'discord-unavailable' => __('Discord sign-in is not available at the moment.', 'acemedia-login-block'),
            'discord-no-email' => __('Your Discord account needs a verified email address before it can be used here.', 'acemedia-login-block'),
            'discord-email-exists' => __('An account with that email address already exists. Log in, then connect Discord from your account.', 'acemedia-login-block'),
            'discord-closed' => __('New accounts are not being created at the moment.', 'acemedia-login-block'),
            'discord-needs-2fa' => __('This account cannot be opened with Discord. Log in with your username and password.', 'acemedia-login-block'),
        ];
    }

    /** wp-login.php: say what happened after a provider sent someone back here. */
    public static function login_page_messages($errors) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a display code, looked up in a fixed list.
        $code = isset($_GET['ace_signin']) ? sanitize_key(wp_unslash($_GET['ace_signin'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ('' === $code && !empty($_GET['ace_proof'])) {
            $code = 'second-step';
        }
        $messages = self::messages();
        if ('' !== $code && isset($messages[$code]) && $errors instanceof \WP_Error) {
            $notice = in_array($code, ['second-step', 'google-linked', 'google-unlinked', 'discord-linked', 'discord-unlinked'], true);
            $errors->add('ace_signin_' . $code, esc_html($messages[$code]), $notice ? 'message' : 'error');
        }
        return $errors;
    }

    /** Where Site Kit records which Google account a member has linked. */
    private static function google_meta_key() {
        global $wpdb;
        return $wpdb->get_blog_prefix() . 'googlesitekitpersistent_siwg_google_user_hid';
    }

    public static function google_connected($user_id) {
        return '' !== (string) get_user_meta((int) $user_id, self::google_meta_key(), true);
    }

    /**
     * For a signed-in member's "connect Google" button: pass as `connectNonce` to mountGoogle.
     * Site Kit ties the link to this session with it. '' when Google sign-in is off.
     */
    public static function google_connect_nonce() {
        if (!is_user_logged_in() || !self::google_config()) {
            return '';
        }
        return wp_create_nonce(constant(self::GOOGLE_AUTH_CLASS . '::CONNECT_EXISTING_USER_NONCE_ACTION'));
    }

    public static function disconnect_google($user_id) {
        $user_id = (int) $user_id;
        if (!$user_id || !self::google_connected($user_id)) {
            return false;
        }
        delete_user_meta($user_id, self::google_meta_key());
        do_action('acemedia_social_signin_disconnected', $user_id, 'google');
        return true;
    }

    /** A signed-in member's link to unlink Google, for a "Connected accounts" screen. */
    public static function google_disconnect_url($redirect_to = '') {
        return wp_nonce_url(add_query_arg(['action' => 'ace_google_disconnect', 'redirect_to' => rawurlencode((string) $redirect_to)], wp_login_url()), 'ace_google_disconnect');
    }

    public static function handle_google_disconnect() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- the nonce is verified below, and the address is validated on the next line.
        $raw = isset($_GET['redirect_to']) && is_string($_GET['redirect_to']) ? rawurldecode(wp_unslash($_GET['redirect_to'])) : '';
        $redirect = wp_validate_redirect($raw, home_url('/'));
        $uid = get_current_user_id();
        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        $ok = $uid && wp_verify_nonce($nonce, 'ace_google_disconnect');
        if ($ok) {
            self::disconnect_google($uid);
        }
        nocache_headers();
        wp_safe_redirect(add_query_arg('ace_signin', $ok ? 'google-unlinked' : 'google-failed', $redirect));
        exit;
    }

    /** Public config for every provider, keyed by provider. A provider that is off is null. */
    public static function config() {
        return ['google' => self::google_config(), 'discord' => class_exists(Discord_Signin::class) ? Discord_Signin::public_config() : null];
    }

    public static function script_url() {
        return ACEMEDIA_LOGIN_BLOCK_URL . 'public/social-signin.js?ver=' . (string) @filemtime(ACEMEDIA_LOGIN_BLOCK_PATH . 'public/social-signin.js');
    }

    /** Registered, never enqueued here: the site decides which pages carry it. */
    public static function register_script() {
        if (wp_script_is(self::SCRIPT, 'registered')) {
            return;
        }
        wp_register_script(self::SCRIPT, ACEMEDIA_LOGIN_BLOCK_URL . 'public/social-signin.js', [], (string) @filemtime(ACEMEDIA_LOGIN_BLOCK_PATH . 'public/social-signin.js'), true);
        $data = self::config() + ['messages' => self::messages()];
        wp_add_inline_script(self::SCRIPT, 'window.aceSocialSignin = Object.assign(window.aceSocialSignin || {}, ' . wp_json_encode($data) . ');', 'before');
    }

    /**
     * Site Kit prints Google's library and its own script in the footer of every front-end
     * page. A site that mounts the button itself can turn that off for the front end with
     * `add_filter('acemedia_social_signin_lazy', '__return_true')`. The login page keeps it.
     */
    public static function maybe_block_eager_tag($blocked) {
        if ($blocked || is_admin()) {
            return $blocked;
        }
        $on_login = isset($GLOBALS['pagenow']) && 'wp-login.php' === $GLOBALS['pagenow'];
        if ($on_login) {
            return $blocked;
        }
        // A page that carries this plugin's own Google button loads the library itself, on demand.
        $own = is_singular() && ((self::shows('google') && has_block('acemedia/login-block')) || has_block('acemedia/social-signin') || has_block('acemedia/connected-accounts'));
        return (bool) apply_filters('acemedia_social_signin_lazy', $own);
    }

    private static function is_google_request() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Site Kit verifies its own nonce cookie.
        return isset($_REQUEST['action']) && self::GOOGLE_ACTION === $_REQUEST['action'] && 'POST' === ($_SERVER['REQUEST_METHOD'] ?? '');
    }

    /** Runs before Site Kit handles the sign-in, and applies the site's rules to this request only. */
    public static function guard_google_request() {
        if (!self::is_google_request()) {
            return;
        }
        if (!is_user_logged_in()) {
            // A locked-out address is turned away before Google's answer is even read.
            if (self::address_locked()) {
                self::leave(self::login_page_url(['ace_signin' => 'google-locked']));
            }
            // Site Kit names the member (wp_set_current_user) just before it sets their cookie.
            // That is the moment to apply the lockout and second-step rules.
            add_action('set_current_user', [self::class, 'gate_google'], 1);
        }
        // Site Kit creates an account when registration is open. Let the site say no (a locked
        // sign-up, an invite-only period) without changing the stored setting.
        // A site's answer usually reads this same option, so never ask while already asking.
        add_filter('option_users_can_register', static function ($open) {
            static $asking = false;
            if ($asking || !$open) {
                return $open;
            }
            $asking = true;
            try {
                $allowed = (bool) apply_filters('acemedia_social_signin_allow_registration', true, 'google');
            } finally {
                $asking = false;
            }
            return $allowed ? $open : 0;
        });
        add_filter('wp_pre_insert_user_data', [self::class, 'name_new_account'], 10, 4);
        add_action('user_register', [self::class, 'on_registered'], 5, 1);
        $send = static function ($value) {
            return $value && apply_filters('acemedia_social_signin_send_core_email', true, 'google');
        };
        add_filter('wp_send_new_user_notification_to_user', $send);
        add_filter('wp_send_new_user_notification_to_admin', $send);
        add_filter('login_redirect', static function ($to, $requested, $user) {
            if (!$user instanceof \WP_User) {
                return $to;
            }
            $to = (string) apply_filters('acemedia_social_signin_redirect', $to, $user, self::$created === (int) $user->ID, 'google');
            return wp_validate_redirect($to, home_url('/'));
        }, 99, 3);
        add_action('wp_login', static function ($login, $user) {
            if ($user instanceof \WP_User) {
                do_action('acemedia_social_signin_login', $user, 'google', self::$created === (int) $user->ID);
            }
        }, 20, 2);
    }

    public static function gate_google() {
        $user = wp_get_current_user();
        if (!$user instanceof \WP_User || !$user->exists()) {
            return;
        }
        remove_action('set_current_user', [self::class, 'gate_google'], 1);
        $cookie = constant(self::GOOGLE_AUTH_CLASS . '::COOKIE_REDIRECT_TO');
        $redirect = isset($_COOKIE[$cookie]) && is_string($_COOKIE[$cookie]) ? esc_url_raw(wp_unslash($_COOKIE[$cookie])) : '';
        $result = self::admit($user, 'google', $redirect);
        if (true === $result) {
            return;
        }
        wp_set_current_user(0);
        // Nothing has been set yet, but make sure no session leaves with this response.
        wp_clear_auth_cookie();
        self::leave($result);
    }

    private static function leave($url) {
        nocache_headers();
        wp_safe_redirect($url);
        exit;
    }

    /**
     * Site Kit uses the email address as the username. WordPress then derives the public
     * nicename from it, which puts the address into author and member URLs. Give the new
     * account a handle built from the person's name (or the part before the @) instead.
     */
    public static function name_new_account($data, $update, $user_id, $userdata) {
        if ($update || empty($data['user_login']) || !is_email($data['user_login'])) {
            return $data;
        }
        $login = self::unique_handle((string) ($data['display_name'] ?? ''), (string) $data['user_login']);
        $login = (string) apply_filters('acemedia_social_signin_username', $login, $userdata, 'google');
        if ('' === $login || is_email($login) || username_exists($login)) {
            return $data;
        }
        $data['user_login'] = $login;
        $data['user_nicename'] = sanitize_title($login);
        return $data;
    }

    /**
     * A free username built from a person's name, falling back to the part of their email
     * before the @, then to "member". Lower-case letters and digits only, numbered if taken.
     */
    public static function unique_handle($name, $email = '') {
        $local = (string) strstr((string) $email, '@', true);
        $base = self::slug('' !== trim((string) $name) ? $name : $local);
        if (strlen($base) < 3) {
            $base = self::slug($local);
        }
        if (strlen($base) < 3) {
            $base = 'member';
        }
        $base = substr($base, 0, 40);
        $login = $base;
        $n = 1;
        while (username_exists($login) || get_user_by('slug', $login)) {
            $n++;
            $login = $base . $n;
            if ($n > 500) {
                $login = $base . wp_rand(1000, 999999);
                break;
            }
        }
        return $login;
    }

    private static function slug($text) {
        $text = remove_accents((string) $text);
        return trim((string) preg_replace('/[^a-z0-9]+/', '', strtolower($text)));
    }

    public static function on_registered($user_id) {
        $user_id = (int) $user_id;
        if (!$user_id) {
            return;
        }
        self::$created = $user_id;
        update_user_meta($user_id, self::PROVIDER_META, 'google');
        do_action('acemedia_social_signin_registered', $user_id, 'google');
    }
}
Social_Signin::boot();
