<?php

/**
 * Returns the importmap for this application.
 *
 * - "path" is a path inside the asset mapper system. Use the
 *     "debug:asset-map" command to see the full list of paths.
 *
 * - "entrypoint" (JavaScript only) set to true for any module that will
 *     be used as an "entrypoint" (and passed to the importmap() Twig function).
 *
 * The "importmap:require" command can be used to add new entries to this file.
 *
 * @return array<string, array{    // Import name as key, description of the imported file as value
 *     path: string,               // Logical, relative or absolute path to the file
 *     type?: 'js'|'css'|'json',   // Type of the file, defaults to 'js'
 *     entrypoint?: bool,          // Whether the file is an entrypoint, for 'js' only
 * }|array{
 *     version: string,            // Version of the remote package
 *     package_specifier?: string, // Remote "package-name/path" specifier, defaults to the import name
 *     type?: 'js'|'css'|'json',
 *     entrypoint?: bool,
 *     esm?: bool,                 // Whether jsDelivr's ESM build is used, defaults to true
 * }>
 */
return [
    '@cantoo/pdf-lib' => ['version' => '2.11.1'],
    '@fortawesome/fontawesome-free/css/all.css' => ['version' => '7.3.1', 'type' => 'css'],
    '@hotwired/stimulus' => ['version' => '3.2.2'],
    '@hotwired/turbo' => ['version' => '8.0.23'],
    '@noble/ciphers/aes.js' => ['version' => '2.5.0'],
    '@noble/hashes/hkdf.js' => ['version' => '2.5.1'],
    '@noble/hashes/legacy.js' => ['version' => '2.5.1'],
    '@noble/hashes/pbkdf2.js' => ['version' => '2.5.1'],
    '@noble/hashes/sha2.js' => ['version' => '2.5.1'],
    '@noble/hashes/utils.js' => ['version' => '2.5.1'],
    '@noble/hashes/webcrypto.js' => ['version' => '2.5.1'],
    '@orchidjs/sifter' => ['version' => '1.2.0'],
    '@orchidjs/unicode-variants' => ['version' => '1.2.2'],
    '@peculiar/utils' => ['version' => '4.1.2'],
    '@scure/bip39' => ['version' => '2.5.0'],
    '@scure/bip39/wordlists/english.js' => ['version' => '2.5.0'],
    '@symfony/stimulus-bundle' => ['path' => './vendor/symfony/stimulus-bundle/assets/dist/loader.js'],
    'app' => ['path' => './assets/app.js', 'entrypoint' => true],
    'asn1js' => ['version' => '4.1.0'],
    'bytestreamjs' => ['version' => '3.0.0'],
    'culori' => ['version' => '4.0.2'],
    'dompurify' => ['version' => '3.5.2'],
    'emoji-picker-element' => ['version' => '1.30.2'],
    'fflate' => ['version' => '0.8.4'],
    'html-entities' => ['version' => '2.6.1'],
    // What's new → Send feedback → "Attach a screenshot of the page you were on"
    // (#165). Draws the page behind the dialog into a PNG in the browser;
    // imported only when somebody ticks that box, so nobody else loads it.
    'html-to-image' => ['version' => '2.2.5'],
    'idiomorph' => ['version' => '0.8.0'],
    'node-html-better-parser' => ['version' => '1.5.9'],
    'openpgp' => ['version' => '6.3.3'],
    'pkijs' => ['version' => '4.0.1'],
    'postal-mime' => ['version' => '4.3.0'],
    'sortablejs' => ['version' => '1.15.7'],
    'tom-select' => ['version' => '2.7.0'],
    'tom-select/dist/css/tom-select.bootstrap4.css' => ['version' => '2.7.0', 'type' => 'css'],
    'tom-select/dist/css/tom-select.bootstrap5.css' => ['version' => '2.7.0', 'type' => 'css'],
    'tom-select/dist/css/tom-select.default.css' => ['version' => '2.7.0', 'type' => 'css'],
    'tom-select/dist/css/tom-select.default.min.css' => ['version' => '2.7.0', 'type' => 'css'],
    'tslib' => ['version' => '2.9.1'],
    'uqr' => ['version' => '0.1.3'],
];
