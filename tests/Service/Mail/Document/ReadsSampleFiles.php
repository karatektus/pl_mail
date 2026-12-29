<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Document;

/**
 * Writes a sample document to a temporary file for a reader to open, and
 * removes it after the test.
 */
trait ReadsSampleFiles
{
    /** @var list<string> */
    private array $sampleFiles = [];

    private function file(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'document-test');
        file_put_contents($path, $bytes);
        $this->sampleFiles[] = $path;

        return $path;
    }

    protected function tearDown(): void
    {
        array_map(static fn (string $path): bool => @unlink($path), $this->sampleFiles);
        $this->sampleFiles = [];

        parent::tearDown();
    }

    /** @param array<string, string> $entries */
    private function zipFile(array $entries): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'document-test');
        $zip  = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);

        foreach ($entries as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }

        $zip->close();
        $this->sampleFiles[] = $path;

        return $path;
    }
}
