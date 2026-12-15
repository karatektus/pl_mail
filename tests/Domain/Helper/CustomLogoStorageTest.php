<?php

declare(strict_types=1);

namespace App\Tests\Domain\Helper;

use App\Domain\Helper\AppIconStorage;
use App\Domain\Helper\CustomLogoStorage;
use PHPUnit\Framework\TestCase;

/**
 * Where a user's own logo is kept (#600).
 *
 * It used to be var/custom-logos/, which compose.yaml has no volume for, so an
 * upgrade recreated the container and the logo was gone while the row still
 * named it. It is under uploads/ now, which every install keeps.
 */
final class CustomLogoStorageTest extends TestCase
{
    private const string USER = '7';

    private const string SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><circle cx="5" cy="5" r="4"/></svg>';

    private string $root;

    private AppIconStorage $appIcons;

    private CustomLogoStorage $logos;

    protected function setUp(): void
    {
        $this->root     = sys_get_temp_dir() . '/custom-logo-test-' . bin2hex(random_bytes(4));
        $this->appIcons = new AppIconStorage($this->root, 'storage', 'secret');
        $this->logos    = new CustomLogoStorage($this->appIcons, $this->root, 'storage');
    }

    protected function tearDown(): void
    {
        $this->logos->deleteAllFor(self::USER);

        foreach (['storage/uploads/custom-logos', 'storage/uploads', 'storage', ''] as $directory) {
            @rmdir($this->root . '/' . $directory);
        }
    }

    /** Under uploads/, the tree compose.yaml and the NAS templates keep. */
    public function testALogoIsKeptUnderUploads(): void
    {
        $hash = $this->logos->store(self::USER, self::SVG);

        self::assertFileExists($this->newPath($hash));
        self::assertSame($this->newPath($hash), $this->logos->pathFor($this->key(), $hash));
    }

    public function testDeletingForgetsTheLogo(): void
    {
        $hash = $this->logos->store(self::USER, self::SVG);

        $this->logos->deleteAllFor(self::USER);

        self::assertFileDoesNotExist($this->newPath($hash));
        self::assertFalse($this->logos->has(self::USER, $hash));
    }

    private function newPath(string $hash): string
    {
        return $this->root . '/storage/uploads/custom-logos/' . $this->key() . '/' . $hash . '.svg';
    }

    private function key(): string
    {
        return $this->appIcons->keyFor(self::USER);
    }
}
