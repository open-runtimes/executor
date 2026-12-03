<?php

declare(strict_types=1);

namespace OpenRuntimes\Executor;

/**
 * Entries are never followed, and nothing may write to the tree while it is deleted (the owning container must be gone).
 */
final class Directory
{
    private const int MODE_TYPE_MASK = 0o170000;

    private const int MODE_DIRECTORY = 0o040000;

    public static function delete(string $path): bool
    {
        // A trailing slash makes lstat resolve a symlink to its target directory.
        $path = \rtrim($path, '/');
        if ($path === '' || \array_intersect(\explode('/', $path), ['.', '..']) !== []) {
            return false;
        }

        $entry = @\lstat($path);
        if ($entry === false) {
            return false;
        }

        if (($entry['mode'] & self::MODE_TYPE_MASK) !== self::MODE_DIRECTORY) {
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
