<?php

namespace App\Tests\Unit;

use App\Update\UpdateScriptOutput;
use PHPUnit\Framework\TestCase;

class UpdateScriptOutputTest extends TestCase
{
    public function testBlankLinesAreDropped(): void
    {
        self::assertNull(UpdateScriptOutput::parseLine(''));
        self::assertNull(UpdateScriptOutput::parseLine("  \t"));
    }

    public function testAProgressLineBecomesAProgressEvent(): void
    {
        self::assertSame(
            ['type' => 'progress', 'progress' => 60, 'step' => 'composer', 'message' => 'Installing PHP dependencies.'],
            UpdateScriptOutput::parseLine('__BK_PROGRESS__|60|composer|Installing PHP dependencies.'),
        );
    }

    public function testProgressIsKeptBetweenZeroAndOneHundredAndTheMessageMayContainBars(): void
    {
        $event = UpdateScriptOutput::parseLine('__BK_PROGRESS__|250|cache|a|b');

        self::assertSame(100, $event['progress']);
        self::assertSame('a|b', $event['message']);
    }

    public function testAMalformedProgressLineIsPlainOutput(): void
    {
        self::assertSame(
            ['type' => 'output', 'channel' => 'stdout', 'message' => '__BK_PROGRESS__|soon|composer|x'],
            UpdateScriptOutput::parseLine('__BK_PROGRESS__|soon|composer|x'),
        );
    }

    public function testAPreflightStopIsReportedAsUnchanged(): void
    {
        self::assertSame(
            [
                'type' => 'result',
                'outcome' => UpdateScriptOutput::UNCHANGED,
                'step' => 'preflight',
                'flags' => [],
                'detail' => 'This server cannot run 1.2.0. PHP extension "gd" is not loaded.',
            ],
            UpdateScriptOutput::parseLine('__BK_RESULT__|unchanged|preflight||This server cannot run 1.2.0. PHP extension "gd" is not loaded.'),
        );
    }

    public function testARollbackCarriesTheFailedStepAndWhatWasNotReverted(): void
    {
        $event = UpdateScriptOutput::parseLine('__BK_RESULT__|rolled_back|migrate|migrations,uploads|Version1 | Version2', true);

        self::assertSame('result', $event['type']);
        self::assertSame(UpdateScriptOutput::ROLLED_BACK, $event['outcome']);
        self::assertSame('migrate', $event['step']);
        self::assertSame(['migrations', 'uploads'], $event['flags']);
        self::assertSame('Version1 | Version2', $event['detail']);
    }

    public function testUnknownFlagsAndOddStepNamesAreDropped(): void
    {
        $event = UpdateScriptOutput::parseLine('__BK_RESULT__|rollback_failed|<b>x</b>|uploads,rm -rf|left over');

        self::assertSame(UpdateScriptOutput::ROLLBACK_FAILED, $event['outcome']);
        self::assertSame('', $event['step']);
        self::assertSame(['uploads'], $event['flags']);
    }

    public function testAnUnknownOutcomeIsPlainOutput(): void
    {
        $line = '__BK_RESULT__|exploded|cache||boom';

        self::assertSame(['type' => 'output', 'channel' => 'stdout', 'message' => $line], UpdateScriptOutput::parseLine($line));
    }

    public function testOtherLinesKeepTheirChannel(): void
    {
        self::assertSame(
            ['type' => 'output', 'channel' => 'stderr', 'message' => 'Missing command: node'],
            UpdateScriptOutput::parseLine('Missing command: node', true),
        );
        self::assertSame('stdout', UpdateScriptOutput::parseLine('Done.')['channel']);
    }
}
