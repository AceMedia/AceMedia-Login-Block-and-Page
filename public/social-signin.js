/* Social sign-in buttons, loaded on demand. Google's library is fetched only when a button is
   about to be shown. Config comes from window.aceSocialSignin.google (Social_Signin::config()).

   window.aceSocialSignin.mountGoogle(element, {
       redirectTo,              where to land afterwards (same site); the server may override it
       connectNonce,            link Google to the signed-in member (Social_Signin::google_connect_nonce())
       theme, text, shape, width,   Google button options
       icon,                    true for the round logo-only button
       onBusy(bool), onError(code), onSuccess(url)   onSuccess defaults to following the redirect
   }) returns a promise that resolves once the button is drawn.

   The plugin's own markup is wired up automatically: [data-ace-social] (login buttons),
   [data-ace-accounts] (a member's connections) and a second step handed over in the address. */
(() => {
    const api = (window.aceSocialSignin = window.aceSocialSignin || {});
    let loading = null;

    const library = () => {
        if (window.google?.accounts?.id) return Promise.resolve(window.google.accounts.id);
        if (!loading) {
            loading = new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = 'https://accounts.google.com/gsi/client';
                script.async = true;
                script.onload = () => (window.google?.accounts?.id ? resolve(window.google.accounts.id) : reject(new Error('unavailable')));
                script.onerror = () => { loading = null; reject(new Error('unavailable')); };
                document.head.append(script);
            });
        }
        return loading;
    };

    const randomHex = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('');

    const send = (config, response, options) => {
        const body = new URLSearchParams();
        body.append('credential', response.credential);
        body.append('select_by', response.select_by || '');
        // Linking Google to the member who is already signed in (Site Kit's existing-user flow).
        if (options.connectNonce) {
            body.append('integration', 'existing_user');
            body.append('connect_nonce', options.connectNonce);
        }
        options.onBusy?.(true);
        return fetch(config.loginURI, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body })
            .then((result) => {
                const landed = new URL(result.url, window.location.href);
                const error = landed.searchParams.get('error') || landed.searchParams.get('googlesitekit_error') || '';
                if (!result.ok || !result.redirected || error.startsWith(config.errorPrefix || 'googlesitekit_auth')) {
                    throw new Error(error || 'failed');
                }
                // Turned away by this plugin's own rules (a lockout), not by Google.
                const refused = landed.searchParams.get('ace_signin') || '';
                if (refused.startsWith('google-')) throw new Error(refused);
                if (options.onSuccess) options.onSuccess(result.url);
                else window.location.assign(result.url);
            })
            .catch((error) => {
                options.onBusy?.(false);
                options.onError?.(String(error?.message || 'failed'));
            });
    };

    api.googleReady = () => !!api.google?.clientID;

    /* Discord is a plain round trip: send the browser to this address. mode is 'login' (join or
       log in) or 'connect' (link to the signed-in member). Returns '' when Discord is off. */
    api.discordUrl = (redirectTo, mode) => {
        const start = api.discord?.startURL;
        if (!start) return '';
        const url = new URL(start, window.location.href);
        url.searchParams.set('mode', mode === 'connect' ? 'connect' : 'login');
        url.searchParams.set('redirect_to', redirectTo || window.location.href);
        return url.href;
    };

    api.mountGoogle = (element, options = {}) => {
        const config = api.google;
        if (!config?.clientID || !element) return Promise.reject(new Error('not-configured'));
        return library().then((google) => {
            // The server reads and clears this cookie on every attempt, and checks it against the
            // nonce inside Google's response, so each mount starts a fresh one.
            const nonce = randomHex();
            document.cookie = `${config.nonceCookie}=${nonce};max-age=${config.nonceTTL};path=${config.cookiePath}`;
            if (options.redirectTo) {
                document.cookie = `${config.redirectCookie}=${options.redirectTo};max-age=300;path=${config.cookiePath}`;
            }
            google.initialize({
                client_id: config.clientID,
                nonce,
                library_name: 'Site-Kit',
                callback: (response) => send(config, response, options),
            });
            // options.icon draws Google's round logo-only button, for tight rows beside other buttons.
            const button = options.icon
                ? { type: 'icon', theme: options.theme || 'outline', shape: options.shape || 'circle', size: 'large' }
                : { type: 'standard', theme: options.theme || 'outline', text: options.text || 'continue_with', shape: options.shape || 'pill', logo_alignment: 'left' };
            if (!options.icon) {
                // offsetWidth, not the bounding box: a sheet that is still animating in is scaled.
                const width = Number(options.width) || Math.min(400, Math.max(200, Math.floor(element.offsetWidth || element.getBoundingClientRect().width)));
                if (width) button.width = width;
            }
            element.textContent = '';
            google.renderButton(element, button);
        });
    };

    /* ---- The plugin's own buttons, messages and second step ---- */

    const params = () => new URL(window.location.href).searchParams;

    // The address without the one-off codes, so a reload or a bookmark does not repeat them.
    const cleanUrl = () => {
        const url = new URL(window.location.href);
        ['ace_signin', 'ace_proof', 'ace_user', 'error'].forEach((key) => url.searchParams.delete(key));
        return url.href;
    };

    const messageFor = (code) => {
        const messages = api.messages || {};
        if (messages[code]) return messages[code];
        if (code.startsWith('googlesitekit_auth')) return messages[code === 'googlesitekit_auth_failed' ? 'google-closed' : 'google-failed'] || '';
        return '';
    };

    const say = (scope, code) => {
        const text = messageFor(code);
        const line = scope?.querySelector('.ace-social-signin__message');
        if (!line) return;
        line.textContent = text;
        line.hidden = !text;
        line.classList.toggle('is-notice', /-(linked|unlinked)$|^second-step$/.test(code));
    };

    const redirectFor = (scope) => params().get('redirect_to') || scope.dataset.redirect || cleanUrl();

    const mountButtons = (scope) => {
        const after = scope.dataset.moveAfter && document.querySelector(scope.dataset.moveAfter);
        if (after) after.insertAdjacentElement('afterend', scope);
        const redirectTo = redirectFor(scope);
        const discord = scope.querySelector('[data-ace-discord]');
        if (discord && api.discordUrl(redirectTo, 'login')) discord.href = api.discordUrl(redirectTo, 'login');
        const google = scope.querySelector('[data-ace-google]');
        if (!google) return;
        const draw = () => api.mountGoogle(google, {
            redirectTo,
            text: google.dataset.text || 'continue_with',
            shape: 'rectangular',
            onBusy: (busy) => scope.classList.toggle('is-busy', busy),
            onError: (code) => say(scope, code.startsWith('google') ? code : 'google-failed'),
        }).catch(() => { google.hidden = true; });
        // Google's library is fetched only once the button is about to be seen.
        if ('IntersectionObserver' in window) {
            const seen = new IntersectionObserver((entries) => {
                if (entries.some((entry) => entry.isIntersecting)) { seen.disconnect(); draw(); }
            }, { rootMargin: '200px' });
            seen.observe(google);
        } else {
            draw();
        }
    };

    const mountAccounts = (scope) => {
        const here = cleanUrl();
        scope.querySelectorAll('a[data-ace-return]').forEach((link) => {
            const url = new URL(link.href, window.location.href);
            url.searchParams.set('redirect_to', here);
            link.href = url.href;
        });
        const google = scope.querySelector('[data-ace-google-connect]');
        if (google && google.dataset.aceGoogleConnect) {
            api.mountGoogle(google, {
                connectNonce: google.dataset.aceGoogleConnect,
                text: 'continue_with',
                shape: 'rectangular',
                width: 220,
                onError: () => say(scope, 'google-failed'),
                onSuccess: () => {
                    const url = new URL(here);
                    url.searchParams.set('ace_signin', 'google-linked');
                    window.location.assign(url.href);
                },
            }).catch(() => { google.hidden = true; });
        }
    };

    /* A provider has vouched for someone whose account also needs its second step. The proof
       takes the password's place in the login form, and the form's usual check then asks for
       the code or passkey. */
    const resumeSecondStep = () => {
        const proof = params().get('ace_proof');
        const user = params().get('ace_user');
        const form = document.querySelector('.wp-block-login-form form, #loginform');
        if (!proof || !user || !form) return;
        const name = form.querySelector('input[name="log"]');
        const password = form.querySelector('input[name="pwd"]');
        if (!name) return;
        name.value = user;
        if (password) password.required = false;
        let token = form.querySelector('input[name="acemedia_passkey_password_token"]');
        if (!token) {
            token = document.createElement('input');
            token.type = 'hidden';
            token.name = 'acemedia_passkey_password_token';
            form.append(token);
        }
        token.value = proof;
        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    };

    const start = () => {
        const code = params().get('ace_signin') || params().get('error') || (params().get('ace_proof') ? 'second-step' : '');
        const scopes = [...document.querySelectorAll('[data-ace-social]')];
        const accounts = [...document.querySelectorAll('[data-ace-accounts]')];
        const coreForm = document.querySelector('#loginform');
        // A site that mounts its own buttons reads these codes itself: leave its pages alone.
        if (!scopes.length && !accounts.length && !coreForm && !document.querySelector('.wp-block-login-form')) return;
        scopes.forEach(mountButtons);
        accounts.forEach(mountAccounts);
        // wp-login.php prints the message itself, in its usual place above the form.
        if (code && messageFor(code) && !coreForm) {
            let target = (/-(linked|unlinked|taken)$/.test(code) && accounts[0]) || scopes[0] || accounts[0];
            const form = document.querySelector('.wp-block-login-form');
            if (!target && form) {
                // No buttons on this page (they are switched off, or this is a second step).
                target = document.createElement('div');
                target.className = 'ace-social-signin';
                target.innerHTML = '<p class="ace-social-signin__message" role="status"></p>';
                form.insertAdjacentElement('afterend', target);
            }
            say(target, code);
        }
        resumeSecondStep();
        if (code || params().get('ace_proof')) window.history.replaceState(null, '', cleanUrl());
    };

    // After every other script's DOMContentLoaded work, so the login form's own handlers exist.
    if (document.readyState === 'complete') start();
    else window.addEventListener('load', start);
})();
