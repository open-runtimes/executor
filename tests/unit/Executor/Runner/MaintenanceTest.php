<?php

declare(strict_types=1);

namespace Tests\Unit\Executor\Runner;

use OpenRuntimes\Executor\Runner\Maintenance;
use OpenRuntimes\Executor\Runner\Repository\Runtimes;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Utopia\Orchestration\Container;
use Utopia\Orchestration\Exception\Orchestration as OrchestrationException;
use Utopia\Orchestration\Orchestration;
use Utopia\System\System;

final class MaintenanceTest extends TestCase
{
    private string $root;

    private string $temporary;

    private string $canary;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/executor-maintenance-' . \bin2hex(\random_bytes(8));
        $this->temporary = $this->root . '/tmp';
        $this->canary = $this->root . '/canary';

        $this->assertTrue(\mkdir($this->temporary, 0777, true));
        $this->assertTrue(\mkdir($this->canary));
        $this->assertNotFalse(\file_put_contents($this->canary . '/sentinel.txt', 'sentinel'));
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testCleanupKeepsLiveContainerFolderAndDeletesStaleOneWithoutFollowingLinks(): void
    {
        $live = $this->createRuntimeFolder('live');
        $stale = $this->createRuntimeFolder('stale');
        $foreign = $this->temporary . '/unrelated';
        $this->assertTrue(\mkdir($foreign));

        $orchestration = $this->createStub(Orchestration::class);
        $orchestration->method('list')->willReturn([new Container(\basename($live))]);

        $this->cleanup($orchestration);

        $this->assertDirectoryExists($live);
        $this->assertTrue(\is_link($live . '/logs/link'));
        $this->assertFileDoesNotExist($stale);
        $this->assertFalse(\is_link($stale));
        $this->assertDirectoryExists($foreign);
        $this->assertCanaryIntact();
    }

    public function testCleanupDeletesNothingWhenListingContainersFails(): void
    {
        $first = $this->createRuntimeFolder('first');
        $second = $this->createRuntimeFolder('second');

        $orchestration = $this->createStub(Orchestration::class);
        $orchestration->method('list')->willThrowException(new OrchestrationException('Docker unavailable'));

        $this->cleanup($orchestration);

        $this->assertDirectoryExists($first);
        $this->assertDirectoryExists($second);
        $this->assertTrue(\is_link($first . '/logs/link'));
        $this->assertCanaryIntact();
    }

    private function cleanup(Orchestration $orchestration): void
    {
        $maintenance = new Maintenance($orchestration, new Runtimes(16), $this->temporary);

        $method = new ReflectionMethod(Maintenance::class, 'cleanupTmp');
        $method->invoke($maintenance);
    }

    private function createRuntimeFolder(string $suffix): string
    {
        $folder = $this->temporary . '/' . System::getHostname() . '-' . $suffix;
        $this->assertTrue(\mkdir($folder . '/logs', 0777, true));
        $this->assertTrue(\symlink($this->canary, $folder . '/logs/link'));
        $this->assertNotFalse(\file_put_contents($folder . '/logs/output.log', 'output'));

        return $folder;
    }

    private function assertCanaryIntact(): void
    {
        $this->assertDirectoryExists($this->canary, 'Canary directory was deleted.');
        $this->assertSame('sentinel', \file_get_contents($this->canary . '/sentinel.txt'));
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
