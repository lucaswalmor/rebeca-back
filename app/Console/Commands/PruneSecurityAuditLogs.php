<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PruneSecurityAuditLogs extends Command
{
    protected $signature = 'security-audit:prune {--dry-run : Conta os registros sem apagar}';

    protected $description = 'Remove logs de segurança que excederam o prazo de retenção';

    public function handle(): int
    {
        $days = filter_var(config('security-audit.retention_days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 36500]]);
        if ($days === false) {
            $this->error('SECURITY_AUDIT_RETENTION_DAYS deve ser um inteiro entre 1 e 36500.');

            return self::FAILURE;
        }

        $query = DB::table('security_audit_logs')->where('created_at', '<', now()->subDays($days));
        if ($this->option('dry-run')) {
            $this->info('Registros elegíveis: '.$query->count());

            return self::SUCCESS;
        }

        $deleted = 0;
        do {
            $ids = (clone $query)->orderBy('id')->limit(1000)->pluck('id');
            $deleted += (clone $query)->whereIn('id', $ids)->delete();
        } while ($ids->count() === 1000);

        $this->info('Registros apagados: '.$deleted);

        return self::SUCCESS;
    }
}
