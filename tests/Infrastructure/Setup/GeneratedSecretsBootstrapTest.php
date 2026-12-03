<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Setup;

use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The pre-Dotenv bootstrap that surfaces the generated-config file to PHP.
 *
 * What matters here is MERCURE_PUBLIC_URL: nobody configures it on a normal
 * install. The admin enters one public URL during setup, and the hub — proxied
 * on that same origin — must follow it. If the derivation broke, every install
 * would come up working but never refresh by itself, which is the kind of
 * breakage nobody reports because nothing errors.
 *
 * The bootstrap mutates process globals once, so each case runs it in a child
 * process with exactly the environment under test.
 */
final class GeneratedSecretsBootstrapTest extends TestCase
{
    private string $secretsFile;

    protected function setUp(): void
    {
        $this->secretsFile = sys_get_temp_dir().'/plmail-bootstrap-'.bin2hex(random_bytes(6)).'/generated.env';
        mkdir(\dirname($this->secretsFile), 0700);
    }

    protected function tearDown(): void
    {
        if (is_file($this->secretsFile)) {
            unlink($this->secretsFile);
        }

        if (is_dir(\dirname($this->secretsFile))) {
            rmdir(\dirname($this->secretsFile));
        }
    }

    public function testTheHubUrlIsDerivedFromThePublicUrlTheAdminChoseDuringSetup(): void
    {
        file_put_contents($this->secretsFile, "APP_PUBLIC_URL=https://mail.example.com\n");

        self::assertSame(
            'https://mail.example.com/.well-known/mercure',
            $this->mercurePublicUrlSeenBy([]),
        );
    }

    public function testATrailingSlashInAnEnvironmentSuppliedPublicUrlDoesNotDoubleUp(): void
    {
        // PublicUrlSetting trims before writing, but an operator-supplied
        // environment value arrives exactly as typed.
        self::assertSame(
            'https://mail.example.com/.well-known/mercure',
            $this->mercurePublicUrlSeenBy(['APP_PUBLIC_URL' => 'https://mail.example.com/']),
        );
    }

    public function testAnExplicitHubUrlIsNeverOverriddenByTheDerivation(): void
    {
        file_put_contents($this->secretsFile, "APP_PUBLIC_URL=https://mail.example.com\n");

        self::assertSame(
            'https://hub.elsewhere.example/.well-known/mercure',
            $this->mercurePublicUrlSeenBy(['MERCURE_PUBLIC_URL' => 'https://hub.elsewhere.example/.well-known/mercure']),
        );
    }

    public function testAnEmptyHubVariableCountsAsAbsent(): void
    {
        // The TrueNAS compose passes every unconfigured value through as an
        // empty string; treating that as "configured" would kill the
        // derivation on exactly the installs that rely on it.
        file_put_contents($this->secretsFile, "APP_PUBLIC_URL=https://mail.example.com\n");

        self::assertSame(
            'https://mail.example.com/.well-known/mercure',
            $this->mercurePublicUrlSeenBy(['MERCURE_PUBLIC_URL' => '', 'APP_PUBLIC_URL' => '']),
        );
    }

    public function testNothingIsDerivedBeforeSetupHasStoredAPublicUrl(): void
    {
        self::assertSame('(unset)', $this->mercurePublicUrlSeenBy([]));
    }

    /**
     * The stock compose file sets the hub address to the `localhost` one on
     * every install, so it says nothing about what the operator wanted. An
     * install set up from another machine on the LAN kept it, and every browser
     * was told to subscribe on its own loopback.
     */
    public function testTheStockComposePlaceholderGivesWayToTheAddressChosenDuringSetup(): void
    {
        file_put_contents($this->secretsFile, "APP_PUBLIC_URL=https://192.168.2.2\n");

        self::assertSame(
            'https://192.168.2.2/.well-known/mercure',
            $this->mercurePublicUrlSeenBy(['MERCURE_PUBLIC_URL' => 'https://localhost/.well-known/mercure']),
        );
    }

    public function testThePlaceholderStaysWhereNoAddressWasEverStored(): void
    {
        // An install older than the setup question has no address on file and
        // is reached at https://localhost, where this value is the right one.
        self::assertSame(
            'https://localhost/.well-known/mercure',
            $this->mercurePublicUrlSeenBy(['MERCURE_PUBLIC_URL' => 'https://localhost/.well-known/mercure']),
        );
    }

    /**
     * A worker has no request, so the router builds absolute URLs from
     * DEFAULT_URI — the OAuth redirect URI among them, which goes out with
     * every token refresh. Left at .env's http://localhost, Microsoft refused
     * each refresh with AADSTS50011 although signing in had worked (#916).
     */
    public function testTheRoutersBaseAddressFollowsThePublicUrl(): void
    {
        file_put_contents($this->secretsFile, "APP_PUBLIC_URL=https://mail.example.com\n");

        self::assertSame('https://mail.example.com', $this->seenBy('DEFAULT_URI', []));
        self::assertSame('https://mail.example.com', $this->seenBy('DEFAULT_URI', ['APP_PUBLIC_URL' => 'https://mail.example.com/']), 'no trailing slash');
        self::assertSame('https://mail.example.com', $this->seenBy('DEFAULT_URI', ['DEFAULT_URI' => '']), 'an empty value counts as absent');
    }

    public function testAnOperatorsOwnRouterBaseAddressIsNeverOverridden(): void
    {
        file_put_contents($this->secretsFile, "APP_PUBLIC_URL=https://mail.example.com\n");

        self::assertSame('https://elsewhere.example', $this->seenBy('DEFAULT_URI', ['DEFAULT_URI' => 'https://elsewhere.example']));
    }

    public function testTheRouterBaseAddressIsLeftToDotenvBeforeSetupHasStoredOne(): void
    {
        self::assertSame('(unset)', $this->seenBy('DEFAULT_URI', []), '.env\'s http://localhost applies as before');
    }

    /**
     * The subscriber cookie's prefix follows the public address, because a
     * browser only keeps a `__Secure-` cookie that arrived over HTTPS. An
     * install on http://ip:port used to set one the browser threw away, and
     * live updates never started; nothing anywhere said why.
     */
    public function testTheCookieIsPrefixedOnlyWhereABrowserWillKeepIt(): void
    {
        file_put_contents($this->secretsFile, "APP_PUBLIC_URL=https://mail.example.com\n");

        self::assertSame('__Secure-mercure_access_token', $this->seenBy('MERCURE_COOKIE_NAME', []));

        file_put_contents($this->secretsFile, "APP_PUBLIC_URL=http://192.168.2.2:30504\n");

        self::assertSame('(unset)', $this->seenBy('MERCURE_COOKIE_NAME', []), 'left to the prefix-less default in services.yaml');
    }

    public function testNoPrefixIsAssumedBeforeSetupHasStoredAnAddress(): void
    {
        self::assertSame('(unset)', $this->seenBy('MERCURE_COOKIE_NAME', []));
    }

    public function testAnOperatorsOwnCookieNameIsNeverOverridden(): void
    {
        file_put_contents($this->secretsFile, "APP_PUBLIC_URL=https://mail.example.com\n");

        self::assertSame('plmail', $this->seenBy('MERCURE_COOKIE_NAME', ['MERCURE_COOKIE_NAME' => 'plmail']));
    }

    /**
     * Stored attachment paths begin with the storage directory, relative to the
     * project root. An absolute path inside the project has to come out as the
     * same relative one, or an install that switched spelling would stop
     * finding every file it had already written.
     */
    public function testAnAbsoluteStorageDirInsideTheProjectBecomesTheRelativeOne(): void
    {
        $project = \dirname(__DIR__, 3);

        self::assertSame('var/data', $this->seenBy('APP_STORAGE_DIR', ['APP_STORAGE_DIR' => $project.'/var/data']));
        self::assertSame('var/data', $this->seenBy('APP_STORAGE_DIR', ['APP_STORAGE_DIR' => $project.'/var/data/']));
        self::assertSame('var/data', $this->seenBy('APP_STORAGE_DIR', ['APP_STORAGE_DIR' => 'var/data']), 'a relative one is left alone');
    }

    public function testAStorageDirOutsideTheProjectIsRefusedRatherThanHalfHonoured(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/APP_STORAGE_DIR/');

        $this->seenBy('APP_STORAGE_DIR', ['APP_STORAGE_DIR' => '/mnt/elsewhere']);
    }

    /**
     * Beside the generated secrets, wherever a deployment keeps them — the
     * TrueNAS layouts point APP_SECRETS_FILE into their data dataset, and a
     * fixed var/secrets/jwt was the container's own filesystem there, minted
     * afresh by every service on every start.
     */
    public function testTheJwtKeypairLivesBesideTheGeneratedSecrets(): void
    {
        $dir = \dirname($this->secretsFile);

        self::assertSame($dir.'/jwt/private.pem', $this->seenBy('JWT_SECRET_KEY', []));
        self::assertSame($dir.'/jwt/public.pem', $this->seenBy('JWT_PUBLIC_KEY', []));
    }

    public function testAnOperatorsOwnJwtKeyPathIsNeverOverridden(): void
    {
        self::assertSame(
            '/elsewhere/private.pem',
            $this->seenBy('JWT_SECRET_KEY', ['JWT_SECRET_KEY' => '/elsewhere/private.pem']),
        );
    }

    /**
     * All in one container, the hub is a local process, and a `docker exec`
     * session (which never runs the entrypoint) has to publish there too.
     */
    public function testAllInOnePublishesToTheLocalHub(): void
    {
        self::assertSame('http://127.0.0.1:3000/.well-known/mercure', $this->seenBy('MERCURE_URL', ['APP_ALL_IN_ONE' => '1']));
        self::assertSame('(unset)', $this->seenBy('MERCURE_URL', ['APP_ALL_IN_ONE' => '0']), 'off, .env\'s `mercure` container address applies as before');
        self::assertSame(
            'http://hub.example/.well-known/mercure',
            $this->seenBy('MERCURE_URL', ['APP_ALL_IN_ONE' => 'true', 'MERCURE_URL' => 'http://hub.example/.well-known/mercure']),
            'an operator\'s own address wins',
        );
    }

    /**
     * @param array<string, string> $env
     */
    private function mercurePublicUrlSeenBy(array $env): string
    {
        return $this->seenBy('MERCURE_PUBLIC_URL', $env);
    }

    /**
     * Run the bootstrap in a child PHP process carrying exactly $env, and
     * return the value of $name it left behind.
     *
     * @param array<string, string> $env
     */
    private function seenBy(string $name, array $env): string
    {
        $bootstrap = \dirname(__DIR__, 3).'/config/bootstrap_generated_secrets.php';

        $code = sprintf(
            'require %s; echo $_SERVER[%2$s] ?? $_ENV[%2$s] ?? "(unset)";',
            var_export($bootstrap, true),
            var_export($name, true),
        );

        $process = proc_open(
            [PHP_BINARY, '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env + ['APP_SECRETS_FILE' => $this->secretsFile],
        );

        if (false === \is_resource($process)) {
            throw new RuntimeException('Could not start the child PHP process.');
        }

        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (0 !== proc_close($process)) {
            throw new RuntimeException('The bootstrap crashed: '.$errors);
        }

        return $output;
    }
}
