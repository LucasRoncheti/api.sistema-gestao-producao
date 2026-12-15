<?php

return <<<'MANUAL'
[
  {
    "id": "estoque",
    "group": "estoque",
    "title": "Acompanhar o estoque",
    "summary": "Veja os saldos de materiais e produtos, e encontre o que precisa de reposição.",
    "sections": [
      {
        "title": "Como consultar",
        "steps": [
          "Abra Estoque e selecione Painel de Estoque.",
          "Use Insumos para materiais e Produtos para itens acabados. Confira os alertas e abra o cadastro do item para ver as variações.",
          "Use Controle de Estoque para consultar entradas, saídas, ajustes e consumos."
        ]
      }
    ]
  },
  {
    "id": "produtos-e-insumos",
    "group": "estoque",
    "title": "Cadastrar produtos, insumos e variações",
    "summary": "Mantenha o catálogo com nomes, variações e materiais usados na produção.",
    "sections": [
      {
        "title": "Como preparar o cadastro",
        "steps": [
          "Em Estoque, abra Produtos ou Insumos. Busque primeiro para conferir se já existe um cadastro.",
          "Crie ou edite o item e confira as variações. Variação é uma versão do mesmo item, como uma cor ou medida.",
          "No produto, confira os insumos e as quantidades da composição. A composição diz quais materiais a fábrica usa para fabricar aquela variação.",
          "Salve e confira o cadastro antes de usar o item num pedido."
        ]
      },
      {
        "title": "Categorias",
        "text": "Use Categorias para organizar os insumos. Ao montar um cadastro novo, confira a unidade de controle, como peça, metro linear ou metro quadrado."
      }
    ]
  },
  {
    "id": "controle-de-estoque",
    "group": "estoque",
    "title": "Registrar e conferir movimentos de estoque",
    "summary": "Use a operação certa para manter o saldo igual à quantidade física.",
    "sections": [
      {
        "title": "Como movimentar",
        "steps": [
          "Abra Estoque e depois Controle de Estoque. Localize o item e a variação corretos.",
          "Use Entrada para acrescentar material e Saída para retirar. Para informar a quantidade que você contou, use a opção de ajuste ou correção disponível.",
          "Confira a unidade de medida, informe o motivo quando solicitado e salve.",
          "Localize o movimento no histórico e confira o novo saldo."
        ]
      }
    ]
  },
  {
    "id": "ajuste-por-estagio",
    "group": "estoque",
    "title": "Conferir o estoque por estágio",
    "summary": "Organize a contagem de materiais por etapa da fábrica.",
    "sections": [
      {
        "title": "Como usar",
        "steps": [
          "Em Estoque, abra Ajuste por estágio.",
          "Selecione a etapa e a lista de materiais a conferir.",
          "Confira a variação e a unidade de cada item. Na operação, a pessoa autorizada informa a contagem e confirma com a identificação solicitada.",
          "Confira o resultado no Controle de Estoque."
        ]
      }
    ]
  },
  {
    "id": "acesso-ao-estoque",
    "group": "estoque",
    "title": "Definir quem pode mexer no estoque",
    "summary": "Escolha o que o tablet de cada etapa pode consultar ou alterar.",
    "sections": [
      {
        "title": "Como liberar acesso",
        "steps": [
          "Abra Estoque e depois Responsáveis pelo estoque.",
          "Localize a etapa e marque a opção adequada. Visualizar permite consultar. Editar libera a gestão. Editar lista libera o ajuste pela lista da etapa.",
          "Salve e confira no tablet se as opções correspondem à etapa atual."
        ]
      },
      {
        "title": "Por que uma opção some no tablet",
        "text": "O acesso acompanha a etapa selecionada no momento. Um tablet com permissão em outra etapa só vê aquelas opções quando estiver usando a etapa correta."
      }
    ]
  },
  {
    "id": "lixeira-do-estoque",
    "group": "estoque",
    "title": "Recuperar itens da lixeira",
    "summary": "Consulte os cadastros removidos e restaure o item certo quando necessário.",
    "sections": [
      {
        "title": "Como restaurar",
        "steps": [
          "Abra Estoque e depois Lixeira.",
          "Confira o nome e o tipo do cadastro antes de selecionar a opção de restaurar.",
          "Volte ao cadastro correspondente e confirme se o item apareceu novamente."
        ]
      }
    ]
  }
]
MANUAL;
