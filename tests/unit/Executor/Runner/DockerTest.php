<?php

declare(strict_types=1);

namespace Tests\Unit\Executor\Runner;

use OpenRuntimes\Executor\Runner\Docker;
use OpenRuntimes\Executor\Runner\Repository\Runtimes;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Utopia\Orchestration\Exception\Orchestration as OrchestrationException;
use Utopia\Orchestration\Orchestration;

final class DockerTest extends TestCase
{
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
        $this->expectException(\Exception::class);
        $this->expectExceptionCode(400);

        $method = new ReflectionMethod(Docker::class, 'validateBuildCacheKey');
        $method->invoke($this->createDocker(), '..');
    }

    public function testTeardownDeletesFolderOnceContainerIsRemoved(): void
    {
        [$root, $folder, $canary] = $this->createTeardownTree();

        try {
            $orchestration = $this->createMock(Orchestration::class);
            $orchestration->expects($this->once())->method('remove')->with('runtime', true)->willReturn(true);

            $this->invokeTeardown($orchestration, $folder);

            $this->assertFileDoesNotExist($folder);
            $this->assertFalse(\is_link($folder . '/logs/link'));
            $this->assertSame('sentinel', \file_get_contents($canary . '/sentinel.txt'));
        } finally {
            $this->remove($root);
        }
    }

    public function testTeardownKeepsFolderWhenContainerRemovalFails(): void
    {
        [$root, $folder, $canary] = $this->createTeardownTree();

        try {
            $orchestration = $this->createStub(Orchestration::class);
            $orchestration->method('remove')->willReturn(false);

            $this->invokeTeardown($orchestration, $folder);

            $this->assertDirectoryExists($folder);
            $this->assertTrue(\is_link($folder . '/logs/link'));
            $this->assertSame('sentinel', \file_get_contents($canary . '/sentinel.txt'));
        } finally {
            $this->remove($root);
        }
    }

    public function testTeardownKeepsFolderWhenContainerRemovalThrows(): void
    {
        [$root, $folder, $canary] = $this->createTeardownTree();

        try {
            $orchestration = $this->createStub(Orchestration::class);
            $orchestration->method('remove')->willThrowException(new OrchestrationException('Container still running'));

            $this->invokeTeardown($orchestration, $folder);

            $this->assertDirectoryExists($folder);
            $this->assertTrue(\is_link($folder . '/logs/link'));
            $this->assertSame('sentinel', \file_get_contents($canary . '/sentinel.txt'));
        } finally {
            $this->remove($root);
        }
    }

    private function invokeTeardown(Orchestration $orchestration, string $folder): void
    {
        $docker = new Docker($orchestration, new Runtimes(16), []);
        $method = new ReflectionMethod(Docker::class, 'teardown');
        $method->invoke($docker, 'runtime', $folder);
    }

    /**
     * @return array{string, string, string}
     */
    private function createTeardownTree(): array
    {
        $root = \sys_get_temp_dir() . '/executor-docker-' . \bin2hex(\random_bytes(8));
        $folder = $root . '/runtime';
        $canary = $root . '/canary';

        $this->assertTrue(\mkdir($folder . '/logs', 0777, true));
        $this->assertTrue(\mkdir($canary));
        $this->assertNotFalse(\file_put_contents($canary . '/sentinel.txt', 'sentinel'));
        $this->assertTrue(\symlink($canary, $folder . '/logs/link'));

        return [$root, $folder, $canary];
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
}
