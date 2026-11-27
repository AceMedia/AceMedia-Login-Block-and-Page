<?php
/**
 * Settings → Ace Login Block → Social sign-in, and a member's Discord connection on their
 * profile screen (Site Kit already puts Google's there).
 *
 * @package AceLoginBlock
 */

namespace AceLoginBlock\Admin;

use AceLoginBlock\Auth\Social_Signin;
use AceLoginBlock\Auth\Discord_Signin;

defined('ABSPATH') || exit;

final class Social_Settings {
    private const PAGE = 'options-general.php?page=acemedia-login-block&tab=social';

    public static function boot() {
        add_action('admin_post_ace_social_signin_save', [self::class, 'save']);
        add_action('admin_init', [self::class, 'old_screen']);
        add_action('show_user_profile', [self::class, 'profile'], 30);
    }

    /** Discord's settings used to have a screen of their own. Send old links to the tab. */
    public static function old_screen() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a page slug, compared with a fixed value.
        if (isset($_GET['page']) && 'ace-discord-signin' === $_GET['page'] && current_user_can('manage_options')) {
            wp_safe_redirect(admin_url(self::PAGE));
            exit;
        }
    }

    private static function status($ok, $text) {
        $colour = $ok ? '#00a32a' : '#996800';
        return '<p><span class="dashicons ' . ($ok ? 'dashicons-yes-alt' : 'dashicons-warning') . '" style="color:' . $colour . '" aria-hidden="true"></span> <strong>' . esc_html($text) . '</strong></p>';
    }

    public static function render() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $show = Social_Signin::settings();
        $raw = get_option(Discord_Signin::OPTION, []);
        $raw = is_array($raw) ? $raw : [];
        $fixed = defined('ACEMEDIA_DISCORD_CLIENT_ID') && defined('ACEMEDIA_DISCORD_CLIENT_SECRET');
        $google = Social_Signin::google_status();

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag only.
        if (!empty($_GET['updated'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Social sign-in settings saved. If your pages are cached, clear the page cache so visitors see the change.', 'acemedia-login-block') . '</p></div>';
        }

        echo '<p>' . esc_html__('Let people log in, join and connect their account with Google or Discord. Each one is optional. A provider only proves who someone is: the lockout, two-step verification, passkey rules and redirects set up in this plugin still apply to them.', 'acemedia-login-block') . '</p>';
        echo '<p>' . esc_html__('Nothing is shown to visitors until you choose it. Tick "Show the button" for a provider to add it under the Login Block and on the login page, or add the Social sign-in block to a page to choose the position, order and wording yourself. The Connected accounts block lets a signed-in member link or unlink a provider.', 'acemedia-login-block') . '</p>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="ace_social_signin_save">';
        wp_nonce_field('ace_social_signin_save');

        /* ---- Google ---- */
        echo '<h2>' . esc_html__('Google', 'acemedia-login-block') . '</h2>';
        if ('ready' === $google) {
            echo self::status(true, __('Site Kit connected: Sign in with Google is ready.', 'acemedia-login-block')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- status() escapes.
            if (0 !== strpos(wp_login_url(), 'https://')) {
                echo '<p class="description">' . esc_html__('Google only shows its button on sites served over HTTPS.', 'acemedia-login-block') . '</p>';
            }
        } else {
            echo self::status(false, __('Not detected.', 'acemedia-login-block')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- status() escapes.
            echo '<p>' . esc_html__('Google sign-in is provided by Site Kit by Google, the official Google plugin. This plugin stores no Google keys of its own.', 'acemedia-login-block') . '</p><ol>';
            $steps = [
                'no-sitekit' => __('Install and activate Site Kit by Google, and complete its setup.', 'acemedia-login-block'),
                'module-off' => __('In Site Kit, open Settings, then Connect More Services, and set up Sign in with Google.', 'acemedia-login-block'),
                'no-client' => __('In Site Kit, finish setting up Sign in with Google so that it has a client ID.', 'acemedia-login-block'),
            ];
            $reached = false;
            foreach ($steps as $code => $text) {
                $reached = $reached || $code === $google;
                echo '<li' . ($reached ? '' : ' style="text-decoration:line-through;opacity:.6"') . '>' . esc_html($text) . '</li>';
            }
            echo '<li>' . esc_html__('Come back here: this screen will show Site Kit as connected.', 'acemedia-login-block') . '</li></ol>';
            if ('no-sitekit' === $google && current_user_can('install_plugins')) {
                echo '<p><a class="button" href="' . esc_url(admin_url('plugin-install.php?s=google-site-kit&tab=search&type=term')) . '">' . esc_html__('Find Site Kit', 'acemedia-login-block') . '</a></p>';
            } elseif ('no-sitekit' !== $google) {
                echo '<p><a class="button" href="' . esc_url(admin_url('admin.php?page=googlesitekit-settings#/connect-more-services')) . '">' . esc_html__('Open Site Kit settings', 'acemedia-login-block') . '</a></p>';
            }
        }
        echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row">' . esc_html__('Show the button', 'acemedia-login-block') . '</th><td><label><input type="checkbox" name="show_google" value="1"' . checked($show['google'], true, false) . '> ' . esc_html__('Show "Sign in with Google" under the Login Block', 'acemedia-login-block') . '</label>';
        echo '<p class="description">' . esc_html__('Off until you tick it. Site Kit adds its own Google button to the standard login page. When this is on, the button, and Google\'s script that draws it, load on pages that show it and only while Site Kit\'s module is connected.', 'acemedia-login-block') . '</p></td></tr></tbody></table>';

        /* ---- Discord ---- */
        echo '<h2>' . esc_html__('Discord', 'acemedia-login-block') . '</h2>';
        if (Discord_Signin::ready()) {
            echo self::status(true, __('Discord sign-in is ready.', 'acemedia-login-block')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- status() escapes.
        } else {
            echo self::status(false, __('Not set up yet.', 'acemedia-login-block')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- status() escapes.
        }
        echo '<ol><li>' . wp_kses(sprintf(/* translators: %s: link to the Discord developer portal. */ __('Open the %s and create an application (or pick one you already have).', 'acemedia-login-block'), '<a href="https://discord.com/developers/applications" target="_blank" rel="noopener noreferrer">' . esc_html__('Discord developer portal', 'acemedia-login-block') . '</a>'), ['a' => ['href' => [], 'target' => [], 'rel' => []]]) . '</li>';
        echo '<li>' . esc_html__('Open OAuth2 and add this exact address under Redirects:', 'acemedia-login-block') . '<br><input type="text" class="large-text code" readonly value="' . esc_attr(Discord_Signin::redirect_uri()) . '" onfocus="this.select()" aria-label="' . esc_attr__('Redirect address for Discord', 'acemedia-login-block') . '"></li>';
        echo '<li>' . esc_html__('Copy the Client ID and Client Secret from the same OAuth2 screen into the boxes below, tick Enable and save.', 'acemedia-login-block') . '</li></ol>';
        echo '<p class="description">' . esc_html__('It asks Discord only for the person\'s identity and email address, keeps no Discord token and never reads their servers or roles.', 'acemedia-login-block') . '</p>';

        echo '<table class="form-table" role="presentation"><tbody>';
        if ($fixed) {
            echo '<tr><th scope="row">' . esc_html__('Application', 'acemedia-login-block') . '</th><td><strong>' . esc_html__('The client ID and secret are set in wp-config.php, so Discord sign-in is on and they cannot be changed here.', 'acemedia-login-block') . '</strong></td></tr>';
        } else {
            echo '<tr><th scope="row">' . esc_html__('Enable', 'acemedia-login-block') . '</th><td><label><input type="checkbox" name="enabled" value="1"' . checked(!empty($raw['enabled']), true, false) . '> ' . esc_html__('Offer Discord sign-in', 'acemedia-login-block') . '</label></td></tr>';
            echo '<tr><th scope="row"><label for="ace-dc-id">' . esc_html__('Client ID', 'acemedia-login-block') . '</label></th><td><input type="text" class="regular-text" id="ace-dc-id" name="client_id" inputmode="numeric" value="' . esc_attr((string) ($raw['client_id'] ?? '')) . '" autocomplete="off"></td></tr>';
            echo '<tr><th scope="row"><label for="ace-dc-secret">' . esc_html__('Client secret', 'acemedia-login-block') . '</label></th><td><input type="password" class="regular-text" id="ace-dc-secret" name="client_secret" value="" autocomplete="new-password" placeholder="' . esc_attr(!empty($raw['client_secret']) ? __('Saved. Leave blank to keep it.', 'acemedia-login-block') : '') . '">';
            echo '<p class="description">' . esc_html__('Stored encrypted. To keep it out of the database altogether, define ACEMEDIA_DISCORD_CLIENT_ID and ACEMEDIA_DISCORD_CLIENT_SECRET in wp-config.php instead.', 'acemedia-login-block') . '</p></td></tr>';
        }
        echo '<tr><th scope="row">' . esc_html__('Show the button', 'acemedia-login-block') . '</th><td><label><input type="checkbox" name="show_discord" value="1"' . checked($show['discord'], true, false) . '> ' . esc_html__('Show "Continue with Discord" under the Login Block and on the login page', 'acemedia-login-block') . '</label>';
        echo '<p class="description">' . esc_html__('Off until you tick it. Leave it off if your theme or another plugin places the button itself.', 'acemedia-login-block') . '</p></td></tr>';
        echo '</tbody></table>';

        echo '<h2>' . esc_html__('New accounts', 'acemedia-login-block') . '</h2><p>';
        echo get_option('users_can_register')
            ? esc_html__('Anyone can register on this site, so a first sign-in with Google or Discord creates an account with the default role. Its username is built from the person\'s name, never their email address.', 'acemedia-login-block')
            : esc_html__('Registration is closed on this site (Settings, General, Membership), so only people who already have an account can sign in with Google or Discord. Nobody new is created.', 'acemedia-login-block');
        echo '</p>';

        submit_button();
        echo '</form>';
    }

    public static function save() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You cannot change sign-in settings.', 'acemedia-login-block'));
        }
        check_admin_referer('ace_social_signin_save');
        update_option(Social_Signin::OPTION, [
            'google' => empty($_POST['show_google']) ? 0 : 1,
            'discord' => empty($_POST['show_discord']) ? 0 : 1,
        ]);
        if (!(defined('ACEMEDIA_DISCORD_CLIENT_ID') && defined('ACEMEDIA_DISCORD_CLIENT_SECRET'))) {
            $raw = get_option(Discord_Signin::OPTION, []);
            $raw = is_array($raw) ? $raw : [];
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a secret: trimmed and stripped of tags below, never printed.
            $secret = isset($_POST['client_secret']) ? trim(sanitize_text_field(wp_unslash($_POST['client_secret']))) : '';
            $stored = (string) ($raw['client_secret'] ?? '');
            if ('' !== $secret) {
                $encrypted = acemedia_login_block_encrypt($secret);
                $stored = false === $encrypted ? $secret : $encrypted;
            }
            update_option(Discord_Signin::OPTION, [
                'enabled' => empty($_POST['enabled']) ? 0 : 1,
                'client_id' => isset($_POST['client_id']) ? preg_replace('/[^0-9]/', '', sanitize_text_field(wp_unslash($_POST['client_id']))) : '',
                'client_secret' => $stored,
            ], false);
        }
        wp_safe_redirect(admin_url(self::PAGE . '&updated=1'));
        exit;
    }

    /** Your Profile: connect or disconnect Discord. Only ever shown to the member themselves. */
    public static function profile($user) {
        if (!$user instanceof \WP_User || (int) $user->ID !== get_current_user_id() || !Discord_Signin::ready()) {
            return;
        }
        $here = admin_url('profile.php');
        $link = Discord_Signin::connection($user->ID);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a display code, looked up in a fixed list.
        $code = isset($_GET['ace_signin']) ? sanitize_key(wp_unslash($_GET['ace_signin'])) : '';
        $messages = Social_Signin::messages();
        echo '<h2 id="ace-connected-accounts">' . esc_html__('Connected accounts', 'acemedia-login-block') . '</h2>';
        if (0 === strpos($code, 'discord-') && isset($messages[$code])) {
            $good = in_array($code, ['discord-linked', 'discord-unlinked'], true);
            echo '<div class="notice inline ' . ($good ? 'notice-success' : 'notice-error') . '"><p>' . esc_html($messages[$code]) . '</p></div>';
        }
        echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row">' . esc_html__('Discord', 'acemedia-login-block') . '</th><td>';
        if ($link) {
            echo '<p>' . esc_html('' !== $link['username'] ? sprintf(/* translators: %s: Discord username. */ __('Connected as %s. You can log in here with Discord.', 'acemedia-login-block'), $link['username']) : __('Connected. You can log in here with Discord.', 'acemedia-login-block')) . '</p>';
            echo '<p><a class="button" href="' . esc_url(Discord_Signin::disconnect_url($here . '#ace-connected-accounts')) . '">' . esc_html__('Disconnect Discord', 'acemedia-login-block') . '</a></p>';
        } else {
            echo '<p>' . esc_html__('Connect your Discord account to log in here with it.', 'acemedia-login-block') . '</p>';
            echo '<p><a class="button" href="' . esc_url(Discord_Signin::connect_url($here . '#ace-connected-accounts')) . '">' . esc_html__('Connect Discord', 'acemedia-login-block') . '</a></p>';
        }
        echo '</td></tr></tbody></table>';
    }
}
Social_Settings::boot();
