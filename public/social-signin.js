/* Social sign-in buttons, loaded on demand. Google's library is fetched only when a button is
   about to be shown. Config comes from window.aceSocialSignin.google (Social_Signin::config()).

   window.aceSocialSignin.mountGoogle(element, {
       redirectTo,              where to land afterwards (same site); the server may override it
       connectNonce,            link Google to the signed-in member (Social_Signin::google_connect_nonce())
       theme, text, shape, width,   Google button options
       icon,                    true for the round logo-only button
       onBusy(bool), onError(code), onSuccess(url)   onSuccess defaults to following the redirect
   }) returns a promise that resolves once the button is drawn. */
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
})();
