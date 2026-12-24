/**
 * Types for assets/pdf_protection.js, so pdf-protection.spec.ts is checked.
 * A declaration file rather than `allowJs`, for the reason pdf_geometry.d.ts
 * gives.
 */

/** pdf-lib's permission flags, every one of them granted. */
export interface Permissions {
    printing: "highResolution";
    modifying: boolean;
    copying: boolean;
    annotating: boolean;
    fillingForms: boolean;
    contentAccessibility: boolean;
    documentAssembly: boolean;
}

/** What PDFDocument.encrypt() is given for a signed copy. */
export interface Protection {
    userPassword: string;
    ownerPassword: string;
    permissions: Permissions;
}

export const ALL_PERMISSIONS: Readonly<Permissions>;

/** null when there is no password to keep. */
export function protectionFor(password: string | null | undefined): Protection | null;
