<?php

declare(strict_types=1);

namespace OpenRuntimes\Executor\Runner;

final class Workspace
{
    public const string ROOT = '/tmp';

    public static function path(string $runtimeName, string $root = self::ROOT): string
    {
        return $root . '/' . $runtimeName;
    }
}
