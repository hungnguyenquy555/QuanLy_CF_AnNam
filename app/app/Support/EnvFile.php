<?php

namespace App\Support;

use RuntimeException;

/**
 * Changes single values in the server's .env file and leaves every other line as it is.
 */
class EnvFile
{
    /**
     * @param  array<string, string>  $values
     */
    public static function set(array $values): void
    {
        $path = app()->environmentFilePath();
        $content = is_file($path) && is_writable($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw new RuntimeException('Không ghi được tệp '.$path.'.');
        }
        foreach ($values as $key => $value) {
            $line = $key.'='.self::quoted($value);
            $pattern = '/^'.preg_quote($key, '/').'=[^\r\n]*/m';
            $content = preg_match($pattern, $content) === 1
                ? preg_replace_callback($pattern, fn (): string => $line, $content)
                : rtrim($content).PHP_EOL.$line.PHP_EOL;
        }
        if (file_put_contents($path, $content, LOCK_EX) === false) {
            throw new RuntimeException('Không ghi được tệp '.$path.'.');
        }
    }

    private static function quoted(string $value): string
    {
        return match (true) {
            preg_match('/^[\w:\/+=.@-]*$/', $value) === 1 => $value,
            ! str_contains($value, "'") => "'".$value."'",
            default => '"'.addcslashes($value, '"\\$').'"',
        };
    }
}
