<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ListDuplicateNicknames extends Command
{
    protected $signature = 'users:list-duplicate-nicknames';

    protected $description = 'Lista apelidos duplicados sem modificar usuários';

    public function handle(): int
    {
        $groups = DB::table('users')->whereNotNull('apelido')
            ->selectRaw('LOWER(apelido) AS normalized')
            ->groupByRaw('LOWER(apelido)')
            ->havingRaw('COUNT(*) > 1')->orderBy('normalized')->get();

        foreach ($groups as $group) {
            $ids = DB::table('users')->whereRaw('LOWER(apelido) = ?', [$group->normalized])->orderBy('id')->pluck('id');
            $this->line(json_encode(['apelido' => $group->normalized, 'user_ids' => $ids], JSON_THROW_ON_ERROR));
        }

        $this->info('Grupos duplicados: '.$groups->count());

        return self::SUCCESS;
    }
}
