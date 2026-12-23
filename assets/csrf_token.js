// The token of a request sent with fetch(), proven like the forms' ones (csrf_protection_controller.js):
// a random value, sent both in the request and in a cookie.
//
// The origin of the request alone isn't enough: once a form of the session (the login, the heart…)
// has used the double proof, Symfony refuses the requests that come without it.
export function doubleSubmitToken(name)
{
    // Not a stateless token (see csrf.yaml): sent as it is.
    if (!/^[-_a-zA-Z0-9]{4,22}$/.test(name)) {
        return name;
    }

    const token = btoa(String.fromCharCode(...crypto.getRandomValues(new Uint8Array(18))));
    const secure = window.location.protocol === 'https:';

    // The server clears the cookie in its answer; the short life is for a request that never gets there.
    document.cookie = `${secure ? '__Host-' : ''}${name}_${token}=${name}; path=/; samesite=strict; max-age=60${secure ? '; secure' : ''}`;

    return token;
}
