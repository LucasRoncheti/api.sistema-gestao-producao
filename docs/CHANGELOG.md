# Changelog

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
