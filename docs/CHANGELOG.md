# Changelog

## 14/12/2026 — manuais do app 2.0.0

- Catálogos separados para administração, operadores e painel da fábrica, servidos por rotas autenticadas em `/api/v1/manual/`.
- A API verifica o perfil antes de entregar o texto. Uma conta de operador que solicita o guia administrativo recebe `403`.
- Os catálogos ficam em `resources/manual/` e são entregues com `Cache-Control: private, no-store`. A atualização acompanha o código e dispensa migração de banco.
- Testes cobrem acesso sem sessão, permissões de cada perfil e cabeçalhos de cache.

## 23/07/2026 — checklist e saída da produção

### Adicionado

- relatório administrativo `GET /api/v1/dashboard/production-output`;
- `ProductionOutputReportRequest` e `ProductionOutputReportService`;
- manutenção administrativa de perguntas por etapa;
- persistência de submissões e respostas do checklist na conclusão;
- consulta administrativa do checklist pelo log da etapa;
- migrations das três tabelas de checklist;
- `StageChecklistItemsSeeder` com etapas equivalentes e operação idempotente;
- testes de relatório, cadastro, seed, conclusão e consulta histórica.

### Regra alterada

Ao concluir uma etapa com perguntas configuradas, todas as respostas Sim/Não
passam a ser obrigatórias. Checklist, respostas e finalização do log são
gravados na mesma transação. Etapas sem perguntas mantêm o comportamento
anterior.

## Histórico anterior relevante

- autenticação por PIN com rate limiting;
- sincronização/atualização de pedidos VHSYS;
- painel de fábrica e perfil `painel`;
- cancelamento de pedidos;
- etiquetas por pedido e fila Electron;
- melhorias nos cálculos do dashboard.
