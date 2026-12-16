<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

class DatabaseBackup
{
    public function __construct(private readonly DatabaseBackupDestination $destination) {}

    /** Validate prerequisites without connecting to MySQL or uploading any data. */
    public function check(): void
    {
        $this->validate();
        $tools = Process::timeout(10)->quietly()->run([
            'bash', '-c', 'command -v mariadb-dump >/dev/null && command -v gzip >/dev/null && command -v age >/dev/null',
        ]);
        if (! $tools->successful()) {
            throw new RuntimeException('Ferramentas ausentes: bash, mariadb-dump, gzip ou age.');
        }

        // This verifies the recipient checksum. It does not read the database.
        $recipient = Process::timeout(10)->input('backup-preflight')->quietly()->run([
            'age', '--encrypt', '--recipient', (string) config('database-backup.age_recipient'),
        ]);
        if (! $recipient->successful()) {
            throw new RuntimeException('A chave pública age do backup não é válida.');
        }
    }

    public function run(): string
    {
        $database = $this->validate();
        $now = now('UTC');
        $nonce = bin2hex(random_bytes(12));
        $temp = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'rebeca-backup-'.$nonce;
        $objectKey = 'database/rebeca/'.$now->format('Y/m').'/rebeca-'.$now->format('Ymd\THis\Z').'-'.$nonce.'.sql.gz.age';

        if (! mkdir($temp, 0700)) {
            throw new RuntimeException('Não foi possível criar a área privada temporária.');
        }

        $options = $temp.'/mysql.cnf';
        $archive = $temp.'/backup.sql.gz.age';

        try {
            $this->writeConnectionOptions($options, $database);
            // Use positional arguments, not string interpolation. With pipefail, a failed
            // dump cannot pass just because age successfully encrypted empty input.
            $pipeline = <<<'BASH'
                umask 077
                mariadb-dump --defaults-file="$1" --single-transaction --quick --skip-lock-tables --no-tablespaces --hex-blob --triggers --default-character-set=utf8mb4 -- "$2" |
                  gzip -c |
                  age --encrypt --recipient "$3" --output "$4"
                BASH;
            $process = Process::timeout(2700)->quietly()->run([
                'bash', '-o', 'pipefail', '-c', $pipeline, 'rebeca-db-backup',
                $options, $database['database'], (string) config('database-backup.age_recipient'), $archive,
            ]);

            if (! $process->successful() || ! is_file($archive) || filesize($archive) === 0) {
                throw new RuntimeException('Falha ao gerar ou criptografar o backup; nenhum arquivo foi enviado.');
            }

            $this->destination->send($archive, $objectKey);

            return $objectKey;
        } finally {
            if (is_file($options)) {
                unlink($options);
            }
            if (is_file($archive)) {
                unlink($archive);
            }
            rmdir($temp);
        }
    }

    private function validate(): array
    {
        $db = DB::connection()->getConfig();
        if (! in_array($db['driver'] ?? null, ['mysql', 'mariadb'], true)
            || ! is_string($db['database'] ?? null) || ! preg_match('/\A[a-zA-Z0-9_$][a-zA-Z0-9_$.-]*\z/', $db['database'])
            || ! is_string($db['host'] ?? null) || $db['host'] === '') {
            throw new RuntimeException('O backup exige uma conexão TCP MySQL/MariaDB válida no banco ativo.');
        }

        $user = config('database-backup.username');
        $password = config('database-backup.password');
        if (($user !== null || $password !== null) && (! is_string($user) || $user === '' || ! is_string($password) || $password === '')) {
            throw new RuntimeException('Configure usuário e senha exclusivos de backup juntos, ou use a conexão do app.');
        }
        if (! is_string($db['username'] ?? null) || $db['username'] === '') {
            if ($user === null) {
                throw new RuntimeException('Usuário MySQL do backup não configurado.');
            }
        }

        $r2 = config('database-backup.r2');
        $bucket = $r2['bucket'] ?? null;
        if (! is_string($bucket) || ! preg_match('/\A[a-z0-9][a-z0-9-]{1,61}[a-z0-9]\z/', $bucket)
            || $bucket === config('filesystems.disks.s3.bucket')) {
            throw new RuntimeException('Configure um bucket R2 privado dedicado, diferente do bucket de mídias.');
        }

        if (! is_string($r2['endpoint'] ?? null)
            || ! preg_match('#\Ahttps://[a-f0-9]{32}(?:\.(?:eu|fedramp))?\.r2\.cloudflarestorage\.com/?\z#i', $r2['endpoint'])
            || ! is_string($r2['key'] ?? null) || trim($r2['key']) === ''
            || ! is_string($r2['secret'] ?? null) || trim($r2['secret']) === '') {
            throw new RuntimeException('Configure o endpoint S3 e as credenciais do bucket privado de backup.');
        }

        $recipient = config('database-backup.age_recipient');
        if (! is_string($recipient) || ! preg_match('/\Aage1[02-9ac-hj-np-z]{58}\z/', $recipient)) {
            throw new RuntimeException('Configure uma chave pública age X25519 (age1..., não age1pq1...), nunca a chave privada.');
        }

        $mysqlCaOption = defined('PDO::MYSQL_ATTR_SSL_CA') ? constant('PDO::MYSQL_ATTR_SSL_CA') : null;
        $ca = config('database-backup.ssl_ca') ?: ($mysqlCaOption === null ? null : ($db['options'][$mysqlCaOption] ?? null));
        if ($ca !== null && (! is_string($ca) || ! is_file($ca) || ! is_readable($ca))) {
            throw new RuntimeException('O arquivo CA para TLS do banco não pode ser lido.');
        }

        return [
            'database' => $db['database'],
            'host' => $db['host'],
            'port' => (string) ($db['port'] ?? 3306),
            'user' => $user ?? $db['username'],
            'password' => $password ?? ($db['password'] ?? ''),
            'ssl_ca' => $ca,
        ];
    }

    private function writeConnectionOptions(string $path, array $db): void
    {
        $values = [
            'protocol' => 'TCP',
            'host' => $db['host'],
            'port' => $db['port'],
            'user' => $db['user'],
            'password' => $db['password'],
        ];
        if ($db['ssl_ca'] !== null) {
            $values['ssl-ca'] = $db['ssl_ca'];
            $values['ssl-verify-server-cert'] = '1';
        }

        $handle = fopen($path, 'xb');
        if ($handle === false) {
            throw new RuntimeException('Não foi possível preparar a conexão para o dump.');
        }

        try {
            if (! chmod($path, 0600)) {
                throw new RuntimeException('Não foi possível proteger a configuração temporária.');
            }
            $content = "[client]\n";
            foreach ($values as $key => $value) {
                $escaped = strtr((string) $value, ["\\" => "\\\\", '"' => '\\"', "\r" => '\\r', "\n" => '\\n', "\t" => '\\t']);
                $content .= $key.'="'.$escaped."\"\n";
            }
            if (fwrite($handle, $content) !== strlen($content)) {
                throw new RuntimeException('Não foi possível preparar a conexão para o dump.');
            }
        } finally {
            fclose($handle);
        }
    }
}
