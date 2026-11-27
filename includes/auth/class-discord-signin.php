<?php
/**
 * Sign in with Discord, and connect a Discord account to an existing member.
 *
 * Identity only: it proves who someone is. It never reads their servers or roles, keeps no
 * Discord token, and grants nothing beyond an ordinary account.
 *
 * Flow (all on wp-login.php, so the signed-in user is known without a REST nonce):
 *   ?action=ace_discord_start&mode=login|connect&redirect_to=...   -> Discord's consent screen
 *   ?action=ace_discord_callback&code=...&state=...                -> back here
 *   ?action=ace_discord_disconnect&_wpnonce=...                    -> unlink (signed-in member)
 *
 * What the callback does:
 *   signed in                      -> link this Discord account to the member
 *   signed out, Discord id linked  -> log that member in
 *   signed out, verified email matches an account -> link it and log in (same proof as a
 *                                    password reset); filter acemedia_discord_signin_link_by_email
 *   signed out, new                -> create an account, when the site allows it
 *
 * Every outcome returns to redirect_to with ?ace_signin=<result>, so the site can say what
 * happened in its own UI. Hooks are the ones in class-social-signin.php, with provider
 * 'discord', plus acemedia_discord_signin_require_mfa.
 *
 * Before anyone is logged in, Social_Signin::admit() applies the lockout and sends an account
 * that uses two-step verification to the login form for its second step.
 */
namespace AceLoginBlock\Auth;

defined('ABSPATH') || exit;

final class Discord_Signin {
    public const OPTION = 'acemedia_discord_signin';
    public const META_ID = '_ace_discord_id';
    public const META_NAME = '_ace_discord_username';
    public const META_AVATAR = '_ace_discord_avatar';
    private const COOKIE = 'ace_discord_state';
    private const STATE_TTL = 600;
    private const API = 'https://discord.com/api/v10';
    private const AUTHORIZE = 'https://discord.com/oauth2/authorize';

    public static function boot() {
        add_action('login_form_ace_discord_start', [self::class, 'start']);
        add_action('login_form_ace_discord_callback', [self::class, 'callback']);
        add_action('login_form_ace_discord_disconnect', [self::class, 'disconnect']);
    }

    /* ---------------------------------------------------------------- settings */

    /** Client id and secret. Constants win, so a host can keep the secret out of the database. */
    public static function settings() {
        $raw = get_option(self::OPTION, []);
        $raw = is_array($raw) ? $raw : [];
        $id = defined('ACEMEDIA_DISCORD_CLIENT_ID') ? (string) ACEMEDIA_DISCORD_CLIENT_ID : (string) ($raw['client_id'] ?? '');
        // Saved secrets are encrypted at rest; one saved by an earlier version is read as it is.
        $secret = defined('ACEMEDIA_DISCORD_CLIENT_SECRET') ? (string) ACEMEDIA_DISCORD_CLIENT_SECRET : (string) acemedia_login_block_decrypt((string) ($raw['client_secret'] ?? ''));
        return [
            'enabled' => !empty($raw['enabled']) || (defined('ACEMEDIA_DISCORD_CLIENT_ID') && defined('ACEMEDIA_DISCORD_CLIENT_SECRET')),
            'client_id' => trim($id),
            'client_secret' => trim($secret),
        ];
    }

    public static function ready() {
        $s = self::settings();
        return $s['enabled'] && '' !== $s['client_id'] && '' !== $s['client_secret'];
    }

    private static function action_url($action, array $args = []) {
        return add_query_arg(array_merge(['action' => $action], $args), wp_login_url());
    }

    /** The address to enter as the Redirect in Discord's developer portal. */
    public static function redirect_uri() {
        return self::action_url('ace_discord_callback');
    }

    /** What a page needs to offer the button, or null when Discord sign-in is off. Public values only. */
    public static function public_config() {
        if (!self::ready()) {
            return null;
        }
        return ['startURL' => self::action_url('ace_discord_start')];
    }

    /** A signed-in member's link, for a "Connected accounts" screen. */
    public static function connection($user_id) {
        $user_id = (int) $user_id;
        $id = $user_id ? (string) get_user_meta($user_id, self::META_ID, true) : '';
        if ('' === $id) {
            return null;
        }
        return [
            'id' => $id,
            'username' => (string) get_user_meta($user_id, self::META_NAME, true),
            'avatar' => (string) get_user_meta($user_id, self::META_AVATAR, true),
        ];
    }

    public static function connect_url($redirect_to = '') {
        return self::action_url('ace_discord_start', ['mode' => 'connect', 'redirect_to' => rawurlencode((string) $redirect_to)]);
    }

    public static function disconnect_url($redirect_to = '') {
        return wp_nonce_url(self::action_url('ace_discord_disconnect', ['redirect_to' => rawurlencode((string) $redirect_to)]), 'ace_discord_disconnect');
    }

    public static function user_by_discord_id($discord_id) {
        $discord_id = (string) $discord_id;
        if (!preg_match('/^\d{5,25}$/', $discord_id)) {
            return null;
        }
        $found = get_users(['meta_key' => self::META_ID, 'meta_value' => $discord_id, 'number' => 2, 'fields' => 'ID']);
        return 1 === count($found) ? get_userdata((int) $found[0]) : null;
    }

    /* -------------------------------------------------------------------- flow */

    private static function cookie_path() {
        $path = (string) wp_parse_url(wp_login_url(), PHP_URL_PATH);
        $dir = rtrim(dirname($path), '/');
        return '' === $dir ? '/' : $dir;
    }

    private static function set_state_cookie($value, $ttl) {
        if (headers_sent()) {
            return;
        }
        setcookie(self::COOKIE, $value, [
            'expires' => $ttl > 0 ? time() + $ttl : time() - 3600,
            'path' => self::cookie_path(),
            'domain' => defined('COOKIE_DOMAIN') && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function clean_redirect($raw) {
        $raw = is_string($raw) ? rawurldecode(wp_unslash($raw)) : '';
        return wp_validate_redirect($raw, home_url('/'));
    }

    /** Leave, saying what happened. Codes are short and safe to show in a URL. */
    private static function finish($redirect, $result, $user = null, $is_new = false) {
        $redirect = $redirect ?: home_url('/');
        if ($user instanceof \WP_User && in_array($result, ['discord-login', 'discord-joined'], true)) {
            // The same filter a password login passes through, so per role redirects apply.
            $redirect = (string) apply_filters('login_redirect', $redirect, $redirect, $user);
            $redirect = (string) apply_filters('acemedia_social_signin_redirect', $redirect, $user, $is_new, 'discord');
            $redirect = wp_validate_redirect($redirect, home_url('/'));
        }
        nocache_headers();
        wp_safe_redirect(add_query_arg('ace_signin', rawurlencode($result), $redirect));
        exit;
    }

    public static function start() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- starts a flow; the state cookie guards the return, and clean_redirect() unslashes and validates the address.
        $redirect = self::clean_redirect($_GET['redirect_to'] ?? '');
        $mode = isset($_GET['mode']) && 'connect' === $_GET['mode'] ? 'connect' : 'login';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
        if (!self::ready()) {
            self::finish($redirect, 'discord-unavailable');
        }
        if ('connect' === $mode && !is_user_logged_in()) {
            self::finish($redirect, 'discord-login-first');
        }
        if ('login' === $mode && !is_user_logged_in() && Social_Signin::address_locked()) {
            self::finish($redirect, 'discord-locked');
        }
        $state = bin2hex(random_bytes(16));
        set_transient('ace_dc_' . $state, ['mode' => $mode, 'redirect' => $redirect, 'uid' => get_current_user_id()], self::STATE_TTL);
        self::set_state_cookie($state, self::STATE_TTL);
        nocache_headers();
        // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- fixed Discord address.
        wp_redirect(add_query_arg([
            'client_id' => rawurlencode(self::settings()['client_id']),
            'response_type' => 'code',
            'scope' => rawurlencode('identify email'),
            'redirect_uri' => rawurlencode(self::redirect_uri()),
            'state' => $state,
            'prompt' => 'consent',
        ], self::AUTHORIZE));
        exit;
    }

    public static function callback() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- guarded by the single-use state below; the state is reduced to hex, and the code is only ever sent to Discord.
        $state = isset($_GET['state']) ? preg_replace('/[^a-f0-9]/', '', (string) wp_unslash($_GET['state'])) : '';
        $code = isset($_GET['code']) ? (string) wp_unslash($_GET['code']) : '';
        $denied = !empty($_GET['error']);
        // phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
        $cookie = isset($_COOKIE[self::COOKIE]) ? preg_replace('/[^a-f0-9]/', '', (string) wp_unslash($_COOKIE[self::COOKIE])) : '';
        self::set_state_cookie('', 0);
        $saved = 32 === strlen($state) ? get_transient('ace_dc_' . $state) : false;
        if (32 === strlen($state)) {
            delete_transient('ace_dc_' . $state);
        }
        if (!is_array($saved) || '' === $cookie || !hash_equals($cookie, $state)) {
            self::finish(home_url('/'), 'discord-expired');
        }
        $redirect = (string) $saved['redirect'];
        if ($denied || '' === $code) {
            self::finish($redirect, 'discord-cancelled');
        }
        if (!self::ready()) {
            self::finish($redirect, 'discord-unavailable');
        }
        $profile = self::fetch_profile($code);
        if (is_wp_error($profile)) {
            self::finish($redirect, 'discord-failed');
        }
        $mode = (string) $saved['mode'];
        $current = get_current_user_id();

        // A connect must finish as the member who started it.
        if ('connect' === $mode) {
            if (!$current || $current !== (int) $saved['uid']) {
                self::finish($redirect, 'discord-login-first');
            }
            self::finish($redirect, self::link($current, $profile));
        }
        if ($current) {
            self::finish($redirect, self::link($current, $profile));
        }

        $user = self::user_by_discord_id($profile['id']);
        if ($user) {
            if (self::needs_stronger_proof($user, $profile)) {
                self::finish($redirect, 'discord-needs-2fa');
            }
            self::enter($user, $profile, $redirect, false);
        }

        if ('' === $profile['email'] || !$profile['verified']) {
            self::finish($redirect, 'discord-no-email');
        }
        $match = get_user_by('email', $profile['email']);
        if ($match) {
            // Their address already has an account here. Discord has verified that they own the
            // address, which is the same proof a password reset asks for, so link and log in.
            // A site can refuse with the filter and send people to connect from their settings.
            if (!apply_filters('acemedia_discord_signin_link_by_email', true, $match, $profile)) {
                self::finish($redirect, 'discord-email-exists');
            }
            if (self::needs_stronger_proof($match, $profile)) {
                self::finish($redirect, 'discord-needs-2fa');
            }
            if ('' !== (string) get_user_meta($match->ID, self::META_ID, true)) {
                // That account is already tied to a different Discord account.
                self::finish($redirect, 'discord-email-exists');
            }
            self::enter($match, $profile, $redirect, false, true);
        }
        $open = (bool) get_option('users_can_register') && (bool) apply_filters('acemedia_social_signin_allow_registration', true, 'discord');
        if (!$open) {
            self::finish($redirect, 'discord-closed');
        }
        $user = self::create_user($profile);
        if (is_wp_error($user)) {
            self::finish($redirect, 'discord-failed');
        }
        self::enter($user, $profile, $redirect, true);
    }

    /** Discord has proved who this is. Apply the plugin's own login rules, then let them in. */
    private static function enter(\WP_User $user, array $profile, $redirect, $is_new, $link = false) {
        if (Social_Signin::locked($user)) {
            self::finish($redirect, 'discord-locked');
        }
        if ($link) {
            self::store((int) $user->ID, $profile);
            do_action('acemedia_social_signin_connected', (int) $user->ID, 'discord', $profile);
        }
        $step = Social_Signin::second_step_url($user, 'discord', $redirect);
        if ('' !== $step) {
            nocache_headers();
            wp_safe_redirect($step);
            exit;
        }
        self::sign_in($user, $profile, $is_new);
        self::finish($redirect, $is_new ? 'discord-joined' : 'discord-login', $user, $is_new);
    }

    public static function disconnect() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- the nonce is verified below; clean_redirect() unslashes and validates the address.
        $redirect = self::clean_redirect($_GET['redirect_to'] ?? '');
        $uid = get_current_user_id();
        if (!$uid || !wp_verify_nonce(isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '', 'ace_discord_disconnect')) {
            self::finish($redirect, 'discord-login-first');
        }
        delete_user_meta($uid, self::META_ID);
        delete_user_meta($uid, self::META_NAME);
        delete_user_meta($uid, self::META_AVATAR);
        do_action('acemedia_social_signin_disconnected', $uid, 'discord');
        self::finish($redirect, 'discord-unlinked');
    }

    /* ----------------------------------------------------------------- helpers */

    /** Swap the code for a token, read the profile, and drop the token. */
    private static function fetch_profile($code) {
        $s = self::settings();
        $token = wp_remote_post(self::API . '/oauth2/token', [
            'timeout' => 15,
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'],
            'body' => [
                'client_id' => $s['client_id'],
                'client_secret' => $s['client_secret'],
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => self::redirect_uri(),
            ],
        ]);
        if (is_wp_error($token) || 200 !== (int) wp_remote_retrieve_response_code($token)) {
            return new \WP_Error('ace_discord_token', 'Discord did not accept the sign-in.');
        }
        $data = json_decode((string) wp_remote_retrieve_body($token), true);
        $access = is_array($data) ? (string) ($data['access_token'] ?? '') : '';
        if ('' === $access) {
            return new \WP_Error('ace_discord_token', 'Discord did not accept the sign-in.');
        }
        $me = wp_remote_get(self::API . '/users/@me', ['timeout' => 15, 'headers' => ['Authorization' => 'Bearer ' . $access, 'Accept' => 'application/json']]);
        if (is_wp_error($me) || 200 !== (int) wp_remote_retrieve_response_code($me)) {
            return new \WP_Error('ace_discord_profile', 'Discord did not return a profile.');
        }
        $p = json_decode((string) wp_remote_retrieve_body($me), true);
        $id = is_array($p) ? (string) ($p['id'] ?? '') : '';
        if (!preg_match('/^\d{5,25}$/', $id)) {
            return new \WP_Error('ace_discord_profile', 'Discord did not return a profile.');
        }
        $avatar = (string) ($p['avatar'] ?? '');
        return [
            'id' => $id,
            'username' => sanitize_text_field((string) ($p['username'] ?? '')),
            'name' => sanitize_text_field((string) ($p['global_name'] ?? '')),
            'email' => sanitize_email((string) ($p['email'] ?? '')),
            'verified' => !empty($p['verified']),
            'mfa' => !empty($p['mfa_enabled']),
            'avatar' => preg_match('/^[a-z0-9_]{6,64}$/i', $avatar) ? 'https://cdn.discordapp.com/avatars/' . $id . '/' . $avatar . '.png?size=128' : '',
        ];
    }

    private static function store(int $user_id, array $profile) {
        update_user_meta($user_id, self::META_ID, $profile['id']);
        update_user_meta($user_id, self::META_NAME, $profile['username']);
        update_user_meta($user_id, self::META_AVATAR, $profile['avatar']);
    }

    /** Link a Discord account to a signed-in member. Returns the result code. */
    private static function link(int $user_id, array $profile) {
        $owner = self::user_by_discord_id($profile['id']);
        if ($owner && (int) $owner->ID !== $user_id) {
            return 'discord-taken';
        }
        // The lookup above returns null when two accounts somehow hold the id; refuse then too.
        if (!$owner && get_users(['meta_key' => self::META_ID, 'meta_value' => $profile['id'], 'number' => 1, 'fields' => 'ID', 'exclude' => [$user_id]])) {
            return 'discord-taken';
        }
        self::store($user_id, $profile);
        do_action('acemedia_social_signin_connected', $user_id, 'discord', $profile);
        return 'discord-linked';
    }

    /**
     * An account that uses two-step verification is asked for it after Discord (see
     * Social_Signin::admit()), so nothing is refused here by default. A site that would rather
     * turn such a sign-in away outright can return true from the filter.
     */
    private static function needs_stronger_proof(\WP_User $user, array $profile) {
        return (bool) apply_filters('acemedia_discord_signin_require_mfa', false, $user, $profile);
    }

    private static function create_user(array $profile) {
        $login = Social_Signin::unique_handle('' !== $profile['name'] ? $profile['name'] : $profile['username'], $profile['email']);
        $login = (string) apply_filters('acemedia_social_signin_username', $login, $profile, 'discord');
        if ('' === $login || is_email($login) || username_exists($login)) {
            $login = Social_Signin::unique_handle($profile['username'], $profile['email']);
        }
        $user_id = wp_insert_user([
            'user_pass' => wp_generate_password(64),
            'user_login' => $login,
            'user_nicename' => sanitize_title($login),
            'user_email' => $profile['email'],
            'display_name' => '' !== $profile['name'] ? $profile['name'] : ('' !== $profile['username'] ? $profile['username'] : $login),
            'role' => get_option('default_role'),
        ]);
        if (is_wp_error($user_id)) {
            return $user_id;
        }
        self::store((int) $user_id, $profile);
        update_user_meta((int) $user_id, Social_Signin::PROVIDER_META, 'discord');
        if (apply_filters('acemedia_social_signin_send_core_email', true, 'discord')) {
            wp_send_new_user_notifications((int) $user_id);
        }
        do_action('acemedia_social_signin_registered', (int) $user_id, 'discord');
        return get_userdata((int) $user_id);
    }

    private static function sign_in(\WP_User $user, array $profile, $is_new) {
        self::store((int) $user->ID, $profile); // keep the name and avatar current
        wp_set_current_user($user->ID, $user->user_login);
        wp_set_auth_cookie($user->ID, true);
        do_action('wp_login', $user->user_login, $user);
        do_action('acemedia_social_signin_login', $user, 'discord', (bool) $is_new);
    }
}
Discord_Signin::boot();
