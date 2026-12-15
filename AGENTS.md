# Instruções da API

Este repositório é o backend Laravel 12/PHP 8.2 do frontend irmão `../app.producao.linea`. Consulte a documentação compartilhada em `../app.producao.linea/docs/`.

- Antes de alterar, examine rotas, Controllers, Models, Form Requests, Resources, Policies e Services semelhantes.
- Mantenha Controllers enxutos. Use Form Requests para validação nova e Services para regras complexas; use API Resources onde o módulo já adota esse padrão.
- Verifique `auth:sanctum`, middleware de perfil, Policies/Gates e escopo dos dados antes de ler ou alterar recursos.
- Use transações em operações com múltiplas gravações e evite N+1 com carregamento explícito.
- Crie migrations novas, reversíveis e compatíveis com dados existentes. Não edite migrations já aplicadas nem remova coluna/dado sem pedido explícito; justifique índices e foreign keys.
- Preserve os identificadores externos usados por pedidos/produtos e não exponha segredos.
- Não altere `.env`; registre variável nova em `.env.example`. Não instale dependências sem necessidade comprovada.
- Mantenha alterações no escopo. Não faça commit, push ou deploy sem pedido explícito.
- Ao mudar um fluxo, permissão ou regra que afete o uso do sistema, atualize o passo a passo correspondente em `resources/manual/` na mesma entrega. Separe o conteúdo por perfil e confira o atalho correspondente no frontend. Consulte `../app.producao.linea/docs/frontend.md`.
- Execute `composer test`; use `./vendor/bin/pint --test` quando pertinente. Revise o diff e informe qualquer validação não executada.

Referências: `../app.producao.linea/docs/backend.md`, `database.md` e `modules/`.
