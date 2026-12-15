# API v1

Base: `/api/v1`. A fonte definitiva das rotas é
`routes/api/v1/routes.php`.

## Autenticação

- `POST /login`: login por usuário e senha.
- `POST /operator-pin-login`: login rápido do operador.
- `GET /me`, `POST /logout` e `POST /logout-all`: sessão autenticada.

A aplicação web usa o cookie HttpOnly `access_token`; clientes externos podem
usar o token Sanctum conforme o ambiente.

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
