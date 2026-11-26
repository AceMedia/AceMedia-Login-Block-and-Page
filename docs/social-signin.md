# Social sign-in (Google)

Lets a site offer "Sign in with Google" from its own sign-up and log-in UI. Google sign-in itself is done by Site Kit's Sign in with Google module, which must be active and have a client ID. Without it nothing here does anything.

## What this adds to Site Kit

- **Loaded on demand.** `public/social-signin.js` fetches Google's library only when a button is about to be shown. A site that mounts the button itself can stop Site Kit printing its script on every front-end page with `add_filter('acemedia_social_signin_lazy', '__return_true')`. The login page keeps Site Kit's own button.
- **No email addresses as usernames.** Site Kit creates accounts with the email address as the username, which WordPress then uses for the public nicename. New accounts get a handle built from the person's name instead.
- **Site rules.** Filters and actions let the site decide whether accounts may be created, where people land and what a new account receives.

## Using it

Enqueue the registered script handle `ace-social-signin`, or read `\AceLoginBlock\Auth\Social_Signin::google_config()` and `::script_url()` and load it yourself. Then:

```js
window.aceSocialSignin.mountGoogle(element, {
    redirectTo: window.location.href,
    theme: 'outline',          // or 'filled_black'
    text: 'signin_with',       // or 'signup_with', 'continue_with'
    onBusy: (busy) => {},
    onError: (code) => {},     // e.g. googlesitekit_auth_failed
});
```

`google_config()` returns `null` when Google sign-in is not set up, so check it before showing anything. Its values are public and the same for every visitor, so they are safe in cached pages.

The button must be on the same origin as the WordPress login address: the sign-in is a POST to `wp-login.php?action=googlesitekit_auth` with a cookie scoped to that path.

## Hooks

| Hook | Purpose |
| --- | --- |
| `acemedia_social_signin_allow_registration` (filter, bool) | Return false to stop new accounts being created, for example while sign-ups are locked. Existing members can still log in. |
| `acemedia_social_signin_username` (filter, string) | Change the generated handle. |
| `acemedia_social_signin_redirect` (filter, url, user, is_new) | Where to send the person. Validated against the site afterwards. |
| `acemedia_social_signin_send_core_email` (filter, bool) | Return false to suppress WordPress's new-user emails for these accounts. |
| `acemedia_social_signin_lazy` (filter, bool) | Return true to keep Site Kit's script off front-end pages. |
| `acemedia_social_signin_registered` (action, user_id, provider) | A new account was created. |
| `acemedia_social_signin_login` (action, user, provider, is_new) | Someone signed in. |

New accounts carry the user meta `_ace_signin_provider` (`google`).
