<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Console\Concerns;

/**
 * Reads console arguments and options as plain strings.
 *
 * `Command::argument()` / `option()` are typed `array|bool|string|null`;
 * every scalar argument of this package's commands is a string, so a
 * non-string value (an array option, a flag) reads as the empty string.
 *
 * @internal
 */
trait ReadsStringInput
{
    private function stringArgument(string $key): string
    {
        $value = $this->argument($key);

        return is_string($value) ? $value : '';
    }

    private function stringOption(string $key): string
    {
        $value = $this->option($key);

        return is_string($value) ? $value : '';
    }
}
