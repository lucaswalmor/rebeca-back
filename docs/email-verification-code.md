# Confirmação de e-mail por código

Backend e frontend usam branches `feature/email-verification-code`. O backend parte da atualização de auditoria; não foram aplicadas migrations em produção.

- Novo cadastro e login de conta com `email_verified_at` vazio retornam uma sessão restrita e iniciam o envio do código pelo mailer Resend. A conta já verificada recebe a sessão normal.
- A sessão restrita vale 30 minutos e só autentica os POSTs de confirmação, reenvio, correção e saída. Ela não equivale a login nas demais rotas.
- O código tem seis dígitos, vale 10 minutos e é consumido no primeiro aceite. O banco guarda apenas o HMAC, com nonce e chave da aplicação. A tentativa errada é contabilizada em transação e não confirma o e-mail.
- Cinco tentativas por código, pelo menos 60 segundos entre envios e até cinco envios por usuário por hora. A confirmação revoga as sessões restritas e entrega o token normal. Corrigir o endereço exige a senha atual, e o endereço só muda quando o código recebido na nova caixa é confirmado.
- O cadastro existente por link não é removido; com o recurso desligado, o comportamento anterior continua. Quando ativado, novos cadastros recebem código em vez de disparar também o link.
- Não há e-mail real nos testes. A entrega real, remetente e DNS do Resend precisam ser conferidos em homologação com uma caixa de teste.

## Homologação e ativação

1. Use banco isolado e aplique as migrations pendentes do backend. A migration do código só cria uma tabela; não altera o estado de e-mail das contas existentes.
2. Ative `EMAIL_CODE_VERIFICATION_ENABLED=true` no backend de homologação, com `APP_KEY` persistente e o Resend configurado.
3. Aponte a build do frontend para esta API usando `VITE_API_BASE_URL`. Na build **de homologação**, defina `VITE_MAINTENANCE_MODE=false` para abrir o app. Sem a variável, a tela de manutenção atual permanece.
4. Confira cadastro novo, login antigo não confirmado e login de uma conta já confirmada. Só depois coordene a ativação dos dois lados em produção. Conta já conectada não é derrubada por este lançamento; a checagem entra no próximo login.

A exigência de senha atual para a troca de **senha** nas configurações é uma tarefa separada. Ela não foi alterada por este recurso.
