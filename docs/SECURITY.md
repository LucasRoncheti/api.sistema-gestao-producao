# Segurança

Esta seção resume os mecanismos de proteção da China Park Voucher API e aponta recomendações para ambientes de produção.

## Autenticação e autorização

- A autenticação usa Laravel Sanctum; tokens são emitidos via `POST /api/v1/login` e revogados com `/logout` ou `/logout-all`.【F:app/Http/Controllers/AuthController.php†L11-L78】
- Perfis (`admin`, `operator`) são verificados pelo middleware `EnsureRole`, que retorna `401` para usuários não autenticados e `403` para papéis insuficientes.【F:app/Http/Middleware/EnsureRole.php†L9-L32】【F:routes/api/v1/vouchers.php†L40-L86】
- Limite o escopo de tokens emitidos para operadores usando o array de habilidades definido no login (`['vouchers:read']`).【F:app/Http/Controllers/AuthController.php†L37-L44】

## Proteção de dados

- Senhas são armazenadas com hash automático graças ao cast `hashed` do modelo `User`. Nenhuma senha em texto puro é persistida.【F:app/Models/User.php†L8-L33】
- Controllers validam payloads com `FormRequest`, reduzindo o risco de dados malformados e injection em campos críticos.【F:app/Http/Requests/ActivateVoucherRequest.php†L21-L28】【F:app/Http/Requests/CancelVoucherRequest.php†L20-L27】
- Operações sensíveis bloqueiam registros com `lockForUpdate()` dentro de transações, evitando condições de corrida e atualizações parciais em vouchers e movimentos.【F:app/Http/Controllers/Api/V1/VoucherController.php†L67-L315】

## Comunicação

- O CORS é configurado em `config/cors.php` e lê `CORS_ALLOWED_ORIGINS`/`CORS_ALLOWED_ORIGINS_PATTERNS` do `.env`; defina apenas domínios confiáveis antes de ir para produção.【F:config/cors.php†L1-L34】
- Sempre sirva a API atrás de HTTPS. Configure proxies ou load balancers para remover headers inseguros.

## Expiração automática

- O endpoint `/api/v1/expired` exige a variável de ambiente `EXPIRED_KEY`. Use um valor forte, rotacione periodicamente e restrinja o acesso IP quando possível.【F:app/Http/Controllers/Api/V1/VoucherController.php†L323-L336】
- Execute a rotina a partir de um job scheduler seguro (por exemplo, cron com credenciais mínimas) e registre o resultado para auditoria.

## Logs e auditoria

- Utilize o endpoint `/api/v1/logs` para registrar operações relevantes (login, criação, liberação, validação, cancelamento). Combine com o log Laravel (`storage/logs/laravel.log`) para rastrear incidentes.【F:app/Http/Controllers/Api/V1/LogsController.php†L35-L48】
- As tabelas `vouchers_moviments` e `logs` funcionam como trilha de auditoria dos status dos vouchers e ações de usuários.

## Recomendações adicionais

- **Rate limiting**: habilite `throttle` middleware nas rotas públicas (`/login`, `/expired`) para mitigar ataques de força bruta.
- **Revisão de permissões**: evite usar o role `admin` para operações rotineiras; crie perfis específicos conforme necessário.
- **Segurança de segredos**: armazene `APP_KEY`, `EXPIRED_KEY` e credenciais de banco em um cofre de segredos (Vault, AWS Secrets Manager, etc.).
- **Testes e atualizações**: execute `composer audit` e mantenha dependências atualizadas para corrigir CVEs conhecidas.
