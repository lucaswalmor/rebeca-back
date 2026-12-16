# Backup diário da Rebêca no R2

O comando `php artisan backup:database` usa a conexão MySQL/MariaDB ativa da API, gera um dump consistente das tabelas InnoDB, comprime com gzip, criptografa com [age](https://github.com/FiloSottile/age) e envia só o arquivo `.sql.gz.age` ao R2. A programação é diária, por padrão à meia-noite de Brasília. Não inclui fotos e vídeos já armazenados no R2, contas/grants globais do servidor MySQL, nem rotinas/eventos do banco; inclui estrutura, dados, views e triggers suportados pelo cliente. Não usa fallback parcial e não grava SQL puro em disco.

O recurso vem **desativado por padrão**. Não existe endpoint HTTP de backup. O comando não elimina arquivos do bucket, e a conferência posterior ao envio valida tamanho e metadado de integridade. Os uploads são de uma etapa, limitados a 5 GB **após** compressão e criptografia.

## Preparar no EasyPanel / Cloudflare

1. Crie um bucket exclusivo, por exemplo `rebeca-db-backups`, na conta Cloudflare da Rebêca. Mantenha sem URL `r2.dev` e sem domínios públicos. Emita credenciais R2 **Object Read & Write restritas a esse bucket**. A permissão de leitura serve para confirmar o objeto depois de gravá-lo. Não reutilize o bucket ou as credenciais públicas de mídias.
2. Fora do servidor, gere uma chave X25519 em um local seguro: `age-keygen -pq=false -o rebeca-backup.key`. Se a sua versão não reconhecer `-pq=false`, ela já gera X25519 por padrão; use `age-keygen -o rebeca-backup.key`. Guarde a chave **privada** e uma cópia fora da VPS. No EasyPanel, coloque **só** o destinatário público X25519 (`age1...` com 62 caracteres, não `age1pq1...`).
3. Configure as variáveis abaixo no serviço da API. São exemplos; nunca coloque credenciais em Git ou em uma conversa. A imagem precisa ser reconstruída, pois instala `mariadb-dump`, `gzip` e `age`.

```dotenv
DB_BACKUP_ENABLED=false
DB_BACKUP_TIME=00:00
DB_BACKUP_TIMEZONE=America/Sao_Paulo
DB_BACKUP_AGE_RECIPIENT=age1...
DB_BACKUP_R2_BUCKET=rebeca-db-backups
DB_BACKUP_R2_ENDPOINT=https://<id-da-conta>.r2.cloudflarestorage.com
DB_BACKUP_R2_ACCESS_KEY_ID=
DB_BACKUP_R2_SECRET_ACCESS_KEY=
```

O dump usa o **mesmo host e banco** da API. Opcionalmente, configure ambos `DB_BACKUP_DB_USERNAME` e `DB_BACKUP_DB_PASSWORD` para usar um usuário exclusivo de leitura com acesso ao banco, incluindo `SELECT`, `SHOW VIEW` e `TRIGGER` se existirem views e triggers. Se o MySQL exige TLS, especifique a CA em `DB_BACKUP_DB_SSL_CA` ou mantenha a CA já configurada na conexão. Sem CA adicional, mantenha esse tráfego na rede privada do serviço.

## Validar e ativar

1. No container reconstruído, em `/var/www`, rode `php artisan backup:database --check`. A checagem valida parâmetros, binários e chave pública **sem exportar ou enviar dados**.
2. Ative `DB_BACKUP_ENABLED=true` no EasyPanel e aplique as variáveis. Rode `php artisan backup:database` uma vez. Verifique no bucket o arquivo sob `database/rebeca/`. Não configure o agendamento antes de confirmar que o primeiro envio foi aceito.
3. Rode `php artisan schedule:list`. Se a Rebêca já executa `schedule:run` a cada minuto, use o mesmo executor e **não crie outro**. Caso contrário, configure um único cron do EasyPanel para executar `cd /var/www && php artisan schedule:run` a cada minuto no container da API. O Laravel controla o horário diário e evita sobreposição. O armazenamento de cache usado pelo comando deve suportar locks.
4. Confira o objeto da primeira execução automática e teste a restauração em um **banco isolado** antes de considerar o backup operacional. Verifique os logs de `database_backup_completed` e `database_backup_failed`. Um erro de cópia não apaga o último backup válido.

## Testar restauração sem tocar na produção

Baixe uma cópia pelo canal autenticado do bucket. Em uma máquina isolada, confira o SHA-256 do arquivo com o metadado `sha256` do objeto. Crie um banco descartável, confirme que está apontando para o servidor de teste e importe com:

```sh
set -o pipefail
age -d -i /local-seguro/rebeca-backup.key backup.sql.gz.age \
  | gzip -dc \
  | mariadb --defaults-file=/local-seguro/conexao-mysql-teste.cnf rebeca_restore_qa
```

Não restaure sobre produção para testar. Confirme contagens e trilhas de referência do banco restaurado. Se precisar de retenção automática, defina antes a política de recuperação e só então configure uma regra de lifecycle **nesse bucket privado** e no prefixo `database/rebeca/`.

Referências: [R2 privado e público](https://developers.cloudflare.com/r2/buckets/public-buckets/), [agendamento Laravel](https://laravel.com/docs/12.x/scheduling) e [mariadb-dump](https://mariadb.com/docs/server/clients-and-utilities/backup-restore-and-import-clients/mariadb-dump).
