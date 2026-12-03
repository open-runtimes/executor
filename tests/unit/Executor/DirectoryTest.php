<?php

declare(strict_types=1);

namespace Tests\Unit\Executor;

use OpenRuntimes\Executor\Directory;
use PHPUnit\Framework\TestCase;

final class DirectoryTest extends TestCase
{
    private string $root;

    private string $runtime;

    /**
     * @var array<string, string>
     */
    private array $canaries = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = \sys_get_temp_dir() . '/directory-' . \bin2hex(\random_bytes(6));
        \mkdir($this->root);

        foreach (['a', 'b', 'c'] as $name) {
            $canary = $this->root . '/canary-' . $name;
            \mkdir($canary);
            \file_put_contents($canary . '/sentinel', 'canary ' . $name);
            $this->canaries[$name] = $canary;
        }

        $this->runtime = $this->root . '/runtime';
        \mkdir($this->runtime . '/src/nested', 0777, true);
        \mkdir($this->runtime . '/cache');
        \file_put_contents($this->runtime . '/src/nested/code.js', 'code');
        \file_put_contents($this->runtime . '/..x', 'dot prefixed');
        \symlink($this->canaries['a'], $this->runtime . '/src/link');
        \symlink($this->canaries['b'], $this->runtime . '/builds');
        \symlink($this->canaries['c'], $this->runtime . '/cache/.hidden');
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);

        parent::tearDown();
    }

    public function testDeletesTheTreeWithoutFollowingSymlinks(): void
    {
        $this->assertTrue(Directory::delete($this->runtime));

        $this->assertFileDoesNotExist($this->runtime);
        $this->assertFalse(\is_link($this->runtime));
        $this->assertCanariesIntact();
    }

    public function testDeletesTheTreeWhenGivenATrailingSlash(): void
    {
        $this->assertTrue(Directory::delete($this->runtime . '/'));

        $this->assertFileDoesNotExist($this->runtime);
        $this->assertCanariesIntact();
    }

    public function testRemovesATopLevelSymlinkPassedWithATrailingSlash(): void
    {
        $link = $this->root . '/linked';
        \symlink($this->canaries['a'], $link);

        $this->assertTrue(Directory::delete($link . '/'));

        $this->assertFalse(\is_link($link));
        $this->assertFileDoesNotExist($link);
        $this->assertCanariesIntact();
    }

    public function testRemovesARegularFile(): void
    {
        $file = $this->root . '/file';
        \file_put_contents($file, 'content');

        $this->assertTrue(Directory::delete($file));

        $this->assertFileDoesNotExist($file);
    }

    public function testReturnsFalseForAMissingPath(): void
    {
        $this->assertFalse(Directory::delete($this->root . '/missing'));
    }

    public function testRemovesLoopingDanglingAndFileSymlinksWithoutFollowingThem(): void
    {
        $file = $this->root . '/canary-file';
        \file_put_contents($file, 'canary file');

        \symlink('..', $this->runtime . '/up');
        \symlink($this->runtime, $this->runtime . '/src/self');
        \symlink($this->root . '/missing', $this->runtime . '/dangling');
        \symlink($file, $this->runtime . '/cache/file');

        $this->assertTrue(Directory::delete($this->runtime));

        $this->assertFileDoesNotExist($this->runtime);
        $this->assertFalse(\is_link($this->runtime));
        $this->assertSame('canary file', \file_get_contents($file));
        $this->assertCanariesIntact();
    }

    public function testRefusesAnEmptyPath(): void
    {
        $this->assertFalse(Directory::delete(''));
    }

    public function testRefusesTheRootPath(): void
    {
        $this->assertFalse(Directory::delete('/'));
    }

    public function testRefusesAPathWithAParentSegment(): void
    {
        $this->assertFalse(Directory::delete($this->runtime . '/src/../cache'));

        $this->assertDirectoryExists($this->runtime . '/cache');
        $this->assertDirectoryExists($this->runtime . '/src');
    }

    public function testRefusesAPathWithACurrentSegment(): void
    {
        $this->assertFalse(Directory::delete('/.'));
        $this->assertFalse(Directory::delete('/./'));
        $this->assertFalse(Directory::delete($this->runtime . '/.'));
        $this->assertFalse(Directory::delete($this->runtime . '/./'));
        $this->assertFalse(Directory::delete($this->runtime . '/./src'));

        $this->assertDirectoryExists($this->runtime . '/src/nested');
        $this->assertDirectoryExists($this->runtime . '/cache');
        $this->assertSame('dot prefixed', \file_get_contents($this->runtime . '/..x'));
        $this->assertCanariesIntact();
    }

    public function testDeletesAPathWithAnEmptySegment(): void
    {
        $this->assertTrue(Directory::delete($this->root . '//runtime'));

        $this->assertFileDoesNotExist($this->runtime);
        $this->assertCanariesIntact();
    }

    private function assertCanariesIntact(): void
    {
        foreach ($this->canaries as $name => $canary) {
            $this->assertDirectoryExists($canary);
            $this->assertSame('canary ' . $name, \file_get_contents($canary . '/sentinel'));
        }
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
            if ($entry !== '.' && $entry !== '..') {
                $this->remove($path . '/' . $entry);
            }
        }

        \rmdir($path);
    }
}
