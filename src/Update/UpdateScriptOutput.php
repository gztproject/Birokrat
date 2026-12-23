<?php

namespace App\Update;

/**
 * Reads the lines Update.sh prints when it runs unattended.
 *
 * Besides plain output the script prints two kinds of marked lines:
 * "__BK_PROGRESS__|percent|step|message" while it works, and one
 * "__BK_RESULT__|outcome|step|flags|message" when it stops without having
 * installed the release.
 */
final class UpdateScriptOutput
{
    public const PROGRESS_PREFIX = '__BK_PROGRESS__|';
    public const RESULT_PREFIX = '__BK_RESULT__|';

    /** Stopped before the checkout: the installed release was not touched. */
    public const UNCHANGED = 'unchanged';
    /** A step failed and the previous release was restored. */
    public const ROLLED_BACK = 'rolled_back';
    /** A step failed and the previous release could not be fully restored. */
    public const ROLLBACK_FAILED = 'rollback_failed';

    private const OUTCOMES = [self::UNCHANGED, self::ROLLED_BACK, self::ROLLBACK_FAILED];

    /** What a rollback leaves as it is: migrations that ran, uploads that moved. */
    private const FLAGS = ['migrations', 'uploads'];

    /**
     * The event for one line of output, or null for a blank line.
     *
     * @return array{type: 'progress', progress: int, step: string, message: string}
     *     |array{type: 'result', outcome: string, step: string, flags: list<string>, detail: string}
     *     |array{type: 'output', channel: 'stdout'|'stderr', message: string}
     *     |null
     */
    public static function parseLine(string $line, bool $stderr = false): ?array
    {
        if ('' === trim($line)) {
            return null;
        }

        if (str_starts_with($line, self::PROGRESS_PREFIX)) {
            $parts = explode('|', $line, 4);
            if (4 === count($parts) && is_numeric($parts[1])) {
                return [
                    'type' => 'progress',
                    'progress' => max(0, min(100, (int) $parts[1])),
                    'step' => $parts[2],
                    'message' => $parts[3],
                ];
            }
        }

        if (str_starts_with($line, self::RESULT_PREFIX)) {
            $parts = explode('|', $line, 5);
            if (5 === count($parts) && in_array($parts[1], self::OUTCOMES, true)) {
                return [
                    'type' => 'result',
                    'outcome' => $parts[1],
                    'step' => 1 === preg_match('/^[a-z]{1,32}$/', $parts[2]) ? $parts[2] : '',
                    'flags' => array_values(array_intersect(self::FLAGS, explode(',', $parts[3]))),
                    'detail' => trim($parts[4]),
                ];
            }
        }

        return [
            'type' => 'output',
            'channel' => $stderr ? 'stderr' : 'stdout',
            'message' => $line,
        ];
    }
}
