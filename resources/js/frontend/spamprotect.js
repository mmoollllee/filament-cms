/**
 * Spam-protected contact links — `SpamprotectHtml` turns every `mailto:`/`tel:`
 * link in rich text into `href="#"` with the encrypted address in
 * `data-spamprotect-token`, and the layout renders the key (`@spamprotectKey`).
 *
 * The script of yannkuesthardt/laravel-spamprotect binds the links it finds at
 * DOMContentLoaded and nothing later, so a link in a section the onepager loads
 * afterwards stayed dead: a phone button that did nothing. This one listens on the
 * document instead and covers every link, whenever it arrived. It decrypts a link
 * as soon as it is pointed at, focused or touched and writes the address into its
 * href, so the click follows it as any link (a long press shows the number); a
 * click that comes first opens the address itself.
 *
 * Same cipher as the package's own script (AES-256-CBC, key = SHA-256 of the
 * page's key). Apps still bundling that script, or a copy of it, keep working: a
 * link it bound is left to it, so a click does not open the address twice.
 */

const LINK = 'a[data-spamprotect-token]';

/** How laravel-spamprotect's script marks the links it bound: v3, and v2 with the copies apps made of it. */
const BOUND_BY_PACKAGE_SCRIPT = '[data-spamprotect-clickevent], [data-spamprotectclickevent]';

/** @type {WeakMap<HTMLAnchorElement, Promise<?string>>} */
const revealed = new WeakMap();

let installed = false;

async function decrypt(token, encryptionKey) {
    const cipher = JSON.parse(atob(token));
    const iv = new Uint8Array(cipher.iv.match(/.{1,2}/g).map((byte) => parseInt(byte, 16)));
    const ciphertext = new Uint8Array(atob(cipher.ct).split('').map((char) => char.charCodeAt(0)));
    const algorithm = { name: 'AES-CBC', iv };

    const keyHash = await window.crypto.subtle.digest('SHA-256', new TextEncoder().encode(encryptionKey));
    const key = await window.crypto.subtle.importKey('raw', keyHash, algorithm, false, ['decrypt']);

    return new TextDecoder().decode(await window.crypto.subtle.decrypt(algorithm, key, ciphertext));
}

/** The decrypted address of a link, written into its href; null when it cannot be read. */
function reveal(link) {
    if (!revealed.has(link)) {
        const encryptionKey = document.getElementById('spamprotect-key')?.dataset.spamprotectToken;

        // An empty key is one, too: the server encrypts with it while SPAMPROTECT_KEY is empty.
        revealed.set(link, encryptionKey !== undefined
            ? decrypt(link.dataset.spamprotectToken, encryptionKey)
                .then((address) => {
                    link.setAttribute('href', address);

                    return address;
                })
                .catch(() => null)
            : Promise.resolve(null));
    }

    return revealed.get(link);
}

function protectedLink(event) {
    return event.target instanceof Element ? event.target.closest(LINK) : null;
}

/**
 * Listen for protected links on the document. Idempotent: the runtime (index.js) calls
 * it on import, an app without that runtime calls it itself — at the top of its bundle,
 * not in `alpine:init`: the links need no Alpine.
 */
export function installSpamprotect() {
    if (installed || typeof document === 'undefined') {
        return;
    }

    installed = true;

    for (const type of ['pointerover', 'focusin', 'touchstart']) {
        document.addEventListener(type, (event) => {
            const link = protectedLink(event);

            if (link) {
                reveal(link);
            }
        }, { passive: true });
    }

    // Not deciding on defaultPrevented: the onepager cancels every click on a bare
    // "#" link in the capture phase, before this listener hears it.
    document.addEventListener('click', (event) => {
        const link = protectedLink(event);

        if (!link || link.getAttribute('href') !== '#' || link.matches(BOUND_BY_PACKAGE_SCRIPT)) {
            return;
        }

        event.preventDefault();

        reveal(link).then((address) => {
            if (address) {
                window.location.href = address;
            }
        });
    });
}

export default installSpamprotect;
