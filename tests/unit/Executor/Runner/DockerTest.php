<?php

declare(strict_types=1);

namespace Tests\Unit\Executor\Runner;

use Exception;
use OpenRuntimes\Executor\Runner\Docker;
use OpenRuntimes\Executor\Runner\Repository\Runtimes;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Utopia\Orchestration\Exception\Orchestration as OrchestrationException;
use Utopia\Orchestration\Orchestration;

final class DockerTest extends TestCase
{
    private const string RUNTIME = 'host-runtime';

    private ?string $root = null;

    protected function tearDown(): void
    {
        if ($this->root !== null) {
            $this->remove($this->root);
        }

        parent::tearDown();
    }

    public function testBuildCommandsUseOriginalUserCommand(): void
    {
        $docker = $this->createDocker();
        $commands = $this->invokeGetBuildCommands($docker, 'echo original-user-command', 'v5');

        $this->assertSame('bash', $commands[0]);
        $this->assertStringContainsString('echo original-user-command', $commands[2]);
        $this->assertStringNotContainsString('build-cache.sh', $commands[2]);
        $this->assertStringNotContainsString('/cache/build-command.sh', $commands[2]);
    }

    public function testNoBuildCommandScriptReferenceRemains(): void
    {
        $docker = $this->createDocker();

        foreach (['v2', 'v5'] as $version) {
            $commands = $this->invokeGetBuildCommands($docker, 'echo test', $version);
            $this->assertStringNotContainsString('/cache/build-command.sh', \implode(' ', $commands));
        }
    }

    public function testNoCacheLifecycleShellCommandsAreGenerated(): void
    {
        $docker = $this->createDocker();
        $commands = $this->invokeGetBuildCommands($docker, 'npm install', 'v5');
        $command = \implode(' ', $commands);

        $this->assertStringNotContainsString('restore-build-cache.sh', $command);
        $this->assertStringNotContainsString('save-build-cache.sh', $command);
        $this->assertStringNotContainsString('build-cache-restore.sh', $command);
        $this->assertStringNotContainsString('build-cache-save.sh', $command);
    }

    public function testBuildCommandsReportSilentNonZeroExit(): void
    {
        $docker = $this->createDocker();

        foreach (['v2', 'v5'] as $version) {
            $commands = $this->invokeGetBuildCommands($docker, 'exit 1', $version);
            $command = \implode(' ', $commands);

            $this->assertStringContainsString('Build command exited with code $status.', $command);
            $this->assertStringContainsString('exit $status', $command);
        }
    }

    public function testInvalidBuildCacheKeyIsRejected(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionCode(400);

        $method = new ReflectionMethod(Docker::class, 'validateBuildCacheKey');
        $method->invoke($this->createDocker(), '..');
    }

    public function testRemoveRuntimeDeletesTheTempDirectoryOnceTheContainerIsGone(): void
    {
        $orchestration = $this->createMock(Orchestration::class);
        $orchestration
            ->expects($this->once())
            ->method('remove')
            ->with(self::RUNTIME, true)
            ->willReturn(true);

        $this->removeRuntime($orchestration);

        $this->assertFileDoesNotExist($this->root . '/temporary/' . self::RUNTIME);
        $this->assertSame('canary', \file_get_contents($this->root . '/canary/sentinel'));
    }

    public function testRemoveRuntimeKeepsTheTempDirectoryWhenTheContainerIsNotRemoved(): void
    {
        $orchestration = $this->createMock(Orchestration::class);
        $orchestration
            ->expects($this->once())
            ->method('remove')
            ->willReturn(false);

        $this->removeRuntime($orchestration);

        $this->assertSame('output', \file_get_contents($this->root . '/temporary/' . self::RUNTIME . '/logs/output.log'));
        $this->assertTrue(\is_link($this->root . '/temporary/' . self::RUNTIME . '/logs/link'));
    }

    public function testRemoveRuntimeKeepsTheTempDirectoryWhenRemovalThrows(): void
    {
        $orchestration = $this->createMock(Orchestration::class);
        $orchestration
            ->expects($this->once())
            ->method('remove')
            ->willThrowException(new OrchestrationException('Failed to remove container'));

        $this->removeRuntime($orchestration);

        $this->assertSame('output', \file_get_contents($this->root . '/temporary/' . self::RUNTIME . '/logs/output.log'));
        $this->assertTrue(\is_link($this->root . '/temporary/' . self::RUNTIME . '/logs/link'));
    }

    private function removeRuntime(Orchestration $orchestration): void
    {
        $this->root = \sys_get_temp_dir() . '/docker-' . \bin2hex(\random_bytes(6));
        $runtime = $this->root . '/temporary/' . self::RUNTIME;

        \mkdir($this->root . '/canary', 0777, true);
        \file_put_contents($this->root . '/canary/sentinel', 'canary');
        \mkdir($runtime . '/logs', 0777, true);
        \file_put_contents($runtime . '/logs/output.log', 'output');
        \symlink($this->root . '/canary', $runtime . '/logs/link');

        $docker = new Docker($orchestration, new Runtimes(16), [], $this->root . '/temporary');
        $method = new ReflectionMethod(Docker::class, 'removeRuntime');
        $method->invoke($docker, self::RUNTIME);
    }

    /**
     * @return string[]
     */
    private function invokeGetBuildCommands(Docker $docker, string $command, string $version): array
    {
        $method = new ReflectionMethod(Docker::class, 'getBuildCommands');

        return $method->invoke($docker, $command, $version);
    }

    private function createDocker(): Docker
    {
        $reflection = new ReflectionClass(Docker::class);
        return $reflection->newInstanceWithoutConstructor();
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
