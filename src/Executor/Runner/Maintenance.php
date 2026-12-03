<?php

namespace OpenRuntimes\Executor\Runner;

use OpenRuntimes\Executor\Directory;
use OpenRuntimes\Executor\Runner\Repository\Runtimes;
use Swoole\Timer;
use Throwable;
use Utopia\Console;
use Utopia\Orchestration\Orchestration;
use Utopia\System\System;

use function Swoole\Coroutine\batch;

/**
 * Handles periodic cleanup of inactive runtimes and orphaned temp directories.
 */
class Maintenance
{
    private int|false $timerId = false;

    public function __construct(
        private readonly Orchestration $orchestration,
        private readonly Runtimes $runtimes,
        private readonly string $temporary = Workspace::ROOT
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
     * Stops the maintenance loop. No-op if already stopped.
     */
    public function stop(): void
    {
        if ($this->timerId === false) {
            return;
        }

        Timer::clear($this->timerId);
        $this->timerId = false;
        Console::info('[Maintenance] Stopped task.');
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
            fn (Runtime $runtime): bool => $runtime->initialised === 1 && $runtime->updated < $threshold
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
            fn (Runtime $candidate): \Closure => function () use ($candidate): bool {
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

        Console::info(sprintf('[Maintenance] Removed %d/', $removed) . \count($candidates) . ' inactive runtimes.');

        $this->cleanupTmp();
    }

    private function cleanupTmp(): void
    {
        try {
            $containers = $this->orchestration->list(['label' => 'openruntimes-executor=' . System::getHostname()]);
        } catch (Throwable $throwable) {
            Console::error('[Maintenance] Skipped temp cleanup, failed to list containers: ' . $throwable->getMessage());
            return;
        }

        $live = [];
        foreach ($containers as $container) {
            $live[$container->getName()] = true;
        }

        foreach (\glob(Workspace::path(System::getHostname() . '-*', $this->temporary)) ?: [] as $entry) {
            $runtimeName = \basename($entry);
            if (isset($live[$runtimeName])) {
                continue;
            }

            if ($this->runtimes->exists($runtimeName)) {
                continue;
            }

            if (!Directory::delete($entry)) {
                Console::warning(\sprintf('[Maintenance] Failed to remove %s.', $entry));
                continue;
            }

            Console::info(\sprintf('[Maintenance] Removed %s.', $entry));
        }
    }
}
