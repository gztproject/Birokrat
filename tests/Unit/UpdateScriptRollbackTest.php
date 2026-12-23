<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Runs the real Update.sh in a throwaway git repository whose composer, npm and
 * bin/console are stand-ins that can be told to fail. Each stand-in leaves the
 * name of the release it ran for in the place the real tool writes to, so the
 * tests can tell which release vendor/, public/build/ and the cache belong to.
 */
class UpdateScriptRollbackTest extends TestCase
{
    private string $root;

    private string $site;

    private string $state;

    /** @var array<string, string> tag => commit */
    private array $commits = [];

    protected function setUp(): void
    {
        if ('\\' === \DIRECTORY_SEPARATOR || !function_exists('posix_geteuid')) {
            self::markTestSkipped('Update.sh needs a POSIX system.');
        }
        if (0 === posix_geteuid()) {
            self::markTestSkipped('Update.sh refuses to run as root.');
        }
        foreach (['bash', 'git'] as $command) {
            $probe = new Process(['sh', '-c', 'command -v '.$command]);
            if (0 !== $probe->run()) {
                self::markTestSkipped($command.' is not installed.');
            }
        }

        $this->root = sys_get_temp_dir().'/birokrat-update-'.bin2hex(random_bytes(5));
        $this->site = $this->root.'/site';
        $this->state = $this->root.'/state';
        mkdir($this->root.'/home', 0775, true);
        mkdir($this->state, 0775, true);

        $this->writeStandIns();
        $this->buildRepository();
    }

    protected function tearDown(): void
    {
        if (isset($this->root) && is_dir($this->root)) {
            (new Process(['rm', '-rf', $this->root]))->run();
        }
    }

    public function testASuccessfulUpdateInstallsTheReleaseAndKeepsNoRollbackCopy(): void
    {
        $run = $this->update('1.0.1');

        self::assertSame(0, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame($this->commits['1.0.1'], $this->head());
        $this->assertInstalled('1.0.1');
        self::assertDirectoryDoesNotExist($this->site.'/var/update-rollback');
        self::assertStringNotContainsString('__BK_RESULT__', $run->getOutput());

        $steps = $this->steps($run);
        self::assertSame(
            ['requirements', 'fetch', 'preflight', 'checkout', 'composer', 'frontend', 'uploads', 'migrate', 'cache', 'done'],
            $steps,
        );
    }

    public function testAMissingExtensionStopsTheUpdateBeforeAnythingChanges(): void
    {
        $run = $this->update('1.0.2');

        self::assertSame(3, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame($this->commits['1.0.0'], $this->head());
        $this->assertInstalled('1.0.0');
        self::assertStringContainsString('PHP extension "birokrat-missing" is not loaded', $run->getOutput());
        self::assertMatchesRegularExpression(
            '/^__BK_RESULT__\|unchanged\|preflight\|\|This server cannot run 1\.0\.2\. PHP extension "birokrat-missing"/m',
            $run->getOutput(),
        );
        self::assertStringContainsString('Nothing was changed. Still running 1.0.0.', $run->getErrorOutput());
        self::assertNotContains('checkout', $this->steps($run));
        self::assertStringNotContainsString('composer install --no-dev --optimize-autoloader', $this->calls());
    }

    public function testComposerRefusingTheLockFileStopsTheUpdateBeforeAnythingChanges(): void
    {
        $run = $this->update('1.0.1', ['STUB_FAIL' => 'dry-run']);

        self::assertSame(3, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame($this->commits['1.0.0'], $this->head());
        $this->assertInstalled('1.0.0');
        self::assertStringContainsString('Your lock file does not contain a compatible set of packages', $run->getOutput());
        self::assertMatchesRegularExpression('/^__BK_RESULT__\|unchanged\|preflight\|\|Composer cannot install/m', $run->getOutput());
    }

    public function testAnUnreachableOriginStopsWithNothingChanged(): void
    {
        $this->git(['remote', 'set-url', 'origin', $this->root.'/gone.git'], $this->site);

        $run = $this->update('1.0.1');

        self::assertSame(3, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertMatchesRegularExpression('/^__BK_RESULT__\|unchanged\|fetch\|\|Could not fetch the tags from origin\.$/m', $run->getOutput());
        $this->assertInstalled('1.0.0');
    }

    public function testAnUnknownTagStopsWithNothingChanged(): void
    {
        $run = $this->update('9.9.9');

        self::assertSame(3, $run->getExitCode());
        self::assertMatchesRegularExpression('/^__BK_RESULT__\|unchanged\|fetch\|\|Unknown tag: 9\.9\.9$/m', $run->getOutput());
        $this->assertInstalled('1.0.0');
    }

    #[DataProvider('failingSteps')]
    public function testAFailedStepReturnsToTheInstalledRelease(string $fail, string $step, string $flags): void
    {
        $run = $this->update('1.0.1', ['STUB_FAIL' => $fail]);

        self::assertSame(4, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame($this->commits['1.0.0'], $this->head());
        $this->assertInstalled('1.0.0');
        self::assertDirectoryDoesNotExist($this->site.'/var/update-rollback');
        self::assertMatchesRegularExpression(
            '/^__BK_RESULT__\|rolled_back\|'.$step.'\|'.$flags.'\|/m',
            $run->getOutput(),
        );
        self::assertStringContainsString(
            sprintf('The update to 1.0.1 failed at step "%s" and was rolled back. Running 1.0.0 again.', $step),
            $run->getErrorOutput(),
        );
        self::assertContains('rollback', $this->steps($run));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function failingSteps(): iterable
    {
        yield 'composer install' => ['composer', 'composer', ''];
        yield 'frontend build' => ['build', 'frontend', ''];
        yield 'database migrations' => ['migrate', 'migrate', 'migrations'];
        yield 'cache clear of the new release' => ['cache:1.0.1', 'cache', 'migrations'];
    }

    public function testMigrationsThatRanAreNamedAndNotReverted(): void
    {
        $run = $this->update('1.0.1', ['STUB_FAIL' => 'cache:1.0.1']);

        self::assertSame(4, $run->getExitCode());
        self::assertStringContainsString('were NOT reverted: Version20260102000000.', $run->getErrorOutput());
        // The stand-in records every release it migrated for: only the new one.
        self::assertSame("1.0.1\n", file_get_contents($this->state.'/migrations.log'));
    }

    public function testTrackedLocalChangesComeBackWithTheRollback(): void
    {
        file_put_contents($this->site.'/notes.txt', "patched on this server\n");

        $run = $this->update('1.0.1', ['STUB_FAIL' => 'build']);

        self::assertSame(4, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame("patched on this server\n", file_get_contents($this->site.'/notes.txt'));
        self::assertSame([], glob($this->site.'/var/update-discarded-changes-*.patch'));
    }

    public function testASuccessfulUpdateStillDiscardsTrackedLocalChangesAndKeepsThemAsAPatch(): void
    {
        file_put_contents($this->site.'/notes.txt', "patched on this server\n");

        $run = $this->update('1.0.1');

        self::assertSame(0, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame("notes\n", file_get_contents($this->site.'/notes.txt'));
        $patches = glob($this->site.'/var/update-discarded-changes-*.patch') ?: [];
        self::assertCount(1, $patches);
        self::assertStringContainsString('patched on this server', (string) file_get_contents($patches[0]));
    }

    public function testMovedUploadsStayWhereTheyAreAndAreReported(): void
    {
        mkdir($this->site.'/public/uploads/signatures', 0775, true);
        file_put_contents($this->site.'/public/uploads/signatures/sig.png', 'sig');

        $run = $this->update('1.0.1', ['STUB_FAIL' => 'migrate']);

        self::assertSame(4, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertFileExists($this->site.'/uploads/signatures/sig.png');
        self::assertMatchesRegularExpression('/^__BK_RESULT__\|rolled_back\|migrate\|migrations,uploads\|/m', $run->getOutput());
        self::assertStringContainsString('1 uploaded file(s) were moved from public/uploads/ to uploads/ and stay there', $run->getErrorOutput());
    }

    public function testAnIncompleteRollbackIsSaidSo(): void
    {
        // The build of the new release fails, then the old release cannot
        // rebuild its cache either.
        $run = $this->update('1.0.1', ['STUB_FAIL' => 'build,cache:1.0.0']);

        self::assertSame(5, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame($this->commits['1.0.0'], $this->head());
        self::assertMatchesRegularExpression('/^__BK_RESULT__\|rollback_failed\|frontend\|\|cache:clear failed for 1\.0\.0/m', $run->getOutput());
        self::assertStringContainsString('ROLLBACK IS INCOMPLETE', $run->getErrorOutput());
        self::assertDirectoryDoesNotExist($this->site.'/var/cache/prod');
        // The files themselves are back.
        self::assertSame('1.0.0', trim((string) file_get_contents($this->site.'/vendor/release')));
    }

    public function testAnInterruptedUpdateIsRolledBack(): void
    {
        $run = $this->start('1.0.1', ['STUB_WAIT' => 'build']);
        $this->waitFor($this->state.'/waiting');

        // bash runs the handler when the command in progress returns.
        $run->signal(15);
        touch($this->state.'/continue');
        $run->wait();

        self::assertSame(4, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame($this->commits['1.0.0'], $this->head());
        $this->assertInstalled('1.0.0');
        self::assertStringContainsString('Interrupted (SIGTERM).', $run->getErrorOutput());
        self::assertMatchesRegularExpression('/^__BK_RESULT__\|rolled_back\|frontend\|\|/m', $run->getOutput());
    }

    public function testTheUpdateFinishesWhenWhoeverStartedItGoesAway(): void
    {
        // What /admin/update leaves behind when its PHP worker is stopped: the
        // script keeps running with nobody reading its output.
        $process = proc_open(
            ['bash', $this->site.'/Update.sh', '-v', '1.0.1'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->site,
            $this->environment(['STUB_WAIT' => 'build']),
        );
        self::assertIsResource($process);
        $this->waitFor($this->state.'/waiting');

        fclose($pipes[1]);
        fclose($pipes[2]);
        touch($this->state.'/continue');

        $deadline = microtime(true) + 60;
        do {
            usleep(50_000);
            $status = proc_get_status($process);
        } while ($status['running'] && microtime(true) < $deadline);
        self::assertFalse($status['running'], 'Update.sh did not finish.');
        proc_close($process);

        self::assertSame($this->commits['1.0.1'], $this->head());
        $this->assertInstalled('1.0.1');
        $log = (string) file_get_contents($this->site.'/var/log/update.log');
        self::assertStringContainsString('output continues here', $log);
        self::assertStringContainsString('Done. Running 1.0.1.', $log);
    }

    /**
     * @param array<string, string> $env
     */
    private function update(string $version, array $env = []): Process
    {
        $process = $this->start($version, $env);
        $process->wait();

        return $process;
    }

    /**
     * @param array<string, string> $env
     */
    private function start(string $version, array $env = []): Process
    {
        $process = new Process(['bash', $this->site.'/Update.sh', '-v', $version], $this->site, $this->environment($env));
        $process->setTimeout(120);
        $process->start();

        return $process;
    }

    /**
     * @param array<string, string> $env
     *
     * @return array<string, string>
     */
    private function environment(array $env = []): array
    {
        return $env + [
            // The stand-ins first; then the PHP that runs this test.
            'PATH' => implode(':', [$this->root.'/bin', dirname(\PHP_BINARY), '/usr/local/bin', '/usr/bin', '/bin']),
            'HOME' => $this->root.'/home',
            'STUB_STATE' => $this->state,
            'STUB_FAIL' => '',
            'STUB_WAIT' => '',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_SYSTEM' => '/dev/null',
            'GIT_AUTHOR_NAME' => 'Test',
            'GIT_AUTHOR_EMAIL' => 'test@example.test',
            'GIT_COMMITTER_NAME' => 'Test',
            'GIT_COMMITTER_EMAIL' => 'test@example.test',
        ];
    }

    private function assertInstalled(string $release): void
    {
        self::assertSame($release, trim((string) file_get_contents($this->site.'/vendor/release')), 'vendor/');
        self::assertSame($release, trim((string) file_get_contents($this->site.'/public/build/app.js')), 'public/build/');
        self::assertStringContainsString($release, (string) file_get_contents($this->site.'/.env.local.php'), '.env.local.php');
        self::assertSame($release, trim((string) file_get_contents($this->site.'/var/cache/prod/release')), 'var/cache/prod');
    }

    /**
     * @return list<string>
     */
    private function steps(Process $run): array
    {
        preg_match_all('/^__BK_PROGRESS__\|\d+\|([a-z]+)\|/m', $run->getOutput(), $matches);

        return $matches[1];
    }

    private function head(): string
    {
        return trim($this->git(['rev-parse', 'HEAD'], $this->site));
    }

    private function calls(): string
    {
        return (string) @file_get_contents($this->state.'/calls.log');
    }

    private function waitFor(string $file): void
    {
        $deadline = microtime(true) + 60;
        while (!is_file($file)) {
            if (microtime(true) > $deadline) {
                self::fail('Update.sh never reached the step the test waits for.');
            }
            usleep(20_000);
        }
    }

    /**
     * @param list<string> $arguments
     */
    private function git(array $arguments, string $cwd): string
    {
        $process = new Process(['git', '-c', 'init.defaultBranch=main', '-c', 'advice.detachedHead=false', ...$arguments], $cwd, $this->environment());
        $process->mustRun();

        return $process->getOutput();
    }

    private function writeStandIns(): void
    {
        mkdir($this->root.'/bin', 0775, true);

        $this->executable($this->root.'/bin/composer', <<<'BASH'
            #!/usr/bin/env bash
            echo "composer $*" >>"$STUB_STATE/calls.log"
            case " $* " in
            	*" --dry-run "*)
            		if [[ "$STUB_FAIL" == *dry-run* ]]; then
            			echo "Your lock file does not contain a compatible set of packages. Please run composer update."
            			exit 2
            		fi
            		exit 0
            		;;
            esac
            case "$1" in
            	install)
            		mkdir -p vendor
            		cat release.txt >vendor/release
            		if [[ "$STUB_FAIL" == *composer* ]]; then
            			echo "composer install failed" >&2
            			exit 1
            		fi
            		;;
            	dump-env)
            		printf '<?php return ["release" => "%s"];\n' "$(cat release.txt)" >.env.local.php
            		;;
            esac
            exit 0
            BASH);

        $this->executable($this->root.'/bin/npm', <<<'BASH'
            #!/usr/bin/env bash
            echo "npm $*" >>"$STUB_STATE/calls.log"
            if [[ "$1 ${2:-}" == "run build" ]]; then
            	mkdir -p public/build
            	cat release.txt >public/build/app.js
            	if [[ "$STUB_WAIT" == *build* ]]; then
            		touch "$STUB_STATE/waiting"
            		until [[ -e "$STUB_STATE/continue" ]]; do sleep 0.05; done
            	fi
            	if [[ "$STUB_FAIL" == *build* ]]; then
            		echo "npm run build failed" >&2
            		exit 1
            	fi
            fi
            exit 0
            BASH);

        $this->executable($this->root.'/bin/node', "#!/usr/bin/env bash\necho v22.0.0\n");
    }

    private function buildRepository(): void
    {
        $project = dirname(__DIR__, 2);
        $work = $this->root.'/work';
        mkdir($work.'/bin', 0775, true);
        mkdir($work.'/src/Update', 0775, true);
        mkdir($work.'/src/Command', 0775, true);
        mkdir($work.'/migrations', 0775, true);

        copy($project.'/Update.sh', $work.'/Update.sh');
        copy($project.'/bin/update-preflight.php', $work.'/bin/update-preflight.php');
        copy($project.'/src/Update/PlatformRequirements.php', $work.'/src/Update/PlatformRequirements.php');
        file_put_contents($work.'/src/Command/MigratePublicUploadsCommand.php', "<?php\n");
        file_put_contents($work.'/.gitignore', "/vendor/\n/var/\n/public/build/\n/public/uploads/\n/uploads/\n/.env.local.php\n");
        file_put_contents($work.'/notes.txt', "notes\n");
        file_put_contents($work.'/composer.json', json_encode(['require' => ['php' => '>=8.1']]));
        file_put_contents($work.'/composer.lock', json_encode(['packages' => []]));
        file_put_contents($work.'/migrations/Version20260101000000.php', "<?php\n");

        // Stands in for the Symfony console: records migrations, and writes the
        // release it booted into the cache directory.
        $this->executable($work.'/bin/console', <<<'PHP'
            #!/usr/bin/env php
            <?php
            $root = dirname(__DIR__);
            $release = trim(file_get_contents($root.'/release.txt'));
            $fail = (string) getenv('STUB_FAIL');
            $command = $argv[1] ?? '';
            file_put_contents(getenv('STUB_STATE').'/calls.log', "console $command ($release)\n", FILE_APPEND);

            if ('doctrine:migrations:migrate' === $command) {
                file_put_contents(getenv('STUB_STATE').'/migrations.log', $release."\n", FILE_APPEND);
                exit(str_contains($fail, 'migrate') ? 1 : 0);
            }

            if ('cache:clear' === $command) {
                if (str_contains($fail, 'cache:'.$release)) {
                    fwrite(STDERR, "cache:clear failed\n");
                    exit(1);
                }
                @mkdir($root.'/var/cache/prod', 0775, true);
                file_put_contents($root.'/var/cache/prod/release', $release);
            }
            PHP);

        $this->git(['init', '-q'], $work);
        $this->commits['1.0.0'] = $this->release($work, '1.0.0');

        file_put_contents($work.'/migrations/Version20260102000000.php', "<?php\n");
        $this->commits['1.0.1'] = $this->release($work, '1.0.1');

        file_put_contents($work.'/composer.json', json_encode(['require' => ['php' => '>=8.1', 'ext-birokrat-missing' => '*']]));
        $this->commits['1.0.2'] = $this->release($work, '1.0.2');

        $this->git(['clone', '-q', '--bare', $work, $this->root.'/origin.git'], $this->root);
        $this->git(['clone', '-q', $this->root.'/origin.git', $this->site], $this->root);
        $this->git(['checkout', '-q', '--detach', '1.0.0'], $this->site);

        // The state a finished install of 1.0.0 leaves behind.
        mkdir($this->site.'/vendor');
        mkdir($this->site.'/public/build', 0775, true);
        mkdir($this->site.'/var/cache/prod', 0775, true);
        file_put_contents($this->site.'/vendor/release', '1.0.0');
        file_put_contents($this->site.'/public/build/app.js', '1.0.0');
        file_put_contents($this->site.'/.env.local.php', '<?php return ["release" => "1.0.0"];');
        file_put_contents($this->site.'/var/cache/prod/release', '1.0.0');
    }

    private function release(string $work, string $tag): string
    {
        file_put_contents($work.'/release.txt', $tag."\n");
        $this->git(['add', '-A'], $work);
        $this->git(['commit', '-q', '-m', 'Release '.$tag], $work);
        $this->git(['tag', '-a', $tag, '-m', $tag], $work);

        return trim($this->git(['rev-parse', 'HEAD'], $work));
    }

    private function executable(string $path, string $content): void
    {
        file_put_contents($path, $content);
        chmod($path, 0755);
    }
}
