<?php

declare(strict_types=1);

namespace OpenRuntimes\Executor;

final class Directory
{
    /**
     * Deletes a path without following symbolic links: links are unlinked, never traversed.
     */
    public static function delete(string $path): bool
    {
        $path = \rtrim($path, '/');
        if ($path === '') {
            $path = '/';
        }

        if (\is_link($path)) {
            return \unlink($path);
        }

        if (!\file_exists($path)) {
            return false;
        }

        if (!\is_dir($path)) {
            return \unlink($path);
        }

        $entries = \scandir($path);
        if ($entries === false) {
            return false;
        }

        $deleted = true;
        foreach ($entries as $entry) {
            if ($entry === '.') {
                continue;
            }

            if ($entry === '..') {
                continue;
            }

            if (!self::delete($path . '/' . $entry)) {
                $deleted = false;
            }
        }

        if (!$deleted) {
            return false;
        }

        return \rmdir($path);
    }
}
