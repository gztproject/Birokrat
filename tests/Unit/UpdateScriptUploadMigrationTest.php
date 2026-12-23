<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Later hops and interactive Update.sh relocate legacy public uploads.
 * The first hop from an older release also relies on composer auto-scripts
 * running app:migrate-public-uploads (see MigratePublicUploadsCommandTest).
 */
class UpdateScriptUploadMigrationTest extends TestCase
{
    public function testUnattendedPathCallsSharedUploadMigration(): void
    {
        $script = file_get_contents(dirname(__DIR__, 2).'/Update.sh');
        self::assertNotFalse($script);

        self::assertMatchesRegularExpression(
            '/^migrate_public_uploads\(\) \{/m',
            $script,
            'Update.sh must define a shared migrate_public_uploads helper.',
        );

        // Both paths install through install_release, called by perform_update.
        self::assertMatchesRegularExpression(
            '/^install_release\(\) \{(?:(?!^\}).)*?^\tmigrate_public_uploads\b/ms',
            $script,
            'The shared install steps must call migrate_public_uploads.',
        );
        self::assertMatchesRegularExpression(
            '/^perform_update\(\) \{(?:(?!^\}).)*?\binstall_release\b/ms',
            $script,
            'perform_update must run the shared install steps.',
        );
        self::assertMatchesRegularExpression(
            '/^run_unattended\(\) \{(?:(?!^\}).)*?^\tperform_update\b/ms',
            $script,
            'Unattended updates (/admin/update) must go through perform_update.',
        );
        self::assertMatchesRegularExpression(
            '/^run_interactive\(\) \{(?:(?!^\}).)*?^\tperform_update\b/ms',
            $script,
            'Interactive updates must go through perform_update.',
        );
    }

    public function testMigratePublicUploadsMovesLegacyFiles(): void
    {
        $root = sys_get_temp_dir().'/birokrat-upload-migrate-'.bin2hex(random_bytes(4));
        mkdir($root.'/public/uploads/signatures', 0775, true);
        mkdir($root.'/public/uploads/incoming-invoices', 0775, true);
        file_put_contents($root.'/public/uploads/signatures/sig.png', 'sig');
        file_put_contents($root.'/public/uploads/incoming-invoices/scan.pdf', 'scan');

        $updateSh = escapeshellarg(dirname(__DIR__, 2).'/Update.sh');
        $rootArg = escapeshellarg($root);
        $script = <<<BASH
set -euo pipefail
eval "\$(sed -n '/^migrate_public_uploads()/,/^}/p' {$updateSh})"
cd {$rootArg}
migrate_public_uploads
BASH;

        $process = proc_open(['bash', '-c', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        self::assertSame(0, $code, "stdout=$stdout stderr=$stderr");
        self::assertFileExists($root.'/uploads/signatures/sig.png');
        self::assertFileExists($root.'/uploads/incoming-invoices/scan.pdf');
        self::assertSame('sig', file_get_contents($root.'/uploads/signatures/sig.png'));
        self::assertSame('scan', file_get_contents($root.'/uploads/incoming-invoices/scan.pdf'));
        self::assertDirectoryDoesNotExist($root.'/public/uploads');

        array_map('unlink', glob($root.'/uploads/*/*') ?: []);
        @rmdir($root.'/uploads/signatures');
        @rmdir($root.'/uploads/incoming-invoices');
        @rmdir($root.'/uploads');
        @rmdir($root.'/public');
        @rmdir($root);
    }
}
