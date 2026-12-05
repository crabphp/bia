<?php

declare(strict_types=1);

namespace Bia\Tests;

use Bia\Cli\Setup;
use Bia\Config\Config;
use PHPUnit\Framework\TestCase;

final class SetupTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/bia-setup-' . bin2hex(random_bytes(4));
        putenv("BIA_HOME={$this->home}");
    }

    protected function tearDown(): void
    {
        putenv('BIA_HOME');
    }

    public function testAProviderKeyAndModelAreKeptAndChecked(): void
    {
        $checked = [];
        [$status, $said] = $this->answer("3\nsk-or-key\n\n", static function (Config $config) use (&$checked): array {
            $checked[] = [$config->modelLabel(), $config->get('model.api_key'), $config->get('model.base_url')];
            return ['ok' => true, 'text' => $config->modelLabel() . ' · answered in 1.0 s', 'fix' => ''];
        });

        self::assertSame(0, $status);
        self::assertSame([['openrouter/openai/gpt-5', 'sk-or-key', 'https://openrouter.ai/api/v1']], $checked);
        self::assertStringContainsString('✓ openrouter/openai/gpt-5 · answered in 1.0 s', $said);
        self::assertStringNotContainsString('sk-or-key', $said, 'The key is not shown back.');
        self::assertSame(0600, fileperms(Config::globalPath()) & 0777);
    }

    public function testAModelThatDoesNotAnswerIsAskedAgain(): void
    {
        $tries = 0;
        [$status, $said] = $this->answer("1\nwrong\n\ny\n2\nright\nclaude-sonnet-4-5\n", static function (Config $config) use (&$tries): array {
            $tries++;
            return $config->get('model.api_key') === 'right'
                ? ['ok' => true, 'text' => 'answered', 'fix' => '']
                : ['ok' => false, 'text' => '401', 'fix' => 'check the API key'];
        });

        self::assertSame(0, $status);
        self::assertSame(2, $tries);
        self::assertStringContainsString('✗ 401 · check the API key', $said);
        self::assertSame('anthropic/claude-sonnet-4-5', Config::load()->modelLabel());
    }

    public function testALocalServerThatNeedsNoKeyGetsOne(): void
    {
        [$status] = $this->answer("4\nhttp://localhost:11434/v1\n\nllama3\n", static fn (Config $config): array => ['ok' => (string) $config->get('model.api_key') !== '', 'text' => 'answered', 'fix' => '']);

        self::assertSame(0, $status, 'Enter for no key is a key Bia can send, not a dead end.');
        self::assertSame('custom/llama3', Config::load()->modelLabel());
        self::assertSame('none', Config::load()->get('model.api_key'));
    }

    public function testAModelThatAnswersIsKept(): void
    {
        mkdir($this->home, 0700, true);
        file_put_contents($this->home . '/config.php', "<?php return ['model' => ['name' => 'openai/gpt-5', 'api_key' => 'k']];\n");
        [$status, $said] = $this->answer("\n", static fn (Config $config): array => ['ok' => true, 'text' => 'openai/gpt-5 · answered in 0.9 s', 'fix' => '']);

        self::assertSame(0, $status);
        self::assertStringContainsString('✓ openai/gpt-5 · answered in 0.9 s', $said);
        self::assertStringNotContainsString('Which provider', $said);
    }

    /**
     * @return array{int, string}
     */
    private function answer(string $typed, \Closure $check): array
    {
        $in = fopen('php://memory', 'w+');
        fwrite($in, $typed);
        rewind($in);
        $out = fopen('php://memory', 'w+');
        $status = (new Setup($check, $in, $out))->run();
        rewind($out);
        return [$status, (string) stream_get_contents($out)];
    }
}
