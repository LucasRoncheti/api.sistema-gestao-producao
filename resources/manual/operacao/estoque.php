<?php

return <<<'MANUAL'
[
  {
    "id": "estoque",
    "group": "estoque",
    "title": "Consultar o estoque no tablet",
    "summary": "Veja os materiais e os produtos liberados para a sua etapa.",
    "sections": [
      {
        "title": "Como consultar",
        "steps": [
          "Abra Menu e depois Estoque, se a opção aparecer.",
          "Use o painel, Produtos, Insumos ou Controle de Estoque, conforme as opções disponíveis.",
          "Confira o nome, a variação e a unidade antes de usar a informação."
        ]
      },
      {
        "title": "Se um botão não aparecer",
        "text": "As opções dependem da etapa atual. Algumas etapas só podem conferir o saldo. Outras também podem registrar movimentos ou ajustar uma lista."
      }
    ]
  },
  {
    "id": "produtos-e-insumos",
    "group": "estoque",
    "title": "Encontrar produtos e materiais",
    "summary": "Localize o item e a variação corretos antes de consultar ou contar.",
    "sections": [
      {
        "title": "Como encontrar",
        "steps": [
          "Abra Estoque e selecione Produtos ou Insumos.",
          "Busque pelo nome do item. Confira a variação, como cor ou medida, e a unidade de controle.",
          "Se sua etapa puder editar e você encontrar um cadastro incorreto, confirme com o responsável antes de corrigir."
        ]
      }
    ]
  },
  {
    "id": "controle-de-estoque",
    "group": "estoque",
    "title": "Consultar e corrigir o saldo",
    "summary": "Confira o histórico ou registre a contagem quando sua etapa puder editar.",
    "sections": [
      {
        "title": "Como conferir",
        "steps": [
          "Abra Estoque e depois Controle de Estoque.",
          "Localize o item e a variação. Leia a quantidade e a unidade antes de comparar com a contagem física.",
          "Se a correção estiver liberada, informe a quantidade total que contou e confirme quando a tela pedir."
        ]
      },
      {
        "title": "Materiais de área",
        "text": "Quando o material for controlado por área e o tablet pedir metros lineares, informe o comprimento medido. O sistema mostra o equivalente em metros quadrados."
      }
    ]
  },
  {
    "id": "ajuste-por-estagio",
    "group": "estoque",
    "title": "Contar materiais pela lista da etapa",
    "summary": "Use a lista liberada para registrar a contagem física dos materiais do seu posto.",
    "sections": [
      {
        "title": "Como conferir a lista",
        "steps": [
          "Em Estoque, abra Ajuste por estágio.",
          "Escolha a lista disponível, encontre o material e confira a variação.",
          "Digite a quantidade contada na unidade mostrada. Confirme com seu padrão quando solicitado."
        ]
      }
    ]
  },
  {
    "id": "lixeira-do-estoque",
    "group": "estoque",
    "title": "Consultar a lixeira do estoque",
    "summary": "Encontre um cadastro removido quando essa opção estiver liberada.",
    "sections": [
      {
        "title": "Como consultar",
        "text": "Abra Estoque e depois Lixeira. Confira o nome e o tipo do cadastro. Se a opção de restaurar estiver disponível e você tiver autorização, restaure o item correto e confira na lista."
      }
    ]
  }
]
MANUAL;
