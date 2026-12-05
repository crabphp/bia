<?php

declare(strict_types=1);

namespace Bia\Cli;

use Bia\Config\Config;
use Bia\Config\ConfigFile;
use Bia\Tui\Style;
use Bia\Tui\Terminal;

/**
 * `bia setup`: the model Bia talks to, chosen in a few questions, for
 * someone who has never opened its config: a provider, its key and a
 * model, written into ~/.bia/config.php, then asked for one word to see
 * it answers. A model that already answers is kept unless asked otherwise.
 */
final class Setup
{
    /**
     * The providers offered: Bia's own, and OpenRouter, which reaches most
     * models with one key; any other OpenAI-compatible server by its address.
     */
    private const PROVIDERS = [
        'openai' => ['label' => 'OpenAI', 'model' => 'gpt-5', 'keys' => 'https://platform.openai.com/api-keys'],
        'anthropic' => ['label' => 'Anthropic', 'model' => 'claude-sonnet-4-5', 'keys' => 'https://console.anthropic.com/settings/keys'],
        'openrouter' => ['label' => 'OpenRouter', 'model' => 'openai/gpt-5', 'keys' => 'https://openrouter.ai/keys', 'base_url' => 'https://openrouter.ai/api/v1'],
        'custom' => ['label' => 'Another OpenAI-compatible server', 'model' => '', 'keys' => '', 'base_url' => ''],
    ];

    /**
     * @param \Closure(Config): array{ok: bool, text: string, fix: string} $check Asks a config's model for one word.
     * @param resource $in
     * @param resource $out
     */
    public function __construct(
        private readonly \Closure $check,
        private readonly mixed $in = STDIN,
        private readonly mixed $out = STDOUT,
    ) {}

    public function run(): int
    {
        $this->say(Style::accent('Bia setup') . ' · the AI model Bia talks to');
        $config = Config::load();
        if ((string) ($config->get('model.api_key') ?? '') !== '' || self::local((string) $config->get('model.base_url'))) {
            $result = ($this->check)($config);
            if ($result['ok']) {
                $this->say(Style::ok('✓') . " {$result['text']}");
                if (!$this->yes('Keep it?', true)) {
                    return $this->choose();
                }
                return 0;
            }
            $this->say(Style::error('✗') . " {$result['text']}" . ($result['fix'] !== '' ? Style::dim(" · {$result['fix']}") : ''));
        }
        return $this->choose();
    }

    private function choose(): int
    {
        while (true) {
            $this->say('');
            $names = array_keys(self::PROVIDERS);
            foreach ($names as $index => $name) {
                $this->say('  ' . ($index + 1) . ') ' . self::PROVIDERS[$name]['label']);
            }
            $picked = $this->ask('Which provider? [1] ');
            if ($picked === null) {
                return 1;
            }
            $name = $names[((int) ($picked === '' ? '1' : $picked)) - 1] ?? null;
            if ($name === null) {
                continue;
            }
            $provider = self::PROVIDERS[$name];
            $settings = [];
            if ($name === 'custom') {
                $url = $this->ask('Its API address, as https://llm.example.com/v1: ');
                if ($url === null) {
                    return 1;
                }
                if (filter_var(trim($url), FILTER_VALIDATE_URL) === false) {
                    $this->say(Style::error('✗') . ' That is not an address.');
                    continue;
                }
                $settings['base_url'] = rtrim(trim($url), '/');
            } elseif (isset($provider['base_url'])) {
                $settings['base_url'] = $provider['base_url'];
            }
            if ($provider['keys'] !== '') {
                $this->say(Style::dim("Your keys: {$provider['keys']}"));
            }
            $key = $this->secret('API key' . ($name === 'custom' ? ' (Enter if it needs none)' : '') . ': ');
            if ($key === null) {
                return 1;
            }
            if ($key === '' && $name !== 'custom') {
                $this->say(Style::error('✗') . ' A key is needed.');
                continue;
            }
            // A local server that needs no key still gets one: Bia sends a key with every request.
            $settings['api_key'] = $key !== '' ? $key : 'none';
            $model = $this->ask('Model' . ($provider['model'] !== '' ? " [{$provider['model']}]" : '') . ': ');
            if ($model === null) {
                return 1;
            }
            $model = trim($model) !== '' ? trim($model) : $provider['model'];
            if ($model === '') {
                continue;
            }
            $this->keep($name, $settings, $model);
            $result = ($this->check)(Config::load());
            if ($result['ok']) {
                $this->say(Style::ok('✓') . " {$result['text']}");
                $this->say(Style::dim('Kept in ' . Config::globalPath()));
                return 0;
            }
            $this->say(Style::error('✗') . " {$result['text']}" . ($result['fix'] !== '' ? Style::dim(" · {$result['fix']}") : ''));
            if (!$this->yes('Try again?', true)) {
                return 1;
            }
        }
    }

    /**
     * Writes the provider's settings and the model into the user's config,
     * made from the template when there is none, the rest as it was.
     *
     * @param array<string, string> $settings
     */
    private function keep(string $provider, array $settings, string $model): void
    {
        $path = Config::globalPath();
        if (!is_file($path) || trim((string) file_get_contents($path)) === '') {
            $directory = dirname($path);
            if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new \RuntimeException("Cannot create {$directory}.");
            }
            $previous = umask(0077);
            try {
                file_put_contents($path, Config::template());
            } finally {
                umask($previous);
            }
        }
        $file = new ConfigFile($path);
        foreach ($settings as $key => $value) {
            $file->set(['providers', $provider, $key], $value);
        }
        $file->set(['model', 'name'], "{$provider}/{$model}");
    }

    private function ask(string $label): ?string
    {
        fwrite($this->out, $label);
        $line = fgets($this->in);
        return $line === false ? null : trim($line);
    }

    /** A line typed without being shown, as a key. */
    private function secret(string $label): ?string
    {
        if (!function_exists('stream_isatty') || !@stream_isatty($this->in)) {
            return $this->ask($label);
        }
        $line = Terminal::unechoed(fn (): ?string => $this->ask($label));
        fwrite($this->out, PHP_EOL);
        return $line;
    }

    private function yes(string $question, bool $default): bool
    {
        $answer = strtolower((string) $this->ask($question . ($default ? ' [Y/n] ' : ' [y/N] ')));
        return $answer === '' ? $default : str_starts_with($answer, 'y');
    }

    private function say(string $line): void
    {
        fwrite($this->out, $line . PHP_EOL);
    }

    private static function local(string $url): bool
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }
}
