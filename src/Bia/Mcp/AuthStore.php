<?php

declare(strict_types=1);

namespace Bia\Mcp;

/**
 * What OAuth leaves to keep, per server: the client Bia registered as and
 * the tokens it was given. One file, readable by the user alone; a server
 * is known by its name and its URL, so tokens never go to another one.
 */
final readonly class AuthStore
{
    public function __construct(private string $path) {}

    public static function key(Server $server): string
    {
        return $server->name . ' ' . $server->url;
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $key): array
    {
        $entry = $this->load()[$key] ?? [];
        return is_array($entry) ? $entry : [];
    }

    /**
     * @param array<string, mixed> $entry
     */
    public function put(string $key, array $entry): void
    {
        $this->mutate(static function (array $all) use ($key, $entry): array {
            $all[$key] = $entry;
            return $all;
        });
    }

    public function forget(string $key): void
    {
        $this->mutate(static function (array $all) use ($key): array {
            unset($all[$key]);
            return $all;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function load(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $handle = @fopen($this->path, 'rb');
        if ($handle === false) {
            return [];
        }
        try {
            flock($handle, LOCK_SH);
            $raw = stream_get_contents($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) ? $data : [];
    }

    /**
     * @param \Closure(array<string, mixed>): array<string, mixed> $change
     */
    private function mutate(\Closure $change): void
    {
        if (!is_dir(dirname($this->path))) {
            @mkdir(dirname($this->path), 0700, true);
        }
        $previous = umask(0077);
        try {
            $handle = fopen($this->path, 'c+b');
        } finally {
            umask($previous);
        }
        if ($handle === false) {
            throw new \RuntimeException("Could not open {$this->path}.");
        }
        try {
            @chmod($this->path, 0600);
            flock($handle, LOCK_EX);
            rewind($handle);
            $raw = stream_get_contents($handle);
            $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            $all = $change(is_array($data) ? $data : []);
            $encoded = json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if (!is_string($encoded)) {
                throw new \RuntimeException('Could not encode OAuth auth store.');
            }
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, $encoded);
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
