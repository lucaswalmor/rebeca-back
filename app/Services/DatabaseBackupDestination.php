<?php

namespace App\Services;

use Aws\S3\S3Client;
use RuntimeException;

class DatabaseBackupDestination
{
    private const MAX_OBJECT_BYTES = 5_000_000_000;

    public function send(string $path, string $objectKey): void
    {
        $size = filesize($path);
        if ($size === false || $size < 1 || $size > self::MAX_OBJECT_BYTES) {
            throw new RuntimeException('Tamanho do backup incompatível com o envio em uma etapa.');
        }

        $sha256 = hash_file('sha256', $path);
        if ($sha256 === false) {
            throw new RuntimeException('Não foi possível verificar o backup local.');
        }

        $config = config('database-backup.r2');
        $s3 = new S3Client([
            'version' => 'latest',
            'region' => 'auto',
            'endpoint' => $config['endpoint'],
            'use_path_style_endpoint' => true,
            'credentials' => ['key' => $config['key'], 'secret' => $config['secret']],
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'http' => ['connect_timeout' => 10, 'timeout' => 900],
            'retries' => 1,
        ]);

        $body = fopen($path, 'rb');
        if ($body === false) {
            throw new RuntimeException('Não foi possível abrir o backup local.');
        }

        try {
            // R2 uses bucket-level access. Do not send an S3 object ACL.
            $s3->putObject([
                'Bucket' => $config['bucket'],
                'Key' => $objectKey,
                'Body' => $body,
                'ContentLength' => $size,
                'ContentType' => 'application/octet-stream',
                'ContentMD5' => base64_encode((string) hash_file('md5', $path, true)),
                'Metadata' => ['sha256' => $sha256],
                'IfNoneMatch' => '*',
            ]);

            $object = $s3->headObject(['Bucket' => $config['bucket'], 'Key' => $objectKey]);
            if ((int) $object['ContentLength'] !== $size || ! hash_equals($sha256, (string) ($object['Metadata']['sha256'] ?? ''))) {
                throw new RuntimeException('O R2 não confirmou o tamanho ou o identificador do backup.');
            }
        } finally {
            if (is_resource($body)) {
                fclose($body);
            }
        }
    }
}
