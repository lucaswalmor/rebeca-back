<?php

namespace App\Console\Commands;

use App\Services\DatabaseBackup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class BackupDatabase extends Command
{
    protected $signature = 'backup:database {--check : Verifica a configuração sem exportar o banco ou enviar arquivos}';

    protected $description = 'Gera um backup criptografado do banco da Rebêca no R2 privado';

    public function handle(DatabaseBackup $backup): int
    {
        if ($this->option('check')) {
            try {
                $backup->check();
                $this->info('Configuração local válida. Nenhuma conexão ao R2 ou exportação foi feita.');

                return self::SUCCESS;
            } catch (\RuntimeException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

        if (! config('database-backup.enabled')) {
            $this->error('Backup desativado. Configure DB_BACKUP_ENABLED=true após validar o destino.');

            return self::FAILURE;
        }

        try {
            $lock = Cache::lock('rebeca:backup-database', 7200);
            if (! $lock->get()) {
                $this->warn('Já há um backup em andamento.');

                return self::SUCCESS;
            }

            try {
                $objectKey = $backup->run();
                Log::info('database_backup_completed', ['object' => $objectKey]);
                $this->info('Backup criptografado confirmado no R2: '.$objectKey);

                return self::SUCCESS;
            } finally {
                $lock->release();
            }
        } catch (Throwable $e) {
            // Do not print provider errors, environment, database credentials or SQL.
            Log::error('database_backup_failed', ['exception_class' => $e::class]);
            $this->error('O backup não foi confirmado. Confira primeiro backup:database --check.');

            return self::FAILURE;
        }
    }
}
