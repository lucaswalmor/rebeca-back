# Correções da auditoria de segurança

Branch `fix/security-hardening`. Sem alteração no frontend, sem deploy e sem execução em produção. A validação local foi feita com SQLite isolado, pagamentos e mensagens de e-mail simulados. Não comprova entrega real pelo Resend, comportamento do Traefik em produção nem o contrato da InfinitePay fora dos casos simulados.

## Resultado e pendência

`php artisan test`: 119 testes aprovados (552 asserções), sem falhas. O Nginx aceitou a configuração em `nginx -t`. As duas tags de imagem foram encontradas no Docker Hub; não foi feito build de imagem ou deploy.

A troca de senha do titular em PUT/PATCH ainda não exige `current_password`. O item foi separado por precisar de um campo novo no frontend; fazê-lo antes faria a tela atual receber 422. Quando as duas mudanças forem aprovadas juntas, a API deverá manter o token atual do titular e revogar os demais.

## Alterações por arquivo

| Arquivo | Mudança |
| --- | --- |
| `.env.example` | Exemplos de configuração para proxy, migrations, alertas e retenção. |
| `.dockerignore` | Exclui segredos, dependências locais, logs, SQL, anexos e testes do contexto. |
| `Dockerfile` | Imagens com tags fixadas, limites PHP e novo entrypoint. |
| `docker/entrypoint.sh` | Exige chave persistente; migrations controladas por configuração. |
| `docker/nginx.conf` | 5 MiB por padrão e exceções com limites por rota. |
| `docker/rebeca-fastcgi.conf` | Encaminha as rotas ao front controller PHP. |
| `app/Http/Controllers/AssinaturaController.php` | Confere valor e vínculo em todos os pedidos do webhook, com bloqueio de linha e rollback; remove seis handlers antigos sem chamadas. |
| `app/Http/Controllers/AuthController.php` | Apelido único na validação e eventos de login e sessão. |
| `app/Http/Controllers/UserController.php` | Busca determinística, atualização auditada e exclusão lógica transacional. |
| `app/Http/Controllers/PasswordResetController.php` | Registra conclusão da redefinição e revoga sessões sem gravar o token. |
| `app/Http/Controllers/AdminUserController.php` | Aplica mudanças de privilégios de forma transacional com bloqueio da conta-alvo. |
| `app/Http/Controllers/AdminAssinantesController.php` | Bloqueios transacionais, exclusão lógica e revogação centralizada. |
| `app/Http/Controllers/ChatController.php` | Bloqueio e desbloqueio de chat auditados na mesma transação. |
| `app/Http/Controllers/LiveController.php` | Resposta genérica em falha de emissão do token; não devolve a exceção. |
| `app/Http/Middleware/EnsureUserIsNotBlocked.php` | Usa a revogação auditada para tokens remanescentes. |
| `app/Http/Middleware/AuditSecurityFailures.php` | Audita falha do login, admin 403 e rejeições do webhook. |
| `app/Http/Middleware/TrustConfiguredProxies.php` | Processa IP/CIDR ou curinga e cabeçalhos do Traefik. |
| `app/Http/Requests/StoreUserRequest.php` | Aplica a regra de apelido na criação administrativa. |
| `app/Http/Requests/UpdateUserRequest.php` | Aplica a regra na atualização, ignorando a própria conta. |
| `app/Models/User.php` | Soft delete e revogação em lote com um registro e a quantidade. |
| `app/Providers/AppServiceProvider.php` | Liga observers de usuário e token do Sanctum. |
| `app/Observers/UserSecurityObserver.php` | Audita e-mail, senha, redefinição, privilégios, bloqueios e exclusão. |
| `app/Observers/AccessTokenSecurityObserver.php` | Audita emissão e revogação individual sem serializar o token. |
| `app/Rules/UniqueNickname.php` | Validação parametrizada que ignora maiúsculas/minúsculas; sem índice novo. |
| `app/Services/CreditService.php` | Audita crédito manual na transação financeira. |
| `app/Services/SecurityAudit.php` | Inserção, contexto de lista permitida, IP novo e alertas após commit. |
| `app/Mail/SecurityAuditAlert.php` | Define assunto e conteúdo do alerta. |
| `resources/views/emails/security-audit-alert.blade.php` | Texto do alerta sem credenciais nem dados de pagamento. |
| `app/Console/Commands/PruneSecurityAuditLogs.php` | Expurga vencidos por lote; tem modo de simulação. |
| `app/Console/Commands/ListDuplicateNicknames.php` | Lista apelidos e IDs duplicados; não altera contas. |
| `config/network.php` | Configuração de proxies que funciona com cache Laravel. |
| `config/security-audit.php` | Prazo e destinatário opcional de alertas. |
| `bootstrap/app.php` | Registra os middlewares. |
| `routes/api.php` | Corrige o comentário do retorno autenticado de checkout. |
| `database/migrations/2026_12_16_000001_create_security_audit_logs_table.php` | Cria o log, o histórico de IP administrativo por HMAC e `users.deleted_at`. |
| `tests/Feature/SecurityAuditTest.php` | Cobre eventos, segredos, destinatários, repetição e expurgo. |
| `tests/Feature/SecurityHardeningFollowupTest.php` | Cobre invariante dos sete modelos de pedido, apelidos e proxy. |
| `tests/Feature/LiveFeatureTest.php` | Confirma erro genérico quando o serviço de token não está configurado. |

## Operação em homologação

- `APP_KEY`: preserve o valor persistente atual; nunca gere outra chave ao reiniciar o container. Se faltar, o container encerra antes dos comandos.
- `RUN_MIGRATIONS=true` mantém a execução no start. Use `false` quando as migrations forem executadas em etapa separada.
- `TRUSTED_PROXIES`: prefira o IP do Traefik ou o CIDR da rede privada dedicada. Use `*` apenas se só o proxy puder alcançar o Nginx e o Traefik controlar os cabeçalhos encaminhados. Em homologação, confirme com requisição HTTPS pelo proxy que `request()->ip()` é o cliente e `request()->isSecure()` é verdadeiro. Não exponha uma rota de diagnóstico pública.
- `SECURITY_AUDIT_ALERT_EMAIL`: configure explicitamente a caixa de segurança. Sem endereço válido, os alertas vão aos admins ativos com e-mail verificado, excluindo o recém-promovido no próprio alerta. O mailer padrão continua sendo o configurado pela aplicação (Resend no ambiente de destino). Falhas de transporte não desfazem a operação já concluída; deixam um aviso sem detalhes do provedor.
- `SECURITY_AUDIT_RETENTION_DAYS=365`: confirme com `php artisan security-audit:prune --dry-run`; execute sem a flag para expurgar. Não há agendamento automático neste patch. O log não tem endpoint de alteração ou exclusão; o comando é a exceção deliberada de retenção. O histórico separado de IPs usa somente HMAC por usuário e permanece após o expurgo para não reemitir alertas de IP já conhecido.
- `php artisan users:list-duplicate-nicknames` lista conflitos preexistentes sem tocar nos dados. Resolva-os antes de decidir por um índice único; a validação sem índice não elimina corrida entre cadastros simultâneos. Apelidos e endereços de contas excluídas continuam reservados.
- A migration é aditiva: cria duas tabelas e adiciona uma coluna anulável a `users`. Não atualiza as contas existentes nem apaga registros relacionados. Verifique o tempo de DDL na cópia MySQL de homologação. Não rode rollback sem planejamento: ele remove logs e, ao retirar `deleted_at`, deixaria as contas logicamente excluídas visíveis novamente.
- O campo `user_agent` grava a família do cliente, não o cabeçalho cru, que é entrada livre e poderia conter segredos. O IP e os IDs são restritos ao banco de auditoria. Os eventos de token referem-se aos tokens de sessão Sanctum, não ao código de redefinição nem ao JWT LiveKit.

### Limites de upload

| Rota | Validação por arquivo | Nginx (requisição inteira) |
| --- | --- | ---: |
| Demais rotas | Sem exceção | 5 MiB |
| `/api/posts/{id}/media` | imagem 20 MiB, vídeo 100 MiB | 2016 MiB |
| `/api/chat/broadcast` | dez imagens de até 25 MiB ou vídeos de até 100 MiB; áudio de até 10 MiB | 1024 MiB |
| `/api/chat/conversations/{id}/messages` | imagem 25 MiB, áudio 10 MiB, vídeo 100 MiB | 104 MiB |
| `/api/users/{id}/upload-welcome-media` | imagem 25 MiB, áudio 10 MiB, vídeo 100 MiB | 104 MiB |
| `/api/users/{id}/upload-avatar` | 2 MiB | 3 MiB |
| `/api/users/{id}/upload-banner` | 5 MiB | 6 MiB |
| `/api/users/{id}/upload-chat-wallpaper` | 8 MiB | 9 MiB |

PHP limita cada arquivo a 100 MiB, com o limite efetivo preexistente de 20 arquivos por requisição. O maior lote efetivo de posts é 20 × 100 MiB + 16 MiB de margem multipart; por isso `post_max_size=2016M`. O Laravel ainda valida o máximo nominal de 50 arquivos, mas isso não aumenta o limite de 20 arquivos no PHP.

### Contrato observado de `payment_check`

O código envia `handle`, `order_nsu`, `transaction_nsu` e `slug` para a URL configurada. No webhook, exige HTTP bem-sucedido, `success` e `paid` booleanos verdadeiros, além de `amount`, `paid_amount`, `installments` e `capture_method` consistentes com o evento. Compara `amount` em centavos com o valor persistido do pedido. Compara `order_nsu` e `transaction_nsu` retornados quando presentes. Usa o comprovante informado pela consulta, se existir. O retorno autenticado do checkout mantém seu contrato preexistente. A confirmar com a InfinitePay: presença garantida dos identificadores e URL do comprovante, tipos retornados e comportamento por método de pagamento. Não foram feitas chamadas reais.
