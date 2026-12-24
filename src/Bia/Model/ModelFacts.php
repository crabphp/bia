<?php

declare(strict_types=1);

namespace Bia\Model;

use Bia\Tool\AtomicFile;
use Crab\Contracts\HttpClient\Client;
use Crab\Engine\Async\Cancellation;
use Crab\Engine\Async\CancelledException;
use Crab\Engine\Async\Task;
use Crab\Engine\EventLoop;

/**
 * What a server says of its models, asked with `GET /models/<name>`: the
 * tokens one takes in and gives at most. Kept in a small file for a day,
 * with what the model was found to refuse, so no conversation learns it
 * again. A server that does not say leaves the configuration's values.
 */
final class ModelFacts
{
    private const EVERY = 86_400;

    /** @var array<string, array{at: int, window?: int, output?: int, refuses?: array<string, mixed>}>|null */
    private ?array $kept = null;
    /** @var array<string, true> Asked by this process, whatever came of it. */
    private array $asked = [];

    /**
     * @param (\Closure(): int)|null $clock
     */
    public function __construct(
        private readonly Client $http,
        private readonly string $file,
        private readonly float $timeout = 5.0,
        private readonly ?\Closure $clock = null,
    ) {}

    /**
     * What is known now, without asking.
     *
     * @return array{window?: int, output?: int, refuses?: array<string, mixed>}
     */
    public function of(string $baseUrl, string $model): array
    {
        return array_diff_key($this->all()[self::key($baseUrl, $model)] ?? [], ['at' => 0]);
    }

    /**
     * What is known, asked for first when nothing is; what is a day old is
     * given as it is and asked for again beside the request it is for.
     *
     * @param array<string, string> $headers
     * @return array{window?: int, output?: int, refuses?: array<string, mixed>}
     */
    public function get(string $baseUrl, string $model, array $headers, ?Cancellation $cancellation = null): array
    {
        $key = self::key($baseUrl, $model);
        $kept = $this->all()[$key] ?? null;
        if (!isset($this->asked[$key]) && ($kept === null || $this->now() - $kept['at'] >= self::EVERY)) {
            $this->asked[$key] = true;
            if ($kept === null) {
                $this->ask($baseUrl, $model, $headers, $cancellation);
            } else {
                Task::spawn(EventLoop::current(), fn () => $this->ask($baseUrl, $model, $headers, null));
            }
        }
        return $this->of($baseUrl, $model);
    }

    /**
     * Keeps what the model was found to refuse.
     *
     * @param array<string, mixed> $refuses
     */
    public function learn(string $baseUrl, string $model, array $refuses): void
    {
        $this->keep(self::key($baseUrl, $model), ['refuses' => $refuses]);
    }

    /**
     * @param array<string, string> $headers
     */
    private function ask(string $baseUrl, string $model, array $headers, ?Cancellation $cancellation): void
    {
        $facts = [];
        try {
            $response = $this->http->timeout($this->timeout)->request('GET', rtrim($baseUrl, '/') . '/models/' . rawurlencode($model), headers: $headers, cancellation: $cancellation, maxBytes: 1_048_576);
            $data = $response->ok() ? $response->json() : null;
            foreach (['window' => 'max_input_tokens', 'output' => 'max_tokens'] as $name => $field) {
                if (is_int($data[$field] ?? null) && $data[$field] > 0) {
                    $facts[$name] = $data[$field];
                }
            }
        } catch (CancelledException $cancelled) {
            unset($this->asked[self::key($baseUrl, $model)]);
            throw $cancelled;
        } catch (\Throwable) {
            return; // not told, or not reached: asked again by the next Bia
        }
        // Asked afresh, what it refused is tried again too: a model or a server may have learned it.
        $this->keep(self::key($baseUrl, $model), ['at' => $this->now(), 'refuses' => []] + $facts);
    }

    /**
     * @param array<string, mixed> $facts
     */
    private function keep(string $key, array $facts): void
    {
        $this->kept = null; // another Bia may have kept some since
        $all = $this->all();
        $all[$key] = $facts + ($all[$key] ?? ['at' => $this->now()]);
        $this->kept = $all;
        try {
            AtomicFile::write($this->file, json_encode($all, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        } catch (\Throwable) {
            // Known to this process alone, then.
        }
    }

    /**
     * @return array<string, array{at: int, window?: int, output?: int, refuses?: array<string, mixed>}>
     */
    private function all(): array
    {
        if ($this->kept === null) {
            $data = is_file($this->file) ? json_decode((string) @file_get_contents($this->file), true) : null;
            $this->kept = array_filter(is_array($data) ? $data : [], static fn (mixed $facts): bool => is_array($facts) && is_int($facts['at'] ?? null));
        }
        return $this->kept;
    }

    private static function key(string $baseUrl, string $model): string
    {
        return rtrim($baseUrl, '/') . ' ' . $model;
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
