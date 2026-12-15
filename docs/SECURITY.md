# Segurança

## Autenticação e perfis

- Laravel Sanctum emite tokens no login por senha ou PIN.
- O token da aplicação web é enviado pelo cookie seguro/HttpOnly
  `access_token`; `BearerFromCookie` o converte para autenticação Sanctum.
- `EnsureRole` e `EnsureUserIsAdmin` aplicam os perfis `admin`, `operator` e
  `painel`.
- Login por senha e PIN possuem limitação de tentativas.

O relatório de saída, a manutenção de checklists e a consulta histórica estão
protegidos por `auth:sanctum` e `role:admin`.

## Riscos conhecidos

`routes/api/v1/routes.php` mantém algumas rotas de pedidos, configuração de
filas e ações operacionais fora do grupo Sanctum, além de endpoints públicos
para o consumidor Electron. Essa exposição é comportamento atual, não uma
recomendação. Revise autenticação, rede confiável e compatibilidade dos
consumidores antes de restringi-la.

## Proteção de dados

- Nunca exponha PIN, hash de senha, tokens ou segredos de integração.
- Configure CORS apenas para origens confiáveis.
- Sirva cookies e API por HTTPS em produção.
- Preserve o escopo dos pedidos/produtos e os IDs externos do VHSYS.
- Operações com múltiplas gravações devem permanecer transacionais.

No checklist, respostas históricas guardam o texto da pergunta. Evite inserir
dados pessoais ou segredos nas descrições e observações.

## Operação

- mantenha dependências atualizadas e execute `composer audit`;
- execute a suíte antes de publicar;
- monitore logs Laravel e registros de auditoria;
- proteja backups e credenciais com acesso mínimo necessário.
