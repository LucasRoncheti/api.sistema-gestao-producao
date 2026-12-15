# API v1

Base: `/api/v1`. A fonte definitiva das rotas é
`routes/api/v1/routes.php`.

## Autenticação

- `POST /login`: login por usuário e senha.
- `POST /operator-pin-login`: login rápido do operador.
- `GET /me`, `POST /logout` e `POST /logout-all`: sessão autenticada.

A aplicação web usa o cookie HttpOnly `access_token`; clientes externos podem
usar o token Sanctum conforme o ambiente.

## Manual de uso por perfil

| Endpoint | Perfis autorizados |
| --- | --- |
| `GET /api/v1/manual/administracao` | `admin` |
| `GET /api/v1/manual/operacao` | `operator` |
| `GET /api/v1/manual/painel` | `admin`, `painel` |

A API responde com `data`, uma lista de assuntos do guia autorizado. O login via Sanctum é obrigatório. Uma conta de outro perfil recebe `403` sem o catálogo. Os arquivos em `resources/manual/` retornam o texto somente quando carregados pela aplicação, e o diretório bloqueia acesso direto no Apache. As respostas usam `Cache-Control: private, no-store`. Atualizações de uso entram no catálogo do perfil correspondente na mesma entrega da mudança.

## Endpoints adicionados em 23/07/2026

Todos os endpoints abaixo, exceto a conclusão operacional já existente, exigem
`auth:sanctum` e perfil `admin`.

### Relatório de saída

`GET /dashboard/production-output?days=30`

`days` é opcional e aceita somente `7`, `15`, `30` ou `90`; o padrão é 30.
A resposta contém:

- `period`: dias e datas inicial/final;
- `summary`: unidades, tipos de produto e itens concluídos;
- `items`: nome, identificador externo, quantidade e contagem por produto;
- `daily`: quantidade produzida para cada dia do intervalo;
- `meta.generated_at`: data de geração.

São considerados produtos com `product_status = done`, não removidos, cuja
última conclusão em `stages_logs` esteja no período.

### Itens do checklist

- `POST /stages/{stage}/checklist-items`
  - payload: `description` obrigatória, string, até 255 caracteres;
  - cria o item no final da lista e retorna `201`.
- `PATCH /stages/{stage}/checklist-items/{checklistItem}/check`
  - payload: `is_checked` booleano obrigatório;
  - altera a sinalização administrativa do item.
- `DELETE /stages/{stage}/checklist-items/{checklistItem}`
  - exclui um item pertencente à etapa ativa.

### Concluir etapa com checklist

`POST /production/products/stop`

Quando a etapa atual possui perguntas, o payload operacional deve acrescentar:

```json
{
  "completion_checklist": [
    { "item_id": 10, "answer": true },
    { "item_id": 11, "answer": false }
  ],
  "checklist_observations": "Observação opcional"
}
```

Todos os IDs da etapa devem aparecer uma única vez. A observação aceita até
2.000 caracteres. Etapas sem perguntas não exigem esses campos.

### Consultar checklist concluído

`GET /admin/stage-logs/{stageLog}/checklist`

Retorna etapa, operador, observação, data e respostas preservadas. Quando o log
não possui submissão, responde com sucesso e `data: null`.

## Outros grupos

- pedidos/produtos: `/orders*`, `/products*`;
- produção: `/production/*`;
- etapas e filas: `/stages`, `/stage-queues*`;
- dashboard: `/dashboard/production`;
- painel de fábrica: `/factory-panel/*`;
- etiquetas: `/labels/*` e `/electron/print-queue/labels*`;
- usuários e logs: `/users*`, `/logs*`;
- suporte: `/support-users`, `/support-widget/identity`.

Consulte a documentação de módulos em
`../../app.producao.linea/docs/modules/README.md` para regras e arquivos.


## Previsão de entrega na produção

A previsão é uma data de calendário no formato `YYYY-MM-DD`, persistida em `orders.expected_delivery_date`. Os itens herdam a data do pedido. O lançamento aceita uma data opcional e grava a previsão na mesma transação que coloca o pedido em produção. Omitir o campo mantém a data anterior. Enviar `null` apaga a previsão.

| Método e rota | Perfil | Contrato |
|---|---|---|
| `PATCH /api/v1/orders/{orderId}/start-production` | `admin` | Aceita `expected_delivery_date` junto aos campos de produção. |
| `PATCH /api/v1/orders/{orderId}/delivery-date` | `admin` | Recebe `{"expected_delivery_date":"2026-12-09"}` ou a chave com valor `null`. Aceita pedidos pendentes e em produção. Responde com `delivery_deadline`. |
| `GET /api/v1/admin/orders` | `admin` | Lista os pedidos com a data armazenada e `delivery_deadline`. |
| `GET /api/v1/production/deadline-settings` | `admin` | Lê os limites globais. |
| `PUT /api/v1/production/deadline-settings` | `admin` | Recebe `{"warning_starts_day":-1,"late_starts_day":0}`. Os limites são inteiros entre -365 e 365, com laranja antes do vermelho. |

O objeto `delivery_deadline` tem as chaves `date` (data ou `null`) e `status` (`on_time`, `warning`, `late`, `unscheduled` ou `null`). A API calcula o status em dias corridos, pela data de São Paulo. O dia previsto corresponde a `0`. Os limites são inclusivos e o vermelho prevalece a partir do seu limite. Pedidos sem previsão em produção recebem `unscheduled`. Nos registros fora da produção ativa, o status pode ser `null`. A listagem antiga `GET /api/v1/orders` preserva seu contrato.

O dashboard administrativo inclui a previsão nos itens de `pipeline[].products[]` e nas abas de acompanhamento. A fila do operador inclui a previsão em `GET /api/v1/production/dashboard` e a visão **Todos os pedidos** recebe a previsão por pedido em `GET /api/v1/production/orders-summary`. O telão recebe a previsão nos itens de `GET /api/v1/factory-panel/items` e no resumo por pedido de `GET /api/v1/factory-panel/orders`.

Execute `php artisan migrate` antes de publicar o frontend. A migration `2026_12_01_130000_add_production_delivery_deadlines` acrescenta a coluna nullable e inicializa a configuração global com laranja em `-1` e vermelho em `0`. O `DatabaseSeeder` continua usando `DemoDataSeeder` apenas em `local` e `testing`. Os exemplos de previsão são preenchidos em três pedidos pendentes, sem alterar os limites configurados. Em instalações novas, as migrations anteriores também preparam o código de barras alfanumérico usado pelos usuários de demonstração.

A regra e a integração podem ser verificadas com `php artisan test --filter=ProductionDeliveryDeadlineTest`. O teste de seeder roda com `php artisan test --filter=DemoDataSeederTest`.
