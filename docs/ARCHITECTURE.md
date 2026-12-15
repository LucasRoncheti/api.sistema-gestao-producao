# Arquitetura da API

## Visão geral

A API Laravel 12 recebe requisições em `routes/api.php`, que inclui
`routes/api/v1/routes.php` sob o prefixo `/api/v1`. Controllers versionados
coordenam validação e resposta; Services concentram regras maiores; Models
Eloquent representam o schema mantido em `database/migrations`.

## Camadas

- `app/Http/Controllers/Api/V1`: autenticação, pedidos, produtos, produção,
  etapas/filas, usuários, logs, etiquetas, dashboards, painel e suporte.
- `app/Http/Requests`: validações dedicadas, incluindo relatório de saída e
  manutenção dos checklists.
- `app/Http/Resources`: contratos dos dashboards e painel de fábrica.
- `app/Services`: sincronização/cancelamento de pedidos, relatórios, painel,
  etiquetas e fila Electron.
- `app/Models`: pedidos, produtos, execução, filas, usuários, checklists e
  auditoria.
- `tests/Feature` e `tests/Unit`: suíte PHPUnit.

## Autenticação e autorização

`AuthController` cria tokens Sanctum e os envia no cookie `access_token`.
`BearerFromCookie` disponibiliza o token ao Sanctum. `EnsureRole` e
`EnsureUserIsAdmin` aplicam os perfis `admin`, `operator` e `painel`.

As novas rotas de relatório, manutenção de checklist e consulta histórica estão
dentro de `auth:sanctum` e `role:admin`. A conclusão operacional autenticada usa
`POST /api/v1/production/products/stop`. Existem ainda rotas operacionais
duplicadas fora do grupo autenticado; essa exposição é um risco conhecido e
deve ser revisada antes de ampliar o módulo.

## Checklists de conclusão

`StageChecklistItem` define perguntas ordenadas por etapa. Quando a etapa atual
possui perguntas, `ProductController::stop` valida todas as respostas e grava
`StageChecklistSubmission`, `StageChecklistResponse` e a conclusão de
`Stage_log` na mesma transação. Cada resposta preserva
`description_snapshot`, mantendo o histórico mesmo se a pergunta for excluída.

## Relatório de saída

`ProductionOutputReportService` considera produtos `done`, não removidos, pela
data máxima de `stopped_at` em `stages_logs`. O agrupamento usa
`external_product_id` quando disponível ou a descrição normalizada. A resposta
inclui período, resumo, ranking/detalhamento e série diária.

## Dados e integrações

O schema completo está documentado no frontend irmão em
`../../app.producao.linea/docs/database.md`. Integrações verificadas: VHSYS,
widget de suporte, consumidor Electron de etiquetas e
`spatie/laravel-backup`.
