# Documentação da API

A China Park Voucher API expõe endpoints REST versionados sob `/api/v1`. A autenticação utiliza Laravel Sanctum com tokens Bearer e as rotas protegidas aplicam middleware de papéis (`role:admin` ou `role:operator`).【F:routes/api/v1/vouchers.php†L14-L90】【F:app/Http/Controllers/AuthController.php†L11-L78】

## Convenções gerais

- **Autenticação**: envie o header `Authorization: Bearer <token>` em todas as rotas protegidas.
- **Formato**: todas as respostas são JSON; erros seguem o padrão `{ "message": "..." }` com os códigos HTTP apropriados.
- **Paginação**: listagens de vouchers e usuários retornam dados paginados (padrão `per_page=40`), aceitando filtros de busca via query string.

## Endpoints públicos

### `POST /api/v1/login`
Autentica um usuário e gera um token Sanctum.

**Body**
```json
{
  "login": "admin",
  "password": "secret"
}
```

**Response 200**
```json
{
  "token_type": "Bearer",
  "access_token": "...",
  "user": {
    "id": 1,
    "name": "Administrador",
    "login": "admin",
    "role": "admin"
  }
}
```

**Erros**
- `401 Unauthorized` — credenciais inválidas.【F:app/Http/Controllers/AuthController.php†L15-L44】

### `POST /api/v1/expired`
Processa vouchers vencidos usando uma API key compartilhada.

**Body**
```json
{
  "key": "<EXPIRED_KEY>"
}
```

**Response 200**
```json
{
  "message": "Ok",
  "total_processados": 12,
  "total_atualizados": 7,
  "ja_expirados": 4,
  "sem_movement": 1,
  "ids_atualizados": [
    { "id": 10, "voucher_id": "CPH2501011234" }
  ]
}
```

**Erros**
- `403 Forbidden` — chave incorreta.
- `404 Not Found` — nenhum voucher elegível encontrado.【F:app/Http/Controllers/Api/V1/VoucherController.php†L318-L380】

## Endpoints autenticados (`auth:sanctum`)

### Perfil e sessão

| Método | Rota                 | Papel | Descrição |
|--------|----------------------|-------|-----------|
| GET    | `/api/v1/me`         | qualquer | Retorna o usuário autenticado atual.【F:app/Http/Controllers/AuthController.php†L48-L59】|
| POST   | `/api/v1/logout`     | qualquer | Revoga o token atual.【F:app/Http/Controllers/AuthController.php†L61-L69】|
| POST   | `/api/v1/logout-all` | qualquer | Revoga todos os tokens do usuário.【F:app/Http/Controllers/AuthController.php†L71-L78】|

### Vouchers

| Método                    | Rota                                   | Papel          | Descrição |
|---------------------------|----------------------------------------|----------------|-----------|
| GET                       | `/api/v1/vouchers`                     | admin,operator | Lista vouchers com busca (`search`), filtro de status e paginação (`per_page`, padrão 40).【F:app/Http/Controllers/Api/V1/VoucherController.php†L21-L65】|
| GET                       | `/api/v1/vouchers/{id}`                | admin,operator | Busca um voucher pelo `voucher_id` público, retornando 404 se não existir.【F:app/Http/Controllers/Api/V1/VoucherController.php†L67-L86】|
| POST                      | `/api/v1/vouchers`                     | admin          | Cria um novo voucher e o movimento inicial `created`.【F:app/Http/Controllers/Api/V1/VoucherController.php†L39-L118】|
| PUT/PATCH                 | `/api/v1/vouchers/{id}`                | admin          | Atualiza campos editáveis (ex.: `client_name`).【F:app/Http/Controllers/Api/V1/VoucherController.php†L120-L167】|
| PUT/PATCH                 | `/api/v1/vouchers/{id}/activate`       | admin          | Transita o voucher de `pending` para `active` e registra o movimento `activated`.【F:app/Http/Controllers/Api/V1/VoucherController.php†L169-L207】|
| PUT/PATCH                 | `/api/v1/vouchers/{voucher_id}/validate` | admin,operator | Marca o voucher como `validated` usando o código público (`voucher_id`).【F:app/Http/Controllers/Api/V1/VoucherController.php†L209-L260】|
| PUT/PATCH                 | `/api/v1/vouchers/{id}/cancel`         | admin          | Cancela o voucher com motivo obrigatório e atualiza o movimento correspondente.【F:app/Http/Controllers/Api/V1/VoucherController.php†L262-L315】|
| GET                       | `/api/v1/vouchersKey/{voucher_key}`    | público        | Retorna um voucher usando a chave pública `voucher_key` (sem autenticação).【F:routes/api/v1/vouchers.php†L14-L25】【F:app/Http/Controllers/Api/V1/VoucherController.php†L88-L140】|
| GET                       | `/api/v1/vouchers/stats/summary`       | admin          | Retorna contagens agregadas de vouchers (ativos, válidos, cancelados).【F:routes/api/v1/vouchers.php†L57-L70】【F:app/Http/Controllers/Api/V1/VoucherController.php†L382-L423】|
| GET                       | `/api/v1/vouchers/stats/monthly`       | admin          | Retorna estatísticas mensais de criação e status de vouchers.【F:routes/api/v1/vouchers.php†L57-L70】【F:app/Http/Controllers/Api/V1/VoucherController.php†L425-L468】|

**Regras de payload**
- `POST /vouchers`
  ```json
  {
    "client_name": "Fulano",
    "voucher_type": "value", // value | hosp | day_use
    "created_by": 3,
    "validated_by": null,
    "expired_at": "2025-01-31T23:59:59",
    "voucher_reference": "pedido-123"
  }
  ```
- `PATCH /vouchers/{id}` aceita campos opcionais como `client_name`.
- `PATCH /vouchers/{id}/activate` aceita opcionalmente `activated_at` e valida `status = activated` se informado.【F:app/Http/Requests/ActivateVoucherRequest.php†L21-L28】
- `PATCH /vouchers/{voucher_id}/validate` aceita `activated_at` (opcional).【F:app/Http/Requests/ValidateVoucherRequest.php†L21-L27】
- `PATCH /vouchers/{id}/cancel` exige `cancel_reason` (string até 200 caracteres).【F:app/Http/Requests/CancelVoucherRequest.php†L20-L27】

### Movimentações de voucher

| Método | Rota                                   | Papel          | Descrição |
|--------|----------------------------------------|----------------|-----------|
| GET    | `/api/v1/vouchers_moviments`           | admin,operator | Lista todos os movimentos registrados.【F:app/Http/Controllers/Api/V1/VouchersMovimentsController.php†L7-L18】|
| GET    | `/api/v1/vouchers_moviments/{id}`      | admin,operator | Retorna um movimento específico.【F:app/Http/Controllers/Api/V1/VouchersMovimentsController.php†L20-L33】|

> **Nota:** o endpoint de criação direta de movimentos existe no controlador, mas ainda não está exposto nas rotas públicas.【F:app/Http/Controllers/Api/V1/VouchersMovimentsController.php†L35-L62】

### Logs de auditoria

| Método | Rota                      | Papel          | Descrição |
|--------|---------------------------|----------------|-----------|
| GET    | `/api/v1/logs`            | admin          | Lista todos os registros de log.【F:app/Http/Controllers/Api/V1/LogsController.php†L12-L16】【F:routes/api/v1/vouchers.php†L62-L69】|
| GET    | `/api/v1/logs/{id}`       | admin          | Detalha um log específico.【F:app/Http/Controllers/Api/V1/LogsController.php†L18-L33】|
| POST   | `/api/v1/logs`            | admin,operator | Armazena um novo log com tipo, usuário e mensagem associados.【F:app/Http/Controllers/Api/V1/LogsController.php†L35-L48】【F:routes/api/v1/vouchers.php†L46-L55】|

**Payload esperado**
```json
{
  "type": "login", // login|criacao|liberacao|validacao|cancelamento
  "user": "Operador",
  "user_id": 5,
  "voucher_id": "CPH2501011234",
  "message": "Validou voucher"
}
```

### Usuários (admin)

| Método | Rota                | Descrição |
|--------|---------------------|-----------|
| GET    | `/api/v1/users`     | Lista usuários com busca (`search`), filtro de papel (`role`) e paginação (`per_page`, padrão 40).【F:app/Http/Controllers/Api/V1/UsersController.php†L1-L43】|
| GET    | `/api/v1/users/{id}`| Retorna um usuário específico.【F:app/Http/Controllers/Api/V1/UsersController.php†L16-L27】|
| POST   | `/api/v1/users`     | Cria usuário com nome, login, senha numérica e papel opcional; rejeita logins duplicados.【F:app/Http/Controllers/Api/V1/UsersController.php†L45-L78】|
| PUT/PATCH | `/api/v1/users/{id}` | Atualiza dados, re-hash de senha quando informado e permite alterar status (`true/false`).【F:app/Http/Controllers/Api/V1/UsersController.php†L80-L138】|

**Payload de criação**
```json
{
  "name": "Operador",
  "login": "operador",
  "password": "1234",
  "role": "operator",
  "status": true
}
```

## Controle de acesso

- `role:admin,operator` permite acesso a ambos os perfis (ex.: leitura de vouchers e criação de logs).【F:routes/api/v1/vouchers.php†L40-L58】
- `role:admin` restringe operações sensíveis como criação/alteração de vouchers e gestão de usuários.【F:routes/api/v1/vouchers.php†L58-L86】
- O middleware `EnsureRole` interrompe a requisição com 401 ou 403 quando o usuário não atende aos requisitos do papel.【F:app/Http/Middleware/EnsureRole.php†L9-L32】

## Status de voucher

Os status percorridos pelo ciclo de vida incluem: `pending` (padrão na criação), `active`, `validated`, `canceled` e `expired`. As transições válidas são aplicadas dentro de transações para manter a consistência entre voucher e movimento associado.【F:app/Http/Controllers/Api/V1/VoucherController.php†L86-L315】
