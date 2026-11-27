# Social sign-in (Google and Discord)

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

## Discord

Discord sign-in is built in and needs no other plugin. Settings → Discord sign-in takes the client ID and secret of a Discord application and shows the redirect address to add under OAuth2 → Redirects in Discord's developer portal. The two values can instead be set as `ACEMEDIA_DISCORD_CLIENT_ID` and `ACEMEDIA_DISCORD_CLIENT_SECRET` in `wp-config.php`, which keeps the secret out of the database.

It asks Discord for `identify` and `email` only. No Discord token is stored, and servers and roles are never read.

Send the browser to `window.aceSocialSignin.discordUrl(redirectTo, 'login')` to join or log in, or with `'connect'` to link Discord to the signed-in member. In PHP, `Discord_Signin::public_config()`, `::connect_url()`, `::disconnect_url()` and `::connection($user_id)` give the same.

What happens when someone comes back from Discord:

| Situation | Result |
| --- | --- |
| Signed in | The Discord account is linked to that member (`discord-linked`), unless another member holds it (`discord-taken`). |
| Signed out, Discord account already linked | Logged in (`discord-login`). |
| Signed out, Discord-verified email matches an account that is not linked | Linked and logged in (`discord-login`): a verified address is the same proof a password reset asks for. Return false from `acemedia_discord_signin_link_by_email` to refuse instead (`discord-email-exists`). Also refused when that account is already tied to a different Discord account. |
| Signed out, new person | An account is created (`discord-joined`) when registration is open, the site allows it and Discord reports the email as verified. Otherwise `discord-closed` or `discord-no-email`. |
| The member uses this plugin's two-step verification and their Discord has none | Refused (`discord-needs-2fa`). Change with the `acemedia_discord_signin_require_mfa` filter. |

Every outcome returns to `redirect_to` with `?ace_signin=<result>` so the site can show its own message. Other results: `discord-unlinked`, `discord-login-first`, `discord-cancelled`, `discord-expired`, `discord-failed`, `discord-unavailable`.

The hooks in the table above apply with the provider `discord`. Two more actions fire for links: `acemedia_social_signin_connected` (user_id, provider, profile) and `acemedia_social_signin_disconnected` (user_id, provider). A linked member has the user meta `_ace_discord_id`, `_ace_discord_username` and `_ace_discord_avatar`.

Pages that show the button are usually cached for guests. Purge the page cache after switching Discord sign-in on or off.

## Connecting Google to a member who is already signed in

`Social_Signin::google_connected($user_id)` says whether a member has linked Google. To link, mount the button with `connectNonce: Social_Signin::google_connect_nonce()` (Site Kit's existing-user flow); pass `onSuccess` to stay on the page. `Social_Signin::disconnect_google($user_id)` unlinks.

`mountGoogle` also takes `icon: true` for Google's round logo-only button.
