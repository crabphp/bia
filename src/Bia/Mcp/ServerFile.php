<?php

declare(strict_types=1);

namespace Bia\Mcp;

/**
 * One editable MCP file. All its servers share the same snapshot so a second
 * change sees the first. Never write back expanded environment variables.
 */
final class ServerFile
{
    public function __construct(
        public readonly string $path,
        public readonly bool $project,
        private string $json,
    ) {}

    /** Returns the server to start when enabling it. */
    public function change(string $name, string $action): ?Server
    {
        $data = json_decode($this->json, flags: JSON_THROW_ON_ERROR);
        $entry = $data->mcpServers->{$name} ?? null;
        if (!$entry instanceof \stdClass) {
            throw new \RuntimeException("No MCP server {$name} in {$this->path}");
        }
        switch ($action) {
            case 'remove':
                unset($data->mcpServers->{$name});
                break;
            case 'disable':
                $entry->disabled = true;
                break;
            case 'enable':
                unset($entry->disabled);
                break;
            default:
                throw new \InvalidArgumentException("Unknown MCP action {$action}");
        }
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        $server = null;
        if ($action === 'enable') {
            $parsed = Server::parse($json, $this->path, $this->project, getenv(), $this);
            $server = array_column($parsed['servers'], null, 'name')[$name] ?? throw new \RuntimeException("Check {$name} in {$this->path} · invalid server configuration");
        }
        $this->save($json);
        return $server;
    }

    private function save(string $json): void
    {
        $path = $this->path;
        if (is_link($path)) {
            throw new \RuntimeException("Edit the symlink target of {$path} directly, then run /reload");
        }
        $file = @fopen($path, 'rb');
        if (!$file) {
            throw new \RuntimeException("Cannot read {$path} · run /reload");
        }
        $temporary = $path . '.' . bin2hex(random_bytes(8));
        try {
            if (!flock($file, LOCK_EX | LOCK_NB) || @file_get_contents($path) !== $this->json) {
                throw new \RuntimeException("Cannot edit {$path} · busy or changed · run /reload");
            }
            $mask = umask(0077);
            try {
                $written = @file_put_contents($temporary, $json);
            } finally {
                umask($mask);
            }
            $mode = $this->project ? (fstat($file)['mode'] & 0777) : 0600;
            if ($written !== strlen($json) || !@chmod($temporary, $mode) || !@rename($temporary, $path)) {
                throw new \RuntimeException("Cannot write {$path}");
            }
            $this->json = $json;
        } finally {
            @unlink($temporary);
            fclose($file);
        }
    }
}
