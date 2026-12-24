/**
 * How a signed copy of a password-protected PDF is protected again.
 *
 * Signing a protected document means opening it with the password, drawing
 * on it and saving it again (#1195). pdf-lib saves a decrypted document in
 * the clear, so mail--pdf-sign encrypts the signed copy again, with the
 * password that opened it: the sender protected the file and already knows
 * the password, and a signed copy that arrives unprotected would be a
 * decision about their document nobody asked to make.
 *
 * PERMISSIONS ARE NOT KEPT. Every one is granted, on purpose: a restriction on
 * printing or copying is not protection — anybody holding the file can take
 * it off — and its only effect is to stop the person the file was sent to
 * from printing what they were asked to sign. The original's /P is therefore
 * not read at all, and a file that was only restricted, with no password to
 * open it, is saved with no encryption whatsoever.
 *
 * pdf-lib's default is the opposite, no permissions at all, which is why the
 * full set is spelled out here rather than left to the library.
 *
 * Pure values and functions, so tests/e2e/pdf-protection.spec.ts can import
 * them directly, as pdf-geometry.spec.ts does with the geometry.
 */

/** Every permission pdf-lib's encrypt() knows, granted. */
export const ALL_PERMISSIONS = Object.freeze({
    printing: "highResolution",
    modifying: true,
    copying: true,
    annotating: true,
    fillingForms: true,
    contentAccessibility: true,
    documentAssembly: true,
});

/**
 * The encrypt() options for a signed copy, or null when it needs none.
 *
 * Null for an empty password, which is what a document that only carried
 * restrictions was opened with: with every permission granted there is
 * nothing left for encryption to do.
 *
 * The owner password is random and never kept. Leaving it equal to the user
 * password would grant the same rights, so this is not about the
 * permissions; it is that pdf-lib needs one, and a known one would be a
 * second password to the file that nobody chose.
 */
export function protectionFor(password) {
    if (null === password || undefined === password || "" === password) {
        return null;
    }

    return {
        userPassword: password,
        ownerPassword: unguessablePassword(),
        permissions: { ...ALL_PERMISSIONS },
    };
}

/** 24 random bytes as hex: a password nobody will ever type. */
export function unguessablePassword() {
    const bytes = new Uint8Array(24);

    crypto.getRandomValues(bytes);

    return Array.from(bytes, (byte) => byte.toString(16).padStart(2, "0")).join("");
}
