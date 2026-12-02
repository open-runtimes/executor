<?php

namespace OpenRuntimes\Executor\Runner;

use OpenRuntimes\Executor\Directory;
use OpenRuntimes\Executor\Runner\Repository\Runtimes;
use Swoole\Timer;
use Throwable;
use Utopia\Console;
use Utopia\Orchestration\Container;
use Utopia\Orchestration\Orchestration;
use Utopia\System\System;

use function Swoole\Coroutine\batch;

/**
 * Handles cleanup of inactive and orphaned runtimes and their temp directories.
 */
class Maintenance
{
    private int|false $timerId = false;

    public function __construct(
        private readonly Orchestration $orchestration,
        private readonly Runtimes $runtimes
    ) {
    }

    /**
     * Starts the maintenance loop. No-op if already running.
     */
    public function start(int $intervalSeconds, int $inactiveSeconds): void
    {
        if ($this->timerId !== false) {
            return;
        }

        $intervalMs = $intervalSeconds * 1000;
        $this->timerId = Timer::tick($intervalMs, fn () => $this->tick($inactiveSeconds));
        Console::info(sprintf('[Maintenance] Started task on interval %d seconds.', $intervalSeconds));
    }

    /**
     * Removes runtime containers this executor no longer tracks, such as those
     * left running by a previous executor process. Their temp directories get
     * cleaned up, so a restart would leave them crash looping without code.
     */
    public function removeOrphans(): void
    {
        $containers = $this->orchestration->list(['label' => 'openruntimes-executor=' . System::getHostname()]);
        $orphans = array_filter(
            $containers,
            fn (Container $container): bool => !$this->runtimes->exists($container->getName())
        );

        $jobs = array_map(
            fn (Container $orphan): \Closure => function () use ($orphan): bool {
                try {
                    return $this->orchestration->remove($orphan->getId(), force: true);
                } catch (Throwable $throwable) {
                    Console::error(sprintf('[Maintenance] Failed to remove orphan %s: %s', $orphan->getName(), $throwable->getMessage()));

                    return false;
                }
            },
            $orphans
        );
        $removed = \count(array_filter(batch($jobs)));

        Console::info(sprintf('[Maintenance] Removed %d/', $removed) . \count($orphans) . ' orphaned runtimes.');
    }

    /**
     * Stops the maintenance loop. No-op if already stopped.
     */
    public function stop(): void
    {
        if ($this->timerId === false) {
            return;
        }

        Timer::clear($this->timerId);
        $this->timerId = false;
        Console::info("[Maintenance] Stopped task.");
    }

    /**
     * Removes runtimes inactive beyond the threshold and cleans up temporary files.
     */
    private function tick(int $inactiveSeconds): void
    {
        Console::info(sprintf('[Maintenance] Running task with threshold %d seconds.', $inactiveSeconds));

        $threshold = \time() - $inactiveSeconds;
        $candidates = array_filter(
            $this->runtimes->list(),
            // A runtime that is still being created is never idle, no matter how long
            // its build runs. Its "updated" timestamp is only refreshed once creation
            // finishes, so reaping it here would kill the in-flight build container.
            fn (\OpenRuntimes\Executor\Runner\Runtime $runtime): bool => $runtime->initialised === 1 && $runtime->updated < $threshold
        );

        // Remove from in-memory state before removing the container.
        // Ensures availability, otherwise we would route requests to terminating runtimes.
        $keys = array_keys($candidates);
        foreach ($keys as $key) {
            $this->runtimes->remove($key);
        }

        // Then, remove forcefully terminate the associated running container.
        // A removal can fail if the container is already gone. Swallow it, an
        // uncaught exception in this coroutine would take the whole executor down.
        $jobs = array_map(
            fn (\OpenRuntimes\Executor\Runner\Runtime $candidate): \Closure => function () use ($candidate): bool {
                try {
                    return $this->orchestration->remove($candidate->name, force: true);
                } catch (Throwable $throwable) {
                    Console::error(sprintf('[Maintenance] Failed to remove %s: %s', $candidate->name, $throwable->getMessage()));

                    return false;
                }
            },
            $candidates
        );
        $results = batch($jobs);
        $removed = \count(array_filter($results));

        Console::info(sprintf('[Maintenance] Removed %d/', $removed) . \count($candidates) . " inactive runtimes.");

        $this->cleanupTmp();
    }

    private function cleanupTmp(): void
    {
        try {
            $containers = $this->orchestration->list(['label' => 'openruntimes-executor=' . System::getHostname()]);
        } catch (Throwable $throwable) {
            Console::error(sprintf('[Maintenance] Skipped temp cleanup, failed to list containers: %s', $throwable->getMessage()));

            return;
        }

        $live = array_flip(array_map(
            fn (Container $container): string => $container->getName(),
            $containers
        ));

        $tmpPath = DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR;
        $prefix = $tmpPath . System::getHostname() . '-';

        foreach (\glob($prefix . '*') ?: [] as $entry) {
            $runtimeName = substr($entry, \strlen($tmpPath));
            if ($this->runtimes->exists($runtimeName) || isset($live[$runtimeName])) {
                continue;
            }

            if (Directory::delete($entry)) {
                Console::info(sprintf('[Maintenance] Removed %s.', $entry));
            }
        }
    }
}
