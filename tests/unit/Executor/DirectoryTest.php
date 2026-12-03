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
        $canaries = $this->createCanaries();
        $runtime = $this->createPlantedTree($canaries);

        $this->assertTrue(Directory::delete($runtime));

        $this->assertFileDoesNotExist($runtime);
        $this->assertFalse(\is_link($runtime));
        $this->assertCanariesIntact($canaries);
    }

    public function testDeleteWithTrailingSlashRemovesTreeWithoutFollowingSymlinks(): void
    {
        $canaries = $this->createCanaries();
        $runtime = $this->createPlantedTree($canaries);

        $this->assertTrue(Directory::delete($runtime . '/'));

        $this->assertFileDoesNotExist($runtime);
        $this->assertCanariesIntact($canaries);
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

    public function testDeleteRemovesLinkToParentWithoutLooping(): void
    {
        $sibling = $this->createCanary('sibling');
        $runtime = $this->root . '/runtime';
        $this->assertTrue(\mkdir($runtime));
        $this->assertTrue(\symlink('..', $runtime . '/up'));

        $this->assertTrue(Directory::delete($runtime));

        $this->assertFileDoesNotExist($runtime);
        $this->assertDirectoryExists($this->root);
        $this->assertCanaryIntact($sibling, 'sibling');
    }

    public function testDeleteRemovesLinkToItselfWithoutLooping(): void
    {
        $runtime = $this->root . '/runtime';
        $this->assertTrue(\mkdir($runtime));
        $this->assertNotFalse(\file_put_contents($runtime . '/file.txt', 'content'));
        $this->assertTrue(\symlink($runtime, $runtime . '/self'));

        $this->assertTrue(Directory::delete($runtime));

        $this->assertFileDoesNotExist($runtime);
    }

    public function testDeleteRemovesDanglingLink(): void
    {
        $runtime = $this->root . '/runtime';
        $this->assertTrue(\mkdir($runtime));
        $this->assertTrue(\symlink($this->root . '/missing', $runtime . '/dangling'));

        $this->assertTrue(Directory::delete($runtime));

        $this->assertFileDoesNotExist($runtime);
        $this->assertFalse(\is_link($runtime . '/dangling'));
    }

    public function testDeleteRemovesLinkToOutsideFileNotTarget(): void
    {
        $file = $this->root . '/canary.txt';
        $this->assertNotFalse(\file_put_contents($file, 'sentinel'));

        $runtime = $this->root . '/runtime';
        $this->assertTrue(\mkdir($runtime));
        $this->assertTrue(\symlink($file, $runtime . '/link.txt'));

        $this->assertTrue(Directory::delete($runtime));

        $this->assertFileDoesNotExist($runtime);
        $this->assertSame('sentinel', \file_get_contents($file));
    }

    public function testDeleteRefusesEmptyPath(): void
    {
        $this->assertFalse(Directory::delete(''));
    }

    public function testDeleteRefusesRoot(): void
    {
        $this->assertFalse(Directory::delete('/'));
        $this->assertDirectoryExists('/');
    }

    public function testDeleteRefusesParentSegment(): void
    {
        $target = $this->createCanary('target');
        $runtime = $this->root . '/runtime';
        $this->assertTrue(\mkdir($runtime));

        $this->assertFalse(Directory::delete($runtime . '/../' . \basename($target)));

        $this->assertDirectoryExists($runtime);
        $this->assertCanaryIntact($target, 'target');
    }

    public function testDeleteRefusesCurrentSegment(): void
    {
        $canaries = $this->createCanaries();
        $runtime = $this->createPlantedTree($canaries);

        $this->assertFalse(Directory::delete('/.'));
        $this->assertFalse(Directory::delete('/./'));
        $this->assertFalse(Directory::delete($runtime . '/.'));
        $this->assertFalse(Directory::delete($runtime . '/./'));
        $this->assertFalse(Directory::delete($runtime . '/./src'));

        $this->assertDirectoryExists($runtime . '/src');
        $this->assertDirectoryExists($runtime . '/cache/nested/deeper');
        $this->assertSame('dot', \file_get_contents($runtime . '/..x'));
        $this->assertCanariesIntact($canaries);
    }

    public function testDeleteRemovesPathWithEmptySegment(): void
    {
        $canaries = $this->createCanaries();
        $runtime = $this->createPlantedTree($canaries);

        $this->assertTrue(Directory::delete($this->root . '//runtime'));

        $this->assertFileDoesNotExist($runtime);
        $this->assertCanariesIntact($canaries);
    }

    /**
     * @return array<string, string>
     */
    private function createCanaries(): array
    {
        return [
            'a' => $this->createCanary('a'),
            'b' => $this->createCanary('b'),
            'c' => $this->createCanary('c'),
        ];
    }

    /**
     * @param array<string, string> $canaries
     */
    private function createPlantedTree(array $canaries): string
    {
        $runtime = $this->root . '/runtime';
        $this->assertTrue(\mkdir($runtime . '/src', 0777, true));
        $this->assertTrue(\mkdir($runtime . '/cache/nested/deeper', 0777, true));
        $this->assertTrue(\symlink($canaries['a'], $runtime . '/src/link'));
        $this->assertTrue(\symlink($canaries['b'], $runtime . '/builds'));
        $this->assertTrue(\symlink($canaries['c'], $runtime . '/cache/.hidden'));
        $this->assertNotFalse(\file_put_contents($runtime . '/..x', 'dot'));
        $this->assertNotFalse(\file_put_contents($runtime . '/cache/nested/deeper/file.txt', 'nested'));

        return $runtime;
    }

    private function createCanary(string $name): string
    {
        $canary = $this->root . '/canary-' . $name;
        $this->assertTrue(\mkdir($canary . '/inner', 0777, true));
        $this->assertNotFalse(\file_put_contents($canary . '/sentinel.txt', 'sentinel-' . $name));
        $this->assertNotFalse(\file_put_contents($canary . '/inner/sentinel.txt', 'inner-' . $name));

        return $canary;
    }

    /**
     * @param array<string, string> $canaries
     */
    private function assertCanariesIntact(array $canaries): void
    {
        foreach ($canaries as $name => $canary) {
            $this->assertCanaryIntact($canary, $name);
        }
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
            if (\in_array($entry, ['.', '..'], true)) {
                continue;
            }

            $this->remove($path . '/' . $entry);
        }

        \rmdir($path);
    }
}
