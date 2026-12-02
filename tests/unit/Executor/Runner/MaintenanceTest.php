<?php

declare(strict_types=1);

namespace Tests\Unit\Executor\Runner;

use Exception;
use OpenRuntimes\Executor\Runner\Maintenance;
use OpenRuntimes\Executor\Runner\Repository\Runtimes;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Utopia\Orchestration\Container;
use Utopia\Orchestration\Orchestration;
use Utopia\System\System;

final class MaintenanceTest extends TestCase
{
    private string $root;

    private string $temporary;

    private string $canary;

    private string $live;

    private string $stale;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = \sys_get_temp_dir() . '/maintenance-' . \bin2hex(\random_bytes(6));
        $this->temporary = $this->root . '/temporary';
        $this->canary = $this->root . '/canary';
        $this->live = $this->temporary . '/' . System::getHostname() . '-live';
        $this->stale = $this->temporary . '/' . System::getHostname() . '-stale';

        \mkdir($this->canary, 0777, true);
        \file_put_contents($this->canary . '/sentinel', 'canary');

        foreach ([$this->live, $this->stale] as $directory) {
            \mkdir($directory . '/logs', 0777, true);
            \file_put_contents($directory . '/logs/output.log', 'output');
        }

        \symlink($this->canary, $this->stale . '/logs/link');
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);

        parent::tearDown();
    }

    public function testCleanupKeepsTheTempDirectoryOfALiveContainer(): void
    {
        $orchestration = $this->createMock(Orchestration::class);
        $orchestration
            ->expects($this->once())
            ->method('list')
            ->with(['label' => 'openruntimes-executor=' . System::getHostname()])
            ->willReturn([new Container(\basename($this->live), 'id')]);

        $this->cleanupTmp($orchestration);

        $this->assertSame('output', \file_get_contents($this->live . '/logs/output.log'));
        $this->assertFileDoesNotExist($this->stale);
        $this->assertFalse(\is_link($this->stale . '/logs/link'));
        $this->assertSame('canary', \file_get_contents($this->canary . '/sentinel'));
    }

    public function testCleanupDeletesNothingWhenContainersCannotBeListed(): void
    {
        $orchestration = $this->createMock(Orchestration::class);
        $orchestration
            ->expects($this->once())
            ->method('list')
            ->willThrowException(new Exception('Docker is unavailable'));

        $this->cleanupTmp($orchestration);

        $this->assertSame('output', \file_get_contents($this->live . '/logs/output.log'));
        $this->assertSame('output', \file_get_contents($this->stale . '/logs/output.log'));
        $this->assertSame('canary', \file_get_contents($this->canary . '/sentinel'));
    }

    private function cleanupTmp(Orchestration $orchestration): void
    {
        $maintenance = new Maintenance($orchestration, new Runtimes(16), $this->temporary);
        $method = new ReflectionMethod(Maintenance::class, 'cleanupTmp');
        $method->invoke($maintenance);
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
