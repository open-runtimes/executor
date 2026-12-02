<?php

declare(strict_types=1);

namespace Tests\Unit\Executor\Runner;

use OpenRuntimes\Executor\Runner\Maintenance;
use OpenRuntimes\Executor\Runner\Repository\Runtimes;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Utopia\Orchestration\Container;
use Utopia\Orchestration\Orchestration;
use Utopia\System\System;

final class MaintenanceTest extends TestCase
{
    private string $live;

    private string $stale;

    protected function setUp(): void
    {
        parent::setUp();

        $suffix = \bin2hex(\random_bytes(6));
        $this->live = '/tmp/' . System::getHostname() . '-live-' . $suffix;
        $this->stale = '/tmp/' . System::getHostname() . '-stale-' . $suffix;

        foreach ([$this->live, $this->stale] as $directory) {
            \mkdir($directory . '/logs', 0777, true);
            \file_put_contents($directory . '/logs/output.log', 'output');
        }
    }

    protected function tearDown(): void
    {
        foreach ([$this->live, $this->stale] as $directory) {
            if (\is_file($directory . '/logs/output.log')) {
                \unlink($directory . '/logs/output.log');
            }

            if (\is_dir($directory . '/logs')) {
                \rmdir($directory . '/logs');
            }

            if (\is_dir($directory)) {
                \rmdir($directory);
            }
        }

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

        $this->cleanupTmp(new Maintenance($orchestration, new Runtimes(16)));

        $this->assertSame('output', \file_get_contents($this->live . '/logs/output.log'));
        $this->assertDirectoryDoesNotExist($this->stale);
    }

    public function testCleanupDeletesNothingWhenContainersCannotBeListed(): void
    {
        $orchestration = $this->createMock(Orchestration::class);
        $orchestration
            ->expects($this->once())
            ->method('list')
            ->willThrowException(new \Exception('Docker is unavailable'));

        $this->cleanupTmp(new Maintenance($orchestration, new Runtimes(16)));

        $this->assertSame('output', \file_get_contents($this->live . '/logs/output.log'));
        $this->assertSame('output', \file_get_contents($this->stale . '/logs/output.log'));
    }

    private function cleanupTmp(Maintenance $maintenance): void
    {
        $method = new ReflectionMethod(Maintenance::class, 'cleanupTmp');
        $method->invoke($maintenance);
    }
}
