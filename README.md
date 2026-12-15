# API de Produção Linea

Backend Laravel 12/PHP 8.2 do sistema de gestão de produção. O frontend React
fica no repositório irmão `../app.producao.linea`.

## Recursos principais

- autenticação por senha ou PIN com Laravel Sanctum e cookie HttpOnly;
- perfis `admin`, `operator` e `painel`;
- pedidos e produtos sincronizados com VHSYS;
- configuração de etapas, filas, paralelismo e checklists;
- operação de produção com início, pausa, retorno e conclusão;
- dashboards administrativo, operacional e painel de fábrica;
- etiquetas, fila do consumidor Electron, logs e widget de suporte.

O merge de 23/07/2026 adicionou o relatório de saída por produto e os checklists
de conclusão por etapa. Consulte [docs/CHANGELOG.md](docs/CHANGELOG.md).

## Desenvolvimento

```bash
composer install
php artisan migrate
composer dev
```

Validações:

```bash
composer test
./vendor/bin/pint --test
```

`composer setup` automatiza a instalação inicial, incluindo criação do `.env`
quando ausente, geração da chave, migrations e build dos assets.

## Documentação

- [API e contratos](docs/API.md)
- [Arquitetura](docs/ARCHITECTURE.md)
- [Instalação](docs/INSTALL.md)
- [Uso local](docs/USAGE.md)
- [Segurança](docs/SECURITY.md)
- [Changelog](docs/CHANGELOG.md)
- [CI/CD e deploy direto na Hostinger](../app.producao.linea/docs/deployment.md)
- [Documentação compartilhada com o frontend](../app.producao.linea/docs/README.md)
