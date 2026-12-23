<?php

namespace App\Tests\Unit;

use App\Update\PlatformRequirements;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PlatformRequirementsTest extends TestCase
{
    private const MANIFEST = [
        'require' => ['php' => '^8.5', 'ext-ctype' => '*', 'ext-gd' => '*'],
        'config' => ['platform' => ['php' => '8.5.12']],
    ];

    private const LOCK = [
        'packages' => [
            ['name' => 'phpoffice/phpspreadsheet', 'require' => ['php' => '>=8.1.0 <8.6.0', 'ext-gd' => '*', 'ext-mbstring' => '*', 'ext-zip' => '*']],
            ['name' => 'symfony/console', 'require' => ['php' => '>=8.4']],
            ['name' => 'symfony/polyfill-mbstring', 'require' => ['php' => '>=7.2'], 'provide' => ['ext-mbstring' => '*']],
        ],
        'packages-dev' => [
            ['name' => 'phpunit/phpunit', 'require' => ['php' => '>=8.3', 'ext-xdebug' => '*']],
        ],
    ];

    public function testAServerThatMeetsEveryRequirementPasses(): void
    {
        $report = PlatformRequirements::check(self::MANIFEST, self::LOCK, '8.5.13', ['Core', 'ctype', 'gd', 'zip']);

        self::assertSame(['errors' => [], 'warnings' => []], $report);
    }

    public function testAMissingExtensionIsNamedWithWhoNeedsIt(): void
    {
        $report = PlatformRequirements::check(self::MANIFEST, self::LOCK, '8.5.13', ['Core', 'ctype', 'zip']);

        self::assertCount(1, $report['errors']);
        self::assertStringContainsString('"gd"', $report['errors'][0]);
        self::assertStringContainsString('the release', $report['errors'][0]);
        self::assertStringContainsString('phpoffice/phpspreadsheet', $report['errors'][0]);
    }

    public function testAnExtensionALockedPackageProvidesIsNotRequired(): void
    {
        // ext-mbstring is not loaded, but symfony/polyfill-mbstring stands in for it.
        $report = PlatformRequirements::check(self::MANIFEST, self::LOCK, '8.5.13', ['ctype', 'gd', 'zip']);

        self::assertSame([], $report['errors']);
    }

    public function testDevelopmentPackagesAreNotChecked(): void
    {
        $report = PlatformRequirements::check(self::MANIFEST, self::LOCK, '8.5.13', ['ctype', 'gd', 'zip']);

        self::assertStringNotContainsString('xdebug', implode(' ', $report['errors']));
    }

    public function testExtensionNamesAreComparedTheWayComposerSpellsThem(): void
    {
        $manifest = ['require' => ['ext-zend-opcache' => '*', 'ext-PDO' => '*']];

        $report = PlatformRequirements::check($manifest, ['packages' => []], '8.5.0', ['Zend OPcache', 'PDO']);

        self::assertSame([], $report['errors']);
    }

    public function testTheRunningPhpVersionIsCheckedDespiteThePinnedPlatformVersion(): void
    {
        // Composer would resolve this lock as PHP 8.5.12 and see nothing wrong.
        $report = PlatformRequirements::check(self::MANIFEST, self::LOCK, '8.3.6', ['ctype', 'gd', 'zip']);

        self::assertCount(2, $report['errors']);
        self::assertStringContainsString('PHP 8.3.6 is too old: the release requires PHP ^8.5', $report['errors'][0]);
        self::assertStringContainsString('symfony/console (>=8.4)', $report['errors'][1]);
    }

    public function testANewerPhpThanAPackageDeclaresIsAWarningNotARefusal(): void
    {
        // The situation of a server on PHP 8.6: the release requires ^8.5 and
        // composer installs the packages, but one of them stops at 8.5.
        $report = PlatformRequirements::check(self::MANIFEST, self::LOCK, '8.6.1', ['ctype', 'gd', 'zip']);

        self::assertSame([], $report['errors']);
        self::assertCount(1, $report['warnings']);
        self::assertStringContainsString('phpoffice/phpspreadsheet', $report['warnings'][0]);
        self::assertStringContainsString('8.5.12', $report['warnings'][0]);
    }

    public function testAPhpVersionTheReleaseItselfExcludesIsRefused(): void
    {
        $report = PlatformRequirements::check(self::MANIFEST, ['packages' => []], '9.0.0', ['ctype', 'gd']);

        self::assertCount(1, $report['errors']);
        self::assertStringContainsString('PHP 9.0.0 is not supported', $report['errors'][0]);
    }

    public function testA32BitPhpIsRefusedWhenA64BitOneIsRequired(): void
    {
        $lock = ['packages' => [['name' => 'vendor/wide', 'require' => ['php-64bit' => '*']]]];

        self::assertSame([], PlatformRequirements::check([], $lock, '8.5.0', [], true)['errors']);
        self::assertStringContainsString('vendor/wide', PlatformRequirements::check([], $lock, '8.5.0', [], false)['errors'][0]);
    }

    public function testTheLockedPlatformSectionIsUsedWhenTheManifestHasNoRequirements(): void
    {
        $report = PlatformRequirements::check([], ['platform' => ['php' => '^8.5', 'ext-gd' => '*']], '8.4.0', []);

        self::assertCount(2, $report['errors']);
    }

    public function testAnUnreadableConstraintIsReportedButDoesNotBlock(): void
    {
        $report = PlatformRequirements::check(['require' => ['php' => 'dev-main']], ['packages' => []], '8.5.0', []);

        self::assertSame([], $report['errors']);
        self::assertCount(1, $report['warnings']);
    }

    #[DataProvider('constraints')]
    public function testPhpVersionStatus(string $version, string $constraint, string $expected): void
    {
        self::assertSame($expected, PlatformRequirements::phpVersionStatus($version, $constraint));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function constraints(): iterable
    {
        $ok = PlatformRequirements::OK;
        $old = PlatformRequirements::TOO_OLD;
        $unsupported = PlatformRequirements::UNSUPPORTED;

        yield 'caret, inside' => ['8.5.1', '^8.5', $ok];
        yield 'caret, below' => ['8.4.9', '^8.5', $old];
        yield 'caret, next major' => ['9.0.0', '^8.5', $unsupported];
        yield 'range with a space' => ['8.5.3', '>=8.1 <8.6', $ok];
        yield 'range with a comma and spaced operators' => ['8.5.3', '>= 8.1, < 8.6', $ok];
        yield 'above an upper bound' => ['8.6.0', '>=8.1 <8.6', $unsupported];
        yield 'alternatives, one matches' => ['8.5.0', '^7.4 || ^8.0', $ok];
        yield 'alternatives with a single bar' => ['8.5.0', '^7.4|^8.0', $ok];
        yield 'tilde alternatives, above all' => ['8.6.0', '~8.1.0 || ~8.2.0 || ~8.5.0', $unsupported];
        yield 'tilde alternatives, below all' => ['8.0.0', '~8.1.0 || ~8.2.0', $old];
        yield 'tilde alternatives, in a gap' => ['8.3.0', '~8.1.0 || ~8.4.0', $unsupported];
        yield 'tilde with two parts' => ['8.9.0', '~8.5', $ok];
        yield 'wildcard, inside' => ['8.5.3', '8.5.*', $ok];
        yield 'wildcard, above' => ['8.6.3', '8.5.*', $unsupported];
        yield 'hyphen range, inside' => ['8.5.3', '7.4 - 8.5', $ok];
        yield 'hyphen range, above' => ['8.6.0', '7.4 - 8.5', $unsupported];
        yield 'less or equal pads the version' => ['8.5.1', '<=8.5', $unsupported];
        yield 'stability flag' => ['8.5.0', '^8.5@dev', $ok];
        yield 'stability suffix' => ['8.5.0', '>=8.1.0-dev', $ok];
        yield 'any version' => ['8.5.0', '*', $ok];
        yield 'distribution suffix on the running version' => ['8.5.13-1ubuntu1', '^8.5', $ok];
        yield 'a branch name' => ['8.5.0', 'dev-main', PlatformRequirements::UNKNOWN];
    }
}
