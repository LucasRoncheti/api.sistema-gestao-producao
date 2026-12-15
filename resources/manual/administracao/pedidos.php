<?php

return <<<'MANUAL'
[
  {
    "id": "pedidos",
    "group": "pedidos",
    "title": "Encontrar e acompanhar pedidos",
    "summary": "Consulte pedidos de clientes ou de estoque e veja a situação de cada item.",
    "sections": [
      {
        "title": "Como encontrar",
        "steps": [
          "Abra Pedidos e escolha Pedidos de clientes ou Pedidos de estoque.",
          "Use a busca e os filtros. Use Criados no sistema para ver pedidos lançados aqui ou Com itens de reforma para localizar reformas.",
          "Abra os itens do pedido para consultar produtos, quantidades e etapas. O menu de ações da linha mostra as opções disponíveis."
        ]
      },
      {
        "title": "Como buscar pedidos do VHSYS",
        "text": "Use Atualizar para sincronizar e recarregar a lista. Os pedidos criados no sistema de produção aparecem na mesma lista com referência própria."
      }
    ]
  },
  {
    "id": "criar-pedido",
    "group": "pedidos",
    "title": "Criar um novo pedido",
    "summary": "Cadastre um pedido de produção, de estoque ou de reforma.",
    "sections": [
      {
        "title": "Como cadastrar",
        "steps": [
          "Em Pedidos, selecione Novo pedido e escolha o tipo.",
          "Para produção ou reforma, busque um cliente do VHSYS pelo nome, CPF ou CNPJ e selecione o cadastro correto. Para estoque, siga direto para os dados do pedido.",
          "Confira a data e a prioridade. Quando necessário, preencha a transportadora, o valor e as observações.",
          "Em Adicionar produto, selecione os itens do catálogo. Confira a variação, a quantidade e a fila de cada item.",
          "Revise os dados e selecione Criar pedido. Veja a referência que apareceu na lista de pedidos."
        ]
      },
      {
        "title": "Como escolher o tipo",
        "text": "Pedido de produção é para fabricar para um cliente. Pedido de estoque serve para reposição interna e pode começar na hora se você marcar Colocar em produção imediatamente. Em um Pedido de reforma, selecione os materiais que serão trocados ou confirme que é somente mão de obra."
      }
    ],
    "tip": "Produção e reforma para cliente começam como pendentes. Use Colocar em produção quando o pedido estiver pronto para seguir."
  },
  {
    "id": "colocar-em-producao",
    "group": "pedidos",
    "title": "Colocar um pedido em produção",
    "summary": "Confira os itens, o caminho na fábrica e os materiais antes de liberar o pedido.",
    "sections": [
      {
        "title": "Como liberar",
        "steps": [
          "Em Pedidos, localize o pedido pendente e abra o menu de ações da linha.",
          "Escolha Colocar em produção. Confira a fila, as variações e as quantidades. Em reformas, confirme os materiais que serão trocados.",
          "Leia os avisos de estoque. Se faltar material ou composição, verifique antes de confirmar.",
          "Confirme e confira os itens em Dashboard, na aba Pedidos em produção ou Pipeline."
        ]
      },
      {
        "title": "Quando o material é descontado",
        "text": "O sistema reserva os insumos ao iniciar. O consumo é registrado quando o item termina. Se o pedido for cancelado, as reservas ainda ativas são liberadas."
      }
    ]
  },
  {
    "id": "etiquetas",
    "group": "pedidos",
    "title": "Consultar e reimprimir etiquetas",
    "summary": "Use o aplicativo de impressão da fábrica para localizar etiquetas de pedidos.",
    "sections": [
      {
        "title": "Como encontrar uma etiqueta",
        "steps": [
          "Abra o aplicativo de impressão de etiquetas usado na fábrica.",
          "Consulte a fila automática para os itens que chegam à Embalagem. Para outros pedidos, use Pedidos antigos e outros pedidos.",
          "No histórico, filtre por cliente, pedido ou produto. Confira os itens da etiqueta antes de imprimir ou reimprimir."
        ]
      }
    ],
    "tip": "A reimpressão registra outra impressão. Ela não muda a etapa do pedido."
  }
]
MANUAL;
