# Uso local

## Iniciar

Após seguir [INSTALL.md](INSTALL.md):

```bash
composer dev
```

O frontend irmão usa `VITE_API_URL` para apontar para esta API e envia
credenciais por cookie.

## Autenticar

Senha:

```bash
curl -i -X POST http://localhost:8000/api/v1/login \
  -H "Content-Type: application/json" \
  -d "{\"login\":\"admin\",\"password\":\"senha\"}"
```

PIN de operador:

```bash
curl -i -X POST http://localhost:8000/api/v1/operator-pin-login \
  -H "Content-Type: application/json" \
  -d "{\"pin\":\"1234\"}"
```

Use credenciais de desenvolvimento próprias; não reutilize exemplos em
produção.

## Consultar o relatório

Com a sessão autenticada de administrador:

```bash
curl -b cookies.txt \
  "http://localhost:8000/api/v1/dashboard/production-output?days=30"
```

Valores aceitos para `days`: 7, 15, 30 e 90.

## Configurar uma pergunta

```bash
curl -b cookies.txt -X POST \
  "http://localhost:8000/api/v1/stages/1/checklist-items" \
  -H "Content-Type: application/json" \
  -d "{\"description\":\"Acabamento conferido?\"}"
```

## Concluir uma etapa

O endpoint operacional recebe os identificadores já usados pelo painel e,
quando houver perguntas na etapa, os campos adicionais:

```json
{
  "completion_checklist": [
    { "item_id": 10, "answer": true }
  ],
  "checklist_observations": "Sem ressalvas"
}
```

O conjunto deve corresponder exatamente às perguntas atuais da etapa.

## Testar

```bash
composer test
```

Os testes de feature cobrem autenticação, produção, dashboard, checklists,
etiquetas e integrações relevantes.
