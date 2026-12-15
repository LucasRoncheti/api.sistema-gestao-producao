# Exemplos de uso

Este guia demonstra um fluxo típico para operar a China Park Voucher API em ambiente local.

## 1. Preparar dados iniciais

Crie um usuário administrador diretamente no banco (via seed, migration manual ou console `tinker`). O modelo `User` aceita os campos `name`, `login`, `password` e `role`. O atributo `password` é automaticamente hasheado graças ao cast configurado.【F:app/Models/User.php†L8-L33】

Exemplo usando `artisan tinker`:
```php
$user = App\Models\User::create([
    'name' => 'Administrador',
    'login' => 'admin',
    'password' => 'secret',
    'role' => 'admin',
]);
```

## 2. Autenticar e obter token

Faça uma requisição `POST /api/v1/login` informando `login` e `password`. Guarde o `access_token` retornado.【F:app/Http/Controllers/AuthController.php†L15-L44】

```bash
curl -X POST http://localhost:8000/api/v1/login \
  -H 'Content-Type: application/json' \
  -d '{"login": "admin", "password": "secret"}'
```

## 3. Criar um voucher

Com o token em mãos, crie um voucher com `POST /api/v1/vouchers` (rota restrita a `admin`). Informe dados do cliente, tipo e data de expiração. O controlador cria o registro do voucher e o movimento inicial `created` dentro da mesma transação.【F:app/Http/Controllers/Api/V1/VoucherController.php†L39-L118】

```bash
curl -X POST http://localhost:8000/api/v1/vouchers \
  -H 'Authorization: Bearer <TOKEN>' \
  -H 'Content-Type: application/json' \
  -d '{
    "client_name": "João Silva",
    "voucher_type": "value",
    "created_by": 1,
    "expired_at": "2025-01-31T23:59:59",
    "voucher_reference": "pedido-123"
  }'
```

## 4. Ativar o voucher

Para liberar o voucher ao cliente, use `PATCH /api/v1/vouchers/{id}/activate`. A operação bloqueia o registro para evitar condições de corrida e atualiza tanto o voucher quanto o movimento para `activated`.【F:app/Http/Controllers/Api/V1/VoucherController.php†L169-L207】

```bash
curl -X PATCH http://localhost:8000/api/v1/vouchers/1/activate \
  -H 'Authorization: Bearer <TOKEN>' \
  -H 'Content-Type: application/json'
```

## 5. Validar o voucher na portaria

Operadores podem validar vouchers por meio do identificador público `voucher_id`: `PATCH /api/v1/vouchers/{voucher_id}/validate`. O método garante que apenas vouchers `active` sejam marcados como `validated`.【F:app/Http/Controllers/Api/V1/VoucherController.php†L209-L260】

```bash
curl -X PATCH http://localhost:8000/api/v1/vouchers/CPH2501011234/validate \
  -H 'Authorization: Bearer <TOKEN_OPERATOR>' \
  -H 'Content-Type: application/json'
```

## 6. Cancelar em caso de erro

Se necessário, cancele o voucher com `PATCH /api/v1/vouchers/{id}/cancel`, informando o motivo. A ação é limitada a administradores e atualiza o movimento correspondente com carimbo de data/hora e `cancel_reason`.【F:app/Http/Controllers/Api/V1/VoucherController.php†L262-L315】

```bash
curl -X PATCH http://localhost:8000/api/v1/vouchers/1/cancel \
  -H 'Authorization: Bearer <TOKEN>' \
  -H 'Content-Type: application/json' \
  -d '{"cancel_reason": "Solicitação do cliente"}'
```

## 7. Registrar eventos manuais (opcional)

Para manter a trilha de auditoria, registre ações relevantes em `/api/v1/logs` com o tipo apropriado (`login`, `criacao`, `liberacao`, `validacao` ou `cancelamento`).【F:app/Http/Controllers/Api/V1/LogsController.php†L35-L48】

```bash
curl -X POST http://localhost:8000/api/v1/logs \
  -H 'Authorization: Bearer <TOKEN>' \
  -H 'Content-Type: application/json' \
  -d '{
    "type": "validacao",
    "user": "Operador",
    "user_id": 5,
    "voucher_id": "CPH2501011234",
    "message": "Validado na catraca"
  }'
```

## 8. Automatizar expiração

Agende uma chamada segura para `POST /api/v1/expired` (por exemplo, via cron). A requisição precisa incluir o mesmo valor de `EXPIRED_KEY` definido no `.env`. O processo percorre vouchers vencidos, atualiza o status para `expired` e devolve estatísticas do lote.【F:app/Http/Controllers/Api/V1/VoucherController.php†L318-L380】

```bash
curl -X POST http://localhost:8000/api/v1/expired \
  -H 'Content-Type: application/json' \
  -d '{"key": "<EXPIRED_KEY>"}'
```
