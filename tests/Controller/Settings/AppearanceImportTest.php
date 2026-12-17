<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Repository\User\User\UserRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * A theme import is limited by byte count before either JSON parser reads it.
 *
 * Without the limit, a body of any size would be read into memory whole and
 * decoded by both the export's `json_decode()` and the VS Code theme's JSONC
 * reader, one after the other.
 */
final class AppearanceImportTest extends WebTestCase
{
    private const int LIMIT = 1024 * 1024;

    public function testAnOversizedThemeIsRefusedBeforeDecoding(): void
    {
        // This would be a malformed theme if it reached the parser.
        $client = self::post(str_repeat(' ', self::LIMIT + 1));

        self::assertResponseStatusCodeSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        self::assertSame(
            ['ok' => false, 'error' => 'appearance.import.size'],
            json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testAThemeOfExactlyTheLimitReachesTheParser(): void
    {
        self::post(str_repeat(' ', self::LIMIT));

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    private static function post(string $body): KernelBrowser
    {
        $client = static::createClient();
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'e2e-admin@plmail.test']);

        if (null === $user) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $client->loginUser($user);
        $token = (string) $client->request('GET', '/mail/inbox')->filter('meta[name="csrf-token"]')->attr('content');

        $client->request(
            'POST',
            '/settings/appearance/import',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token],
            content: $body,
        );

        return $client;
    }
}
