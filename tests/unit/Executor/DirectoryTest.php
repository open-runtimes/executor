<?php

declare(strict_types=1);

namespace Tests\Unit\Executor;

use OpenRuntimes\Executor\Directory;
use PHPUnit\Framework\TestCase;

final class DirectoryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/executor-directory-' . \bin2hex(\random_bytes(8));
        $this->assertTrue(\mkdir($this->root));
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testDeleteRemovesTreeWithoutFollowingSymlinks(): void
    {
        $canaries = [
            'a' => $this->createCanary('a'),
            'b' => $this->createCanary('b'),
            'c' => $this->createCanary('c'),
        ];

        $runtime = $this->root . '/runtime';
        $this->assertTrue(\mkdir($runtime . '/src', 0777, true));
        $this->assertTrue(\mkdir($runtime . '/cache/nested/deeper', 0777, true));
        $this->assertTrue(\symlink($canaries['a'], $runtime . '/src/link'));
        $this->assertTrue(\symlink($canaries['b'], $runtime . '/builds'));
        $this->assertTrue(\symlink($canaries['c'], $runtime . '/cache/.hidden'));
        $this->assertNotFalse(\file_put_contents($runtime . '/..x', 'dot'));
        $this->assertNotFalse(\file_put_contents($runtime . '/cache/nested/deeper/file.txt', 'nested'));

        $this->assertTrue(Directory::delete($runtime));

        $this->assertFileDoesNotExist($runtime);
        $this->assertFalse(\is_link($runtime));
        foreach ($canaries as $name => $canary) {
            $this->assertCanaryIntact($canary, $name);
        }
    }

    public function testDeleteWithTrailingSlashRemovesLinkNotTarget(): void
    {
        $canary = $this->createCanary('target');
        $link = $this->root . '/link';
        $this->assertTrue(\symlink($canary, $link));

        $this->assertTrue(Directory::delete($link . '/'));

        $this->assertFalse(\is_link($link));
        $this->assertFileDoesNotExist($link);
        $this->assertCanaryIntact($canary, 'target');
    }

    public function testDeleteRemovesRegularFile(): void
    {
        $file = $this->root . '/file.txt';
        $this->assertNotFalse(\file_put_contents($file, 'content'));

        $this->assertTrue(Directory::delete($file));

        $this->assertFileDoesNotExist($file);
    }

    public function testDeleteReturnsFalseForMissingPath(): void
    {
        $this->assertFalse(Directory::delete($this->root . '/missing'));
    }

    private function createCanary(string $name): string
    {
        $canary = $this->root . '/canary-' . $name;
        $this->assertTrue(\mkdir($canary . '/inner', 0777, true));
        $this->assertNotFalse(\file_put_contents($canary . '/sentinel.txt', 'sentinel-' . $name));
        $this->assertNotFalse(\file_put_contents($canary . '/inner/sentinel.txt', 'inner-' . $name));

        return $canary;
    }

    private function assertCanaryIntact(string $canary, string $name): void
    {
        $this->assertDirectoryExists($canary, 'Canary directory was deleted: ' . $canary);
        $this->assertSame('sentinel-' . $name, \file_get_contents($canary . '/sentinel.txt'));
        $this->assertSame('inner-' . $name, \file_get_contents($canary . '/inner/sentinel.txt'));
    }

    private function remove(string $path): void
    {
        if (\is_link($path) || \is_file($path)) {
            \unlink($path);
            return;
        }

        if (!\is_dir($path)) {
            return;
        }

        foreach (\scandir($path) ?: [] as $entry) {
            if ($entry === '.') {
                continue;
            }

            if ($entry === '..') {
                continue;
            }

            $this->remove($path . '/' . $entry);
        }

        \rmdir($path);
    }
}
