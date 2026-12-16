<?php

namespace Tests\Feature;

use App\Services\DatabaseBackupDestination;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Tests\TestCase;

final class DatabaseBackupTest extends TestCase
{
    private string $fixturePassword;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixturePassword = bin2hex(random_bytes(15));

        config([
            'database.default' => 'fake_mysql',
            'database.connections.fake_mysql' => [
                'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'rebeca_backup_fixture',
                'username' => 'fixture_reader', 'password' => $this->fixturePassword,
            ],
            'filesystems.disks.s3.bucket' => 'rebeca-media-fixture',
            'database-backup.enabled' => true,
            'database-backup.age_recipient' => 'age1'.str_repeat('q', 58),
            'database-backup.r2' => [
                'bucket' => 'rebeca-private-fixture',
                'endpoint' => 'https://'.str_repeat('0', 32).'.r2.cloudflarestorage.com',
                'key' => 'local-fixture', 'secret' => 'local-fixture',
            ],
            'cache.default' => 'array',
        ]);
    }

    public function test_disabled_backup_does_not_start_a_process_or_upload(): void
    {
        config(['database-backup.enabled' => false]);
        Process::fake();
        $this->mock(DatabaseBackupDestination::class)->shouldNotReceive('send');

        $this->artisan('backup:database')->assertFailed();
        Process::assertNothingRan();
    }

    public function test_private_bucket_must_not_be_the_public_media_bucket(): void
    {
        config(['database-backup.r2.bucket' => 'rebeca-media-fixture']);
        Process::fake();
        $this->mock(DatabaseBackupDestination::class)->shouldNotReceive('send');

        $this->artisan('backup:database', ['--check' => true])
            ->expectsOutput('Configure um bucket R2 privado dedicado, diferente do bucket de mídias.')
            ->assertFailed();
        Process::assertNothingRan();
    }

    public function test_preflight_validates_tools_and_recipient_without_dump_or_r2(): void
    {
        config(['database-backup.enabled' => false]);
        $commands = [];
        Process::fake(function (PendingProcess $process) use (&$commands) {
            $commands[] = $process->command;

            return Process::result();
        });
        $this->mock(DatabaseBackupDestination::class)->shouldNotReceive('send');

        $this->artisan('backup:database', ['--check' => true])->assertSuccessful();
        self::assertCount(2, $commands);
        self::assertSame(['bash', '-c'], array_slice($commands[0], 0, 2));
        self::assertSame(['age', '--encrypt', '--recipient'], array_slice($commands[1], 0, 3));
    }

    public function test_sends_only_encrypted_artifact_and_cleans_temporary_files(): void
    {
        $files = [];
        Process::fake(function (PendingProcess $process) use (&$files) {
            [$credentialFile, $database, , $archive] = array_slice($process->command, 6);
            $files = [$credentialFile, $archive];
            self::assertSame('rebeca_backup_fixture', $database);
            self::assertStringNotContainsString($this->fixturePassword, implode(' ', $process->command));
            self::assertStringContainsString('password="'.$this->fixturePassword.'"', file_get_contents($credentialFile));
            self::assertSame(0600, fileperms($credentialFile) & 0777);
            self::assertStringEndsWith('.sql.gz.age', $archive);
            file_put_contents($archive, 'synthetic encrypted bytes');

            return Process::result();
        });
        $this->mock(DatabaseBackupDestination::class)->shouldReceive('send')->once()->withArgs(function ($path, $key) {
            self::assertSame('synthetic encrypted bytes', file_get_contents($path));
            self::assertMatchesRegularExpression('#^database/rebeca/\d{4}/\d{2}/rebeca-[\dTZ]+-[a-f0-9]{24}\.sql\.gz\.age$#', $key);

            return true;
        });

        $this->artisan('backup:database')->assertSuccessful();
        self::assertCount(2, $files);
        self::assertFileDoesNotExist($files[0]);
        self::assertFileDoesNotExist($files[1]);
        self::assertDirectoryDoesNotExist(dirname($files[0]));
    }

    public function test_does_not_upload_partial_archive_after_dump_failure(): void
    {
        $archive = null;
        Process::fake(function (PendingProcess $process) use (&$archive) {
            $archive = $process->command[9];
            file_put_contents($archive, 'partial synthetic bytes');

            return Process::result(errorOutput: 'never echo database details', exitCode: 1);
        });
        $this->mock(DatabaseBackupDestination::class)->shouldNotReceive('send');

        $this->artisan('backup:database')
            ->expectsOutput('O backup não foi confirmado. Confira primeiro backup:database --check.')
            ->assertFailed();
        self::assertNotNull($archive);
        self::assertFileDoesNotExist($archive);
        self::assertDirectoryDoesNotExist(dirname($archive));
    }

    public function test_upload_failure_does_not_report_success_and_cleans_archive(): void
    {
        $archive = null;
        Process::fake(function (PendingProcess $process) use (&$archive) {
            $archive = $process->command[9];
            file_put_contents($archive, 'synthetic encrypted bytes');

            return Process::result();
        });
        $this->mock(DatabaseBackupDestination::class)->shouldReceive('send')->once()
            ->andThrow(new RuntimeException('never echo provider details'));

        $this->artisan('backup:database')
            ->expectsOutput('O backup não foi confirmado. Confira primeiro backup:database --check.')
            ->assertFailed();
        self::assertNotNull($archive);
        self::assertFileDoesNotExist($archive);
    }
}
