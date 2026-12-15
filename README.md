# China Park Voucher API

China Park Voucher API é um backend Laravel focado em gerenciar vouchers de consumo do parque, com autenticação baseada em tokens e trilhas de auditoria para todas as ações críticas. O serviço expõe endpoints REST para o ciclo de vida completo do voucher — criação, ativação, validação, cancelamento e expiração automática — além de controlar usuários e registrar eventos.

## Principais recursos

- **Autenticação com Laravel Sanctum** e perfis com escopos distintos (`admin` e `operator`) para proteger rotas sensíveis.【F:app/Http/Controllers/AuthController.php†L11-L65】【F:routes/api/v1/vouchers.php†L28-L78】
- **Gestão transacional de vouchers**, garantindo consistência entre o registro do voucher e seus movimentos antes de confirmar qualquer alteração de status.【F:app/Http/Controllers/Api/V1/VoucherController.php†L67-L211】
- **Processo de expiração em lote** protegido por API key, que atualiza vouchers vencidos e registra métricas da execução.【F:app/Http/Controllers/Api/V1/VoucherController.php†L318-L380】
- **Trilha de auditoria** via Logs API para registrar eventos de login, criação, liberação e cancelamento vinculados ao voucher e ao usuário responsável.【F:app/Http/Controllers/Api/V1/LogsController.php†L12-L48】
- **Política CORS permissiva configurável** para permitir o consumo por aplicações externas durante o desenvolvimento.【F:app/Http/Middleware/CorsMiddleware.php†L9-L35】

## Documentação complementar

- [Guia de instalação](INSTALL.md)
- [Documentação completa da API](API.md)
- [Exemplos de uso](USAGE.md)
- [Arquitetura do projeto](ARCHITECTURE.md)
- [Boas práticas de segurança](SECURITY.md)
- [Histórico de mudanças](CHANGELOG.md)

## Como começar rapidamente

1. Configure as dependências do projeto seguindo o [INSTALL.md](INSTALL.md).
2. Inicie o servidor de desenvolvimento: `php artisan serve`.
3. Utilize a coleção de exemplos em [USAGE.md](USAGE.md) para gerar tokens Sanctum e testar os endpoints protegidos.

## Estrutura do repositório

```
app/
├── Http/
│   ├── Controllers/Api/V1   # Controladores REST versionados
│   ├── Middleware           # CORS e verificação de papéis
│   └── Requests             # Validações por FormRequest
├── Models                   # Modelos Eloquent (Voucher, Movimentação, Logs, User)
└── Providers                # Service providers padrão do Laravel
routes/
└── api/v1                   # Definição das rotas versionadas
```

## Suporte

Abra uma issue descrevendo o problema, passos para reprodução e informações de ambiente. Pull requests são bem-vindos conforme o fluxo descrito no [CONTRIBUTING](https://laravel.com/docs/contributions) do Laravel.
