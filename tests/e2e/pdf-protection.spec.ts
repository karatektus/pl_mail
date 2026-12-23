import { test, expect } from "@playwright/test";
import { ALL_PERMISSIONS, protectionFor } from "../../assets/pdf_protection.js";

/**
 * How a signed copy of a protected PDF is protected again, on its own (#1195).
 *
 * No browser: pure values and a pure function, imported directly, as
 * pdf-geometry.spec.ts does with the geometry. pdf-sign.spec.ts is where the
 * result is opened in pdf.js to show it is wired up.
 *
 * The claim is the one the maintainer made when the first version copied the
 * original's permissions: a restriction on printing or copying is ignored. So
 * every permission is granted, and a document that had no password to open it
 * gets no encryption at all.
 */
test.describe("pdf protection", () => {
    test("a document with no password to keep is not encrypted again", () => {
        expect(protectionFor(null)).toBeNull();
        expect(protectionFor(undefined)).toBeNull();
        expect(protectionFor("")).toBeNull();
    });

    test("a password is kept and every permission is granted", () => {
        const options = protectionFor("secret");

        expect(options).not.toBeNull();
        expect(options!.userPassword).toBe("secret");
        expect(options!.permissions).toEqual({
            printing: "highResolution",
            modifying: true,
            copying: true,
            annotating: true,
            fillingForms: true,
            contentAccessibility: true,
            documentAssembly: true,
        });
    });

    /**
     * pdf-lib's own default is no permissions at all, which made the first
     * signed copy unprintable in Preview. Every key pdf-lib knows has to be
     * here and granted, or that default fills the gap.
     */
    test("no permission is left to pdf-lib's default", () => {
        for (const [name, value] of Object.entries(ALL_PERMISSIONS)) {
            expect(value, name).toBeTruthy();
        }

        expect(Object.keys(ALL_PERMISSIONS)).toHaveLength(7);
    });

    /** Random, never the user password, never the same twice. */
    test("the owner password is one nobody knows", () => {
        const first = protectionFor("secret")!;
        const second = protectionFor("secret")!;

        expect(first.ownerPassword).not.toBe("secret");
        expect(first.ownerPassword).toMatch(/^[0-9a-f]{48}$/);
        expect(first.ownerPassword).not.toBe(second.ownerPassword);
    });

    /** Handed out as a copy, so pdf-lib cannot change the shared constant. */
    test("each answer carries its own permissions object", () => {
        const options = protectionFor("secret")!;

        options.permissions.copying = false;

        expect(ALL_PERMISSIONS.copying).toBe(true);
        expect(protectionFor("secret")!.permissions.copying).toBe(true);
    });
});
