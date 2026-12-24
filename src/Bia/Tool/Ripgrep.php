<?php

declare(strict_types=1);

namespace Bia\Tool;

/**
 * Reads how ripgrep ended. It exits with 2 when anything went wrong, a
 * folder it may not read among a thousand it did as much as a pattern it
 * cannot parse: only what it says on standard error tells them apart.
 */
final class Ripgrep
{
    /** Paths named in a note, at most. */
    private const NAMED = 3;

    /**
     * The paths it could not read, when that is all that went wrong; null
     * when it failed for another reason.
     *
     * @return list<string>|null
     */
    public static function unread(?int $exitCode, string $errors): ?array
    {
        if ($exitCode === 0 || $exitCode === 1) {
            return [];
        }
        if ($exitCode !== 2) {
            return null;
        }
        $paths = [];
        foreach (explode("\n", trim($errors)) as $line) {
            // "rg: ./data: Permission denied (os error 13)"
            if (preg_match('/^rg: (.+): [^:]+ \(os error \d+\)$/', $line, $match) !== 1) {
                return null;
            }
            $paths[] = $match[1];
        }
        return $paths;
    }

    /**
     * Says what was left out, on a line of its own; nothing when nothing was.
     *
     * @param list<string> $paths
     */
    public static function note(array $paths): string
    {
        if ($paths === []) {
            return '';
        }
        $more = count($paths) - self::NAMED;
        return "\n[left out, as " . (count($paths) === 1 ? 'it' : 'they') . ' could not be read: '
            . implode(', ', array_slice($paths, 0, self::NAMED)) . ($more > 0 ? " and {$more} more" : '') . ']';
    }
}
