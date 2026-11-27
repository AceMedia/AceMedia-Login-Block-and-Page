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
 * Nothing here is switched on by default: a site enqueues the `ace-social-signin` script (or
 * reads google_config()) and mounts the button where it wants it.
 *
 * Filters: acemedia_social_signin_allow_registration, acemedia_social_signin_username,
 *          acemedia_social_signin_redirect, acemedia_social_signin_send_core_email,
 *          acemedia_social_signin_lazy.
 * Actions: acemedia_social_signin_registered, acemedia_social_signin_login.
 */
namespace AceLoginBlock\Auth;

defined('ABSPATH') || exit;

final class Social_Signin {
    public const SCRIPT = 'ace-social-signin';
    public const PROVIDER_META = '_ace_signin_provider';
    private const GOOGLE_ACTION = 'googlesitekit_auth';
    private const GOOGLE_MODULE = 'sign-in-with-google';
    private const GOOGLE_SETTINGS = 'googlesitekit_sign-in-with-google_settings';
    private const GOOGLE_AUTH_CLASS = '\\Google\\Site_Kit\\Modules\\Sign_In_With_Google\\Authenticator';

    /** User id created during this request by a provider sign-in, or 0. */
    private static $created = 0;

    public static function boot() {
        add_action('wp_enqueue_scripts', [self::class, 'register_script'], 5);
        add_action('login_enqueue_scripts', [self::class, 'register_script'], 5);
        add_action('login_init', [self::class, 'guard_google_request'], 1);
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
        wp_add_inline_script(self::SCRIPT, 'window.aceSocialSignin = Object.assign(window.aceSocialSignin || {}, ' . wp_json_encode(self::config()) . ');', 'before');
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
        return !$on_login && (bool) apply_filters('acemedia_social_signin_lazy', false);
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
