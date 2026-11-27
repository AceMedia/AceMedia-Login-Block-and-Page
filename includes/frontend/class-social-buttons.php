<?php
/**
 * The plugin's own social sign-in buttons.
 *
 * - Under the login block, once a provider's "Show the button" box is ticked in Settings.
 * - The "Social sign-in" block, to choose where they sit, their order and their wording.
 *   Placing it is the opt-in, so it needs no tick box.
 * - On wp-login.php: Discord only, because Site Kit already draws Google's button there.
 * - The "Connected accounts" block, where a signed-in member links or unlinks a provider.
 *
 * Nothing is printed, and no script or style is loaded, unless a provider is available: Site
 * Kit's Sign in with Google module for Google, saved application details for Discord.
 */
namespace AceLoginBlock\Frontend;

use AceLoginBlock\Auth\Social_Signin;
use AceLoginBlock\Auth\Discord_Signin;

defined('ABSPATH') || exit;

final class Social_Buttons {
    private const GOOGLE_TEXTS = ['continue_with', 'signin_with', 'signup_with'];
    private const DISCORD_ICON = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path fill="currentColor" d="M20.317 4.3698a19.7913 19.7913 0 00-4.8851-1.5152.0741.0741 0 00-.0785.0371c-.211.3753-.4447.8648-.6083 1.2495-1.8447-.2762-3.68-.2762-5.4868 0-.1636-.3933-.4058-.8742-.6177-1.2495a.077.077 0 00-.0785-.037 19.7363 19.7363 0 00-4.8852 1.515.0699.0699 0 00-.0321.0277C.5334 9.0458-.319 13.5799.0992 18.0578a.0824.0824 0 00.0312.0561c2.0528 1.5076 4.0413 2.4228 5.9929 3.0294a.0777.0777 0 00.0842-.0276c.4616-.6304.8731-1.2952 1.226-1.9942a.076.076 0 00-.0416-.1057c-.6528-.2476-1.2743-.5495-1.8722-.8923a.077.077 0 01-.0076-.1277c.1258-.0943.2517-.1923.3718-.2914a.0743.0743 0 01.0776-.0105c3.9278 1.7933 8.18 1.7933 12.0614 0a.0739.0739 0 01.0785.0095c.1202.099.246.1981.3728.2924a.077.077 0 01-.0066.1276 12.2986 12.2986 0 01-1.873.8914.0766.0766 0 00-.0407.1067c.3604.698.7719 1.3628 1.225 1.9932a.076.076 0 00.0842.0286c1.961-.6067 3.9495-1.5219 6.0023-3.0294a.077.077 0 00.0313-.0552c.5004-5.177-.8382-9.6739-3.5485-13.6604a.061.061 0 00-.0312-.0286zM8.02 15.3312c-1.1825 0-2.1569-1.0857-2.1569-2.419 0-1.3332.9555-2.4189 2.157-2.4189 1.2108 0 2.1757 1.0952 2.1568 2.419 0 1.3332-.9555 2.4189-2.1569 2.4189zm7.9748 0c-1.1825 0-2.1569-1.0857-2.1569-2.419 0-1.3332.9554-2.4189 2.1569-2.4189 1.2108 0 2.1757 1.0952 2.1568 2.419 0 1.3332-.946 2.4189-2.1568 2.4189Z"/></svg>';

    public static function boot() {
        add_action('init', [self::class, 'register_blocks']);
        add_action('enqueue_block_editor_assets', [self::class, 'editor_assets']);
        add_action('enqueue_block_assets', [self::class, 'editor_canvas_style']);
        add_filter('render_block_acemedia/login-block', [self::class, 'under_login_block'], 20, 2);
        add_action('wp_enqueue_scripts', [self::class, 'login_block_assets'], 20);
        add_action('login_enqueue_scripts', [self::class, 'login_page_assets'], 20);
        add_action('login_footer', [self::class, 'login_page_buttons']);
    }

    public static function assets() {
        Social_Signin::register_script();
        wp_enqueue_script(Social_Signin::SCRIPT);
        wp_enqueue_style('ace-social-signin', ACEMEDIA_LOGIN_BLOCK_URL . 'public/social-signin.css', [], (string) @filemtime(ACEMEDIA_LOGIN_BLOCK_PATH . 'public/social-signin.css'));
    }

    /**
     * The login form needs the script with no button on it in one case only: someone has just
     * come back from a provider (a site's own button, perhaps) with a result or a second step.
     */
    private static function returning() {
        if (!array_filter(Social_Signin::config())) {
            return false;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence only; the values are checked where they are used.
        return isset($_GET['ace_proof']) || isset($_GET['ace_signin']);
    }

    public static function login_block_assets() {
        if (self::returning() && has_block('acemedia/login-block')) {
            self::assets();
        }
    }

    public static function login_page_assets() {
        if (self::returning()) {
            self::assets();
        }
    }

    private static function is_login_page() {
        $page_id = (int) get_option('acemedia_login_block_custom_page', 0);
        return $page_id && is_page($page_id);
    }

    /**
     * The buttons. $args: providers (ordered list of 'google' and 'discord'), google_text,
     * discord_label, divider ('' for none), context ('block', 'login' or 'placed'), move_after (a CSS
     * selector the script moves the buttons behind, used on wp-login.php).
     * Returns '' when there is nothing to show, including for someone already signed in.
     */
    public static function render(array $args = []) {
        $args = wp_parse_args($args, [
            'providers' => ['google', 'discord'],
            'google_text' => 'continue_with',
            'discord_label' => '',
            'divider' => __('or', 'acemedia-login-block'),
            'context' => 'block',
            'move_after' => '',
            'class' => '',
        ]);
        if (is_user_logged_in()) {
            return '';
        }
        $buttons = '';
        foreach (array_unique((array) $args['providers']) as $provider) {
            if (!in_array($provider, ['google', 'discord'], true) || !Social_Signin::shows($provider, $args['context'])) {
                continue;
            }
            if ('google' === $provider) {
                $text = in_array($args['google_text'], self::GOOGLE_TEXTS, true) ? $args['google_text'] : 'continue_with';
                $buttons .= '<div class="ace-social-signin__google" data-ace-google data-text="' . esc_attr($text) . '"></div>';
                continue;
            }
            $label = '' !== trim((string) $args['discord_label']) ? $args['discord_label'] : __('Continue with Discord', 'acemedia-login-block');
            // The script points redirect_to at the page being viewed; this is the no-script fallback.
            $href = add_query_arg(['mode' => 'login', 'redirect_to' => rawurlencode(home_url('/'))], Discord_Signin::public_config()['startURL']);
            $buttons .= '<a class="ace-social-signin__discord" data-ace-discord rel="nofollow" href="' . esc_url($href) . '">' . self::DISCORD_ICON . '<span>' . esc_html($label) . '</span></a>';
        }
        if ('' === $buttons) {
            return '';
        }
        self::assets();
        $attrs = ' class="ace-social-signin' . ('' !== $args['class'] ? ' ' . esc_attr($args['class']) : '') . '" data-ace-social';
        // On the login page itself, coming back to the same page would look like nothing happened.
        if (self::is_login_page()) {
            $attrs .= ' data-redirect="' . esc_url(home_url('/')) . '"';
        }
        if ('' !== $args['move_after']) {
            $attrs .= ' data-move-after="' . esc_attr($args['move_after']) . '"';
        }
        $divider = '' !== trim((string) $args['divider']) ? '<p class="ace-social-signin__divider"><span>' . esc_html($args['divider']) . '</span></p>' : '';
        return '<div' . $attrs . '>' . $divider . '<div class="ace-social-signin__buttons">' . $buttons . '</div><p class="ace-social-signin__message" role="status" hidden></p></div>';
    }

    /** Add the buttons under a login block that does not already place them itself. */
    public static function under_login_block($html, $block = []) {
        $attrs = is_array($block) && isset($block['attrs']) && is_array($block['attrs']) ? $block['attrs'] : [];
        if (isset($attrs['socialButtons']) && !$attrs['socialButtons']) {
            return $html;
        }
        if (!Social_Signin::shows('google') && !Social_Signin::shows('discord')) {
            return $html;
        }
        if (false !== strpos($html, 'data-ace-social') || has_block('acemedia/social-signin')) {
            return $html;
        }
        $buttons = self::render(['class' => 'ace-social-signin--under-form']);
        // Inside the block's own wrapper, so a theme's layout treats form and buttons as one item.
        $end = strripos($html, '</div>');
        return '' === $buttons || false === $end ? $html . $buttons : substr($html, 0, $end) . $buttons . substr($html, $end);
    }

    /** wp-login.php. Site Kit draws Google's button on this screen, so only Discord is added. */
    public static function login_page_buttons() {
        $action = isset($GLOBALS['action']) ? (string) $GLOBALS['action'] : 'login';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, to leave the small re-login screen alone.
        if ('login' !== $action || !empty($_REQUEST['interim-login'])) {
            return;
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes every value it prints.
        echo self::render(['providers' => ['discord'], 'context' => 'login', 'move_after' => '#loginform', 'class' => 'ace-social-signin--login-page']);
    }

    /* ------------------------------------------------------------------ blocks */

    public static function register_blocks() {
        register_block_type('acemedia/social-signin', [
            'api_version' => 3,
            'attributes' => [
                'showGoogle' => ['type' => 'boolean', 'default' => true],
                'showDiscord' => ['type' => 'boolean', 'default' => true],
                'discordFirst' => ['type' => 'boolean', 'default' => false],
                'googleText' => ['type' => 'string', 'default' => 'continue_with'],
                'discordLabel' => ['type' => 'string', 'default' => ''],
                'dividerText' => ['type' => 'string', 'default' => ''],
            ],
            'render_callback' => [self::class, 'render_signin_block'],
        ]);
        register_block_type('acemedia/connected-accounts', [
            'api_version' => 3,
            'attributes' => ['heading' => ['type' => 'string', 'default' => '']],
            'render_callback' => [self::class, 'render_accounts_block'],
        ]);
    }

    public static function editor_assets() {
        $file = ACEMEDIA_LOGIN_BLOCK_PATH . 'build/social-blocks.js';
        if (!file_exists($file)) {
            return;
        }
        wp_enqueue_script('acemedia-social-blocks-editor', ACEMEDIA_LOGIN_BLOCK_URL . 'build/social-blocks.js', ['wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n'], (string) filemtime($file), true);
        wp_set_script_translations('acemedia-social-blocks-editor', 'acemedia-login-block');
        wp_add_inline_script('acemedia-social-blocks-editor', 'window.aceSocialBlocks = ' . wp_json_encode([
            'google' => Social_Signin::shows('google', 'placed'),
            'discord' => Social_Signin::shows('discord', 'placed'),
            'settingsUrl' => current_user_can('manage_options') ? admin_url('options-general.php?page=acemedia-login-block&tab=social') : '',
        ]) . ';', 'before');
    }

    /** The editor draws blocks inside a frame; this is the hook that reaches into it. */
    public static function editor_canvas_style() {
        if (is_admin()) {
            wp_enqueue_style('ace-social-signin', ACEMEDIA_LOGIN_BLOCK_URL . 'public/social-signin.css', [], (string) @filemtime(ACEMEDIA_LOGIN_BLOCK_PATH . 'public/social-signin.css'));
        }
    }

    public static function render_signin_block($attrs) {
        $providers = [];
        if (!empty($attrs['showGoogle'])) {
            $providers[] = 'google';
        }
        if (!empty($attrs['showDiscord'])) {
            $providers[] = 'discord';
        }
        if (!empty($attrs['discordFirst'])) {
            $providers = array_reverse($providers);
        }
        $html = self::render([
            'providers' => $providers,
            'google_text' => (string) ($attrs['googleText'] ?? 'continue_with'),
            'discord_label' => sanitize_text_field((string) ($attrs['discordLabel'] ?? '')),
            'divider' => sanitize_text_field((string) ($attrs['dividerText'] ?? '')),
            'context' => 'placed',
        ]);
        return '' === $html ? '' : '<div ' . get_block_wrapper_attributes() . '>' . $html . '</div>';
    }

    /** A signed-in member's own connections. Prints nothing for a visitor or when no provider is on. */
    public static function accounts_markup($heading = '') {
        $user_id = get_current_user_id();
        $config = Social_Signin::config();
        if (!$user_id || !array_filter($config)) {
            return '';
        }
        $rows = '';
        if (!empty($config['google'])) {
            $connected = Social_Signin::google_connected($user_id);
            $action = $connected
                ? '<a class="ace-connected-accounts__action" data-ace-return href="' . esc_url(Social_Signin::google_disconnect_url(home_url('/'))) . '">' . esc_html__('Disconnect', 'acemedia-login-block') . '</a>'
                : '<div class="ace-connected-accounts__google" data-ace-google-connect="' . esc_attr(Social_Signin::google_connect_nonce()) . '"></div>';
            $rows .= self::account_row(__('Google', 'acemedia-login-block'), $connected ? __('Connected', 'acemedia-login-block') : __('Not connected', 'acemedia-login-block'), $action);
        }
        if (!empty($config['discord'])) {
            $link = Discord_Signin::connection($user_id);
            $status = $link ? ('' !== $link['username'] ? sprintf(/* translators: %s: Discord username. */ __('Connected as %s', 'acemedia-login-block'), $link['username']) : __('Connected', 'acemedia-login-block')) : __('Not connected', 'acemedia-login-block');
            $href = $link ? Discord_Signin::disconnect_url(home_url('/')) : Discord_Signin::connect_url(home_url('/'));
            $action = '<a class="ace-connected-accounts__action" data-ace-return rel="nofollow" href="' . esc_url($href) . '">' . esc_html($link ? __('Disconnect', 'acemedia-login-block') : __('Connect', 'acemedia-login-block')) . '</a>';
            $rows .= self::account_row(__('Discord', 'acemedia-login-block'), $status, $action);
        }
        self::assets();
        $heading = '' !== trim((string) $heading) ? '<h3 class="ace-connected-accounts__heading">' . esc_html($heading) . '</h3>' : '';
        return '<div class="ace-connected-accounts" data-ace-accounts>' . $heading . '<ul class="ace-connected-accounts__list">' . $rows . '</ul><p class="ace-social-signin__message" role="status" hidden></p></div>';
    }

    private static function account_row($name, $status, $action) {
        return '<li class="ace-connected-accounts__row"><span class="ace-connected-accounts__name">' . esc_html($name) . '</span><span class="ace-connected-accounts__status">' . esc_html($status) . '</span>' . $action . '</li>';
    }

    public static function render_accounts_block($attrs) {
        $html = self::accounts_markup(sanitize_text_field((string) ($attrs['heading'] ?? '')));
        return '' === $html ? '' : '<div ' . get_block_wrapper_attributes() . '>' . $html . '</div>';
    }
}
Social_Buttons::boot();
