# Credenciais dos dados demonstrativos

Estas credenciais são criadas pelo `DemoDataSeeder` somente nos ambientes `local` e `testing` ao executar `php artisan db:seed`.

Todos os usuários abaixo usam a senha `password`.

| Perfil | Nome | Login | PIN |
| --- | --- | --- | --- |
| Admin | Lucas Desenvolvedor | `admin@linea.local` | `1001` |
| Admin | Aline Administradora | `aline@linea.local` | `1002` |
| Operador | Marcenaria | `marcenaria@linea.local` | `2001` |
| Operador | Costura | `costura@linea.local` | `2002` |
| Operador | Tapeçaria | `tapecaria@linea.local` | `2003` |
| Operador | Espumaria | `espumaria@linea.local` | `2004` |
| Operador | Embalagem | `embalagem@linea.local` | `2005` |
| Operador | MDF | `mdf@linea.local` | `2006` |
| Operador | Router | `router@linea.local` | `2007` |
| Painel | Painel Fábrica | `painel@linea.local` | `3001` |

## Colaboradores

O padrão de colaboração é solicitado antes de ações operacionais de produção e estoque.

| Nome | Função | Padrão |
| --- | --- | --- |
| Lucas Dev | Administrador | `1111` |
| Aline | Administrador | `1112` |
| Miguel | Marceneiro | `1113` |
| Joseane | Costureira | `1114` |
| Damião | Estofador | `1115` |
| Samuel | Estofador | `1116` |
| Gilcineia | Embalador | `1117` |
| Leandro CNC | Operador CNC | `1118` |

Nunca use estas credenciais fora de ambiente local ou de testes.
