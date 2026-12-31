<?php

declare(strict_types=1);

namespace App\Tests\Security;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * Every CSRF token the page's JavaScript posts with is stateless (csrf.yaml).
 *
 * A token stored in the session goes stale with it: a page left open across a
 * restart, signed back in by "keep me logged in", still carries the old one,
 * and its posts are refused with "Invalid CSRF token" — the workspace counts
 * did that once per open page on every restart. Those tokens reach the page as
 * `data-…-token-value="{{ csrf_token('id') }}"`, or as `data-…-csrf-value` for
 * the controllers that name their value `csrf` (#1376), so each such id has to
 * be in `stateless_token_ids`. Per-object ids (`'reply_signed' ~ part.id`)
 * cannot be listed and are not matched here.
 */
final class PageTokensAreStatelessTest extends TestCase
{
    public function testEveryTokenInADataAttributeIsStateless(): void
    {
        $config    = Yaml::parseFile(\dirname(__DIR__, 2) . '/config/packages/csrf.yaml');
        $stateless = $config['framework']['csrf_protection']['stateless_token_ids'] ?? [];
        self::assertIsArray($stateless);

        $found = [];

        foreach ((new Finder())->files()->in(\dirname(__DIR__, 2) . '/templates')->name('*.twig') as $file) {
            preg_match_all('/data-[a-z0-9-]+-(?:token|csrf)-value="\{\{\s*csrf_token\(\'([^\']+)\'\)\s*\}\}"/', $file->getContents(), $matches);

            foreach ($matches[1] as $id) {
                $found[$id][] = $file->getRelativePathname();
            }
        }

        self::assertNotEmpty($found, 'no data-…-token-value or data-…-csrf-value attributes found; has the markup changed?');

        $missing = array_diff_key($found, array_flip($stateless));

        self::assertSame(
            [],
            array_map(static fn (array $files): string => implode(', ', array_unique($files)), $missing),
            'a token the page posts with is stored in the session and goes stale with it; add its id to stateless_token_ids in config/packages/csrf.yaml',
        );
    }
}
