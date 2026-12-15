# Arquitetura

A China Park Voucher API segue a convenção MVC do Laravel, com controllers versionados na pasta `app/Http/Controllers/Api/V1` e modelos Eloquent responsáveis por mapear as tabelas principais (`vouchers`, `vouchers_moviments`, `logs` e `users`).【F:app/Http/Controllers/Api/V1/VoucherController.php†L5-L16】【F:app/Models/Voucher.php†L7-L24】

## Camadas principais

### Controllers

- **AuthController** — gerencia autenticação via Laravel Sanctum (login, logout, revogação global e consulta de perfil).【F:app/Http/Controllers/AuthController.php†L11-L78】
- **VoucherController** — concentra todo o ciclo de vida do voucher (CRUD, ativação, validação, cancelamento, expiração em lote). Usa transações para sincronizar voucher e movimento antes de responder.【F:app/Http/Controllers/Api/V1/VoucherController.php†L39-L380】
- **VouchersMovimentsController** — expõe consulta aos movimentos históricos de cada voucher e possui endpoints auxiliares para futuras integrações.【F:app/Http/Controllers/Api/V1/VouchersMovimentsController.php†L7-L74】
- **UsersController** — CRUD de usuários administrativos/operacionais, incluindo re-hash automático da senha quando alterada.【F:app/Http/Controllers/Api/V1/UsersController.php†L29-L83】
- **LogsController** — API de auditoria para registrar ações relevantes ligadas a usuários e vouchers.【F:app/Http/Controllers/Api/V1/LogsController.php†L12-L48】

### Requests (validações)

As classes `FormRequest` isolam regras de validação para cada transição crítica:
- `ActivateVoucherRequest` valida o campo `activated_at` e garante que o status opcional seja `activated`.【F:app/Http/Requests/ActivateVoucherRequest.php†L21-L28】
- `ValidateVoucherRequest` aceita apenas a data opcional de ativação, mantendo a lógica de validação dentro do controller.【F:app/Http/Requests/ValidateVoucherRequest.php†L21-L27】
- `CancelVoucherRequest` exige `cancel_reason` e aceita `canceled_at` opcional, evitando cancelamentos sem justificativa.【F:app/Http/Requests/CancelVoucherRequest.php†L20-L27】
- `expiredVoucherRequest` confere a chave da automação de expiração.【F:app/Http/Requests/ExpiredVoucherRequest.php†L7-L26】

### Middleware

- A política de CORS é configurada via `config/cors.php`, utilizando as variáveis `CORS_ALLOWED_ORIGINS` e `CORS_ALLOWED_ORIGINS_PATTERNS` do `.env` para definir origens confiáveis.【F:config/cors.php†L1-L34】
- `EnsureRole` e `EnsureUserIsAdmin` garantem que apenas papéis autorizados acessem rotas específicas, retornando códigos HTTP adequados quando a verificação falha.【F:app/Http/Middleware/EnsureRole.php†L9-L32】【F:app/Http/Middleware/EnsureUserIsAdmin.php†L9-L29】

### Modelos Eloquent

- `Voucher` mapeia a tabela principal com campos controlados (`voucher_id`, `client_name`, `status`, etc.) e desativa timestamps automáticos em favor de campos personalizados.【F:app/Models/Voucher.php†L13-L24】
- `VouchersMoviments` guarda o histórico de mudanças de status, incluindo autores e carimbos temporais para cada transição.【F:app/Models/VouchersMoviments.php†L8-L23】
- `Logs` registra eventos de auditoria com mensagem livre e vínculo opcional ao voucher.【F:app/Models/logs.php†L13-L24】
- `User` estende `Authenticatable`, expõe `role` para os middlewares e usa cast `hashed` para a senha.【F:app/Models/User.php†L8-L33】

## Fluxo de rotas

As rotas são versionadas em `routes/api/v1/vouchers.php` e organizadas em grupos por contexto:
- Rotas públicas (`/login`, `/expired`).
- Rotas autenticadas (`auth:sanctum`) com subgrupos por papel (`admin`, `operator`).【F:routes/api/v1/vouchers.php†L14-L90】

## Processamento transacional

Operações que alteram o estado do voucher executam dentro de `DB::transaction`, bloqueando registros com `lockForUpdate()` para evitar concorrência e garantir que o movimento associado seja atualizado no mesmo ciclo. Isso vale para criação, ativação, validação, cancelamento e expiração automática.【F:app/Http/Controllers/Api/V1/VoucherController.php†L63-L380】

## Dependências e scripts

O projeto depende de Laravel 12, Sanctum e PHPUnit para testes. Scripts Composer automatizam tarefas frequentes (`setup`, `dev`, `test`) para padronizar o ambiente de desenvolvimento.【F:composer.json†L8-L49】

## Estrutura de dados

Embora o repositório não contenha todas as migrações, os campos utilizados pelos modelos indicam os requisitos mínimos das tabelas:
- `vouchers`: `id`, `voucher_id`, `client_name`, `voucher_type`, `status`, `created_by`, `validated_by`, `activated_by`, `expired_at`, `expired_checked_at`, `voucher_reference`.
- `vouchers_moviments`: `id`, `voucher_id`, `status`, colunas para cada transição (`validated_*`, `activated_*`, `used_*`, `canceled_*`, `expired_checked_at`).
- `logs`: `id`, `type`, `user`, `user_id`, `voucher_id`, `message`, `created_at`.
- `users`: `id`, `name`, `status`, `login` (único), `password`, `role`, `remember_token`, timestamps.

Use essas definições como referência ao criar migrações personalizadas ou integrar a API a um banco legado.
