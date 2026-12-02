<?php

declare(strict_types=1);

namespace OpenRuntimes\Executor;

/**
 * A directory tree that a runtime or build container can write: its temp folder holding the
 * source, builds, cache, logs and logging mounts.
 *
 * The container controls what sits inside, so every entry is untrusted. A symlink in the tree
 * is removed as a link and never followed, so deleting the tree cannot reach outside it.
 */
final class Directory
{
    private const int TYPE_MASK = 0170000;

    private const int TYPE_DIRECTORY = 0040000;

    /**
     * Remove $path and everything under it. False when $path does not exist or any entry could
     * not be removed.
     */
    public static function delete(string $path): bool
    {
        // A trailing slash makes lstat resolve a symlink to its target directory.
        $path = \rtrim($path, '/');
        if ($path === '') {
            $path = '/';
        }

        $entry = @\lstat($path);
        if ($entry === false) {
            return false;
        }

        if (($entry['mode'] & self::TYPE_MASK) !== self::TYPE_DIRECTORY) {
            return @\unlink($path);
        }

        $children = @\scandir($path);
        if ($children === false) {
            return false;
        }

        $deleted = true;
        foreach ($children as $child) {
            if ($child === '.' || $child === '..') {
                continue;
            }

            if (!self::delete($path . '/' . $child)) {
                $deleted = false;
            }
        }

        return @\rmdir($path) && $deleted;
    }
}
