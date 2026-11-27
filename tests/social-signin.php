<?php
/**
 * Social sign-in must pass through the plugin's own login rules, not around them: the
 * lockout, the second step, single-use proofs and the display switches.
 *
 * Run against a disposable WordPress on localhost, with the plugin active:
 *
 *   ACEMEDIA_TEST_DISPOSABLE=1 wp eval-file tests/social-signin.php
 *
 * No request leaves the machine: Discord and Google are never contacted.
 */
use AceLoginBlock\Auth\Social_Signin;
use AceLoginBlock\Auth\Discord_Signin;
use AceLoginBlock\Auth\Login_Lockout;
use AceLoginBlock\Frontend\Social_Buttons;

function ace_expect( $ok, $label ) {
    if ( ! $ok ) {
        throw new RuntimeException( 'FAIL: ' . $label );
    }
    echo "PASS: $label\n";
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'ACEMEDIA_TEST_DISPOSABLE' ) !== '1'
    || ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ) {
    throw new RuntimeException( 'Run only with WP-CLI on a disposable localhost site and ACEMEDIA_TEST_DISPOSABLE=1.' );
}

$old = array(
    'discord' => get_option( Discord_Signin::OPTION, null ),
    'social'  => get_option( Social_Signin::OPTION, null ),
    'lockout' => get_option( 'acemedia_login_lockout_enabled', null ),
);
$_SERVER['REMOTE_ADDR'] = '203.0.113.77';
$make = static function ( $name ) {
    $id = wp_insert_user( array( 'user_login' => $name . wp_rand( 1000, 9999 ), 'user_pass' => wp_generate_password( 24 ), 'user_email' => $name . wp_rand( 1000, 9999 ) . '@example.test', 'role' => 'subscriber' ) );
    return get_userdata( $id );
};
$proof_of = static function ( $url ) {
    parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
    return $query;
};
$plain = $make( 'plain' );
$guarded = $make( 'guarded' );
update_user_meta( $guarded->ID, '_acemedia_2fa_enabled', 1 );
update_user_meta( $guarded->ID, '_acemedia_2fa_method', 'email' );

try {
    update_option( 'acemedia_login_lockout_enabled', 1 );

    /* Nothing is offered until a provider is set up. */
    delete_option( Discord_Signin::OPTION );
    delete_option( Social_Signin::OPTION );
    ace_expect( null === Social_Signin::config()['discord'], 'Discord is off until it is configured' );
    ace_expect( ! Social_Signin::shows( 'discord' ), 'No Discord button is drawn while Discord is off' );
    wp_set_current_user( 0 );
    if ( 'ready' !== Social_Signin::google_status() ) {
        ace_expect( '' === Social_Buttons::render(), 'With no provider available the buttons print nothing' );
    }

    /* Discord configured: secret encrypted at rest, button shown, switch respected. */
    update_option( Discord_Signin::OPTION, array( 'enabled' => 1, 'client_id' => '100000000000000001', 'client_secret' => acemedia_login_block_encrypt( 'fixture-secret' ) ), false );
    $stored = get_option( Discord_Signin::OPTION );
    ace_expect( 0 === strpos( $stored['client_secret'], 'aceenc:' ) && 'fixture-secret' === Discord_Signin::settings()['client_secret'], 'The Discord secret is stored encrypted and read back' );
    update_option( Discord_Signin::OPTION, array( 'enabled' => 1, 'client_id' => '100000000000000001', 'client_secret' => 'legacy-plain' ), false );
    ace_expect( 'legacy-plain' === Discord_Signin::settings()['client_secret'], 'A secret saved by an earlier version still works' );
    ace_expect( ! Social_Signin::shows( 'discord' ) && ! Social_Signin::shows( 'discord', 'login' ) && '' === Social_Buttons::render(), 'A configured Discord shows no button until its box is ticked' );
    ace_expect( '' === Social_Buttons::under_login_block( '', array() ) && '<div>x</div>' === Social_Buttons::under_login_block( '<div>x</div>', array() ), 'The login block is left exactly as it was' );
    ace_expect( null !== Social_Signin::config()['discord'] && '' !== Discord_Signin::public_config()['startURL'], 'Discord still works for a site that mounts its own button' );
    ace_expect( Social_Signin::shows( 'discord', 'placed' ) && false !== strpos( Social_Buttons::render( array( 'providers' => array( 'discord' ), 'context' => 'placed' ) ), 'data-ace-discord' ), 'A Social sign-in block placed on a page shows the button without the tick box' );
    update_option( Social_Signin::OPTION, array( 'google' => 0, 'discord' => 1 ) );
    ace_expect( Social_Signin::shows( 'discord' ) && false !== strpos( Social_Buttons::render( array( 'providers' => array( 'discord' ) ) ), 'data-ace-discord' ) && false !== strpos( Social_Buttons::under_login_block( '<div>x</div>', array() ), 'data-ace-discord' ), 'Ticking the box shows the Discord button under the login block' );
    ace_expect( ! Social_Signin::shows( 'google' ), 'Each provider has its own box' );
    wp_set_current_user( $plain->ID );
    ace_expect( '' === Social_Buttons::render(), 'Someone already logged in is not shown sign-in buttons' );
    wp_set_current_user( 0 );
    delete_option( Social_Signin::OPTION );

    /* An ordinary account is let straight in. */
    ace_expect( true === Social_Signin::admit( $plain, 'discord', home_url( '/' ) ), 'An account with no second step is admitted' );

    /* An account with two-step verification is sent to the login form with a proof. */
    $step = Social_Signin::admit( $guarded, 'google', home_url( '/somewhere/' ) );
    $query = $proof_of( $step );
    ace_expect( is_string( $step ) && ! empty( $query['ace_proof'] ) && $guarded->user_login === $query['ace_user'], 'An account with two-step verification is sent for its second step' );
    ace_expect( home_url( '/somewhere/' ) === ( $query['redirect_to'] ?? '' ), 'The destination is carried through the second step' );
    ace_expect( '' === Social_Signin::second_step_url( $plain, 'discord' ), 'No proof is issued where none is needed' );
    $proof = $query['ace_proof'];
    ace_expect( Social_Signin::inspect_proof( $proof, $guarded->user_login ) instanceof WP_User, 'The proof names its own account' );
    ace_expect( false === Social_Signin::inspect_proof( $proof, $plain->user_login ), 'The proof cannot be used for another account' );

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = array( 'acemedia_passkey_password_token' => $proof );
    $without = wp_authenticate( $guarded->user_login, '' );
    ace_expect( is_wp_error( $without ) && '2fa_required' === $without->get_error_code(), 'A proof alone does not log in: the second factor is still demanded' );
    ace_expect( false === Social_Signin::inspect_proof( $proof, $guarded->user_login ), 'A proof is spent by its first use' );

    $proof = $proof_of( Social_Signin::second_step_url( $guarded, 'discord' ) )['ace_proof'];
    update_user_meta( $guarded->ID, '_acemedia_2fa_code', 'FIXTURE' );
    update_user_meta( $guarded->ID, '_acemedia_2fa_code_time', time() );
    delete_user_meta( $guarded->ID, '_acemedia_2fa_attempts' );
    $seen = array();
    $listen = static function ( $user, $provider ) use ( &$seen ) { $seen[] = $provider . ':' . $user->ID; };
    add_action( 'acemedia_social_signin_login', $listen, 10, 2 );
    $_POST = array( 'acemedia_passkey_password_token' => $proof, '2fa_code' => 'FIXTURE' );
    $with = wp_authenticate( $guarded->user_login, '' );
    ace_expect( $with instanceof WP_User && (int) $with->ID === (int) $guarded->ID, 'Proof plus the right code completes the login' );
    do_action( 'wp_login', $with->user_login, $with );
    ace_expect( array( 'discord:' . $guarded->ID ) === $seen, 'The provider login action fires after the second step' );
    remove_action( 'acemedia_social_signin_login', $listen, 10 );
    $_POST = array( 'acemedia_passkey_password_token' => $proof, '2fa_code' => 'FIXTURE' );
    ace_expect( is_wp_error( wp_authenticate( $guarded->user_login, '' ) ), 'A proof cannot be replayed' );
    $_POST = array( 'acemedia_passkey_password_token' => 'sp' . str_repeat( 'a', 48 ) );
    ace_expect( is_wp_error( wp_authenticate( $plain->user_login, '' ) ), 'A made-up proof is refused' );
    $_POST = array();
    ace_expect( is_wp_error( wp_authenticate( $plain->user_login, '' ) ), 'An empty password still fails without a proof' );

    /* A site can decide a provider is proof enough. */
    add_filter( 'acemedia_social_signin_require_second_factor', '__return_false' );
    ace_expect( true === Social_Signin::admit( $guarded, 'google' ), 'The second step can be waived by filter' );
    remove_filter( 'acemedia_social_signin_require_second_factor', '__return_false' );

    /* Lockout: a locked account, then a locked address. */
    update_user_meta( $plain->ID, '_acemedia_login_locked_until', time() + 600 );
    $locked = Social_Signin::admit( $plain, 'discord' );
    ace_expect( is_string( $locked ) && 'discord-locked' === ( $proof_of( $locked )['ace_signin'] ?? '' ), 'A locked account is not admitted by a provider' );
    delete_user_meta( $plain->ID, '_acemedia_login_locked_until' );
    ace_expect( true === Social_Signin::admit( $plain, 'discord' ), 'Once unlocked it is admitted again' );
    ace_expect( ! Social_Signin::address_locked(), 'An address with no failures is not locked' );
    for ( $i = 0; $i < 60 && ! Social_Signin::address_locked(); $i++ ) {
        do_action( 'wp_login_failed', 'nobody-' . $i, new WP_Error( 'invalid_username', 'x' ) );
    }
    ace_expect( Social_Signin::address_locked(), 'An address locked by failed logins is locked for providers too' );
    $ip_locked = Social_Signin::admit( $plain, 'google' );
    ace_expect( is_string( $ip_locked ) && 'google-locked' === ( $proof_of( $ip_locked )['ace_signin'] ?? '' ), 'A locked address is turned away' );
    Login_Lockout::instance()->unlock_store_entry( 'ip', Login_Lockout::ip_key( '203.0.113.77' ) );
    ace_expect( ! Social_Signin::address_locked(), 'Unlocking the address restores provider sign-in' );

    /* Google: the gate sits where Site Kit names the member, before any cookie is set. */
    if ( 'ready' === Social_Signin::google_status() ) {
        $stop = static function ( $location ) { throw new RuntimeException( 'REDIRECT ' . $location ); };
        add_filter( 'wp_redirect', $stop, 1 );
        $_REQUEST['action'] = 'googlesitekit_auth';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        wp_set_current_user( 0 );
        Social_Signin::guard_google_request();
        $went = '';
        try {
            wp_set_current_user( $guarded->ID );
        } catch ( RuntimeException $e ) {
            $went = $e->getMessage();
        }
        ace_expect( 0 === strpos( $went, 'REDIRECT ' ) && false !== strpos( $went, 'ace_proof=' ), 'A Google sign-in for an account with two-step verification is stopped before its cookie and sent for the second step' );
        ace_expect( 0 === get_current_user_id(), 'It is not left signed in for the rest of the request' );
        Social_Signin::guard_google_request();
        wp_set_current_user( $plain->ID );
        ace_expect( (int) $plain->ID === get_current_user_id(), 'A Google sign-in for an ordinary account carries on to Site Kit' );
        wp_set_current_user( 0 );
        remove_filter( 'wp_redirect', $stop, 1 );
        unset( $_REQUEST['action'] );
    } else {
        echo "SKIP: Google gate (Site Kit's Sign in with Google module is not set up on this site)\n";
    }

    /* Messages exist for every result the Discord flow can return. */
    $messages = Social_Signin::messages();
    foreach ( array( 'discord-linked', 'discord-unlinked', 'discord-taken', 'discord-login-first', 'discord-cancelled', 'discord-expired', 'discord-failed', 'discord-unavailable', 'discord-no-email', 'discord-email-exists', 'discord-closed', 'discord-needs-2fa', 'discord-locked', 'google-locked' ) as $code ) {
        ace_expect( ! empty( $messages[ $code ] ), "There is a message for $code" );
    }
    echo "All social sign-in checks passed.\n";
} finally {
    $_POST = array();
    foreach ( array( 'discord' => Discord_Signin::OPTION, 'social' => Social_Signin::OPTION, 'lockout' => 'acemedia_login_lockout_enabled' ) as $key => $option ) {
        null === $old[ $key ] ? delete_option( $option ) : update_option( $option, $old[ $key ] );
    }
    Login_Lockout::instance()->unlock_store_entry( 'ip', Login_Lockout::ip_key( '203.0.113.77' ) );
    require_once ABSPATH . 'wp-admin/includes/user.php';
    wp_delete_user( $plain->ID );
    wp_delete_user( $guarded->ID );
}
