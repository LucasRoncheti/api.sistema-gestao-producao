<?php

return <<<'MANUAL'
[
  {
    "id": "dashboard",
    "group": "dashboard",
    "title": "Acompanhar a produção na dashboard",
    "summary": "Encontre os pedidos em andamento, o que já terminou e os pontos que precisam de atenção.",
    "sections": [
      {
        "title": "Por onde começar",
        "steps": [
          "Abra Dashboard no menu principal.",
          "Escolha a aba que responde à sua dúvida. Use Pipeline para localizar itens por etapa e Prontos para nota para conferir pedidos que já terminaram.",
          "Use Atualizar dashboard para consultar os dados novamente. Algumas abas, como Estoque e Gráficos, também têm atualização própria."
        ]
      },
      {
        "title": "Como baixar os dados",
        "text": "Use Exportar Excel no cabeçalho da seção. A planilha leva os dados que a seção já carregou e respeita a visão ou os filtros aplicados ali."
      }
    ]
  },
  {
    "id": "dashboard-estoque",
    "group": "dashboard",
    "title": "Conferir o resumo de estoque",
    "summary": "Veja quais materiais e produtos estão acabando e abra o estoque completo quando precisar agir.",
    "sections": [
      {
        "title": "Como conferir",
        "steps": [
          "Na Dashboard, abra Estoque.",
          "Escolha Insumos para ver materiais usados na produção ou Produtos para ver itens acabados.",
          "Confira os itens sem estoque, abaixo do mínimo ou na lista de prioridades. Use Abrir estoque completo para procurar um item ou movimentar o saldo."
        ]
      }
    ]
  },
  {
    "id": "pedidos-em-producao",
    "group": "dashboard",
    "title": "Acompanhar pedidos em produção",
    "summary": "Use os números da dashboard para abrir a lista de pedidos ou itens por situação.",
    "sections": [
      {
        "title": "Como ler os indicadores",
        "steps": [
          "Abra Dashboard e depois Pedidos em produção.",
          "Selecione um cartão, como Produtos em andamento ou Produtos prontos.",
          "Veja abaixo os pedidos e itens daquele indicador. Consulte o número do pedido, o cliente e a etapa para localizar o item."
        ]
      },
      {
        "title": "Quando usar o menu Pedidos",
        "text": "Abra Pedidos no menu principal quando precisar pesquisar pela referência completa, conferir os detalhes ou executar uma ação no pedido."
      }
    ]
  },
  {
    "id": "prontos-para-nota",
    "group": "dashboard",
    "title": "Conferir pedidos prontos para nota",
    "summary": "Separe os pedidos concluídos que aguardam nota dos que já foram marcados como emitidos.",
    "keywords": "faturar faturamento nota fiscal",
    "sections": [
      {
        "title": "Como registrar uma nota já emitida",
        "steps": [
          "Abra Dashboard e depois Prontos para nota.",
          "Em Pendentes, confira o pedido, o cliente e os produtos.",
          "Depois de emitir a nota no processo de faturamento, marque a emissão na linha do pedido. Confira o registro em Emitidas."
        ]
      }
    ],
    "tip": "A marcação registra a conferência no sistema de produção. A emissão da nota é feita no processo de faturamento."
  },
  {
    "id": "pipeline",
    "group": "dashboard",
    "title": "Acompanhar a produção no Pipeline",
    "summary": "Veja em qual etapa cada item está e identifique onde se acumulam os trabalhos.",
    "keywords": "andamento fila gargalo onde está o pedido peça parada",
    "sections": [
      {
        "title": "Como encontrar um item",
        "steps": [
          "Abra Dashboard e selecione Pipeline.",
          "Localize o cartão da etapa, como Corte, Costura ou Embalagem, conforme as etapas cadastradas na fábrica.",
          "Compare o total de produtos entre as etapas. Na lista de cada etapa, confira o pedido, o item e a situação dos trabalhos exibidos."
        ]
      },
      {
        "title": "Como investigar uma fila cheia",
        "text": "Confira se há itens pausados e há quanto tempo estão ali. Para ver todos os itens de um pedido e o caminho de cada um, procure o número em Pedidos."
      }
    ],
    "tip": "O número no cartão é o total da etapa. A lista mostra uma amostra, então pode ter menos produtos que o total."
  },
  {
    "id": "produtos-produzidos",
    "group": "dashboard",
    "title": "Consultar produtos produzidos",
    "summary": "Veja quantas unidades foram concluídas e quais produtos saíram da fábrica em cada período.",
    "sections": [
      {
        "title": "Como consultar e baixar",
        "steps": [
          "Abra Produtos produzidos na Dashboard.",
          "Escolha 7, 15, 30 ou 90 dias no seletor de período.",
          "Confira o total de unidades, a evolução diária e a lista por produto.",
          "Use Exportar Excel para baixar os dados ou Gerar PDF para abrir a versão de impressão."
        ]
      }
    ]
  },
  {
    "id": "graficos",
    "group": "dashboard",
    "title": "Analisar gráficos e tempos de produção",
    "summary": "Veja o panorama da fábrica ou acompanhe os tempos e pausas de pedidos específicos.",
    "sections": [
      {
        "title": "Como analisar um pedido",
        "steps": [
          "Abra Gráficos na Dashboard e mantenha Análise de pedidos selecionada.",
          "Busque pelo pedido e selecione um resultado. Use Aplicar filtros para ver os tempos, as etapas e os registros de quem executou o trabalho.",
          "Selecione dois ou mais pedidos para usar Comparativo / Média."
        ]
      },
      {
        "title": "Como ver os gráficos da fábrica",
        "steps": [
          "Escolha Visão geral da produção.",
          "Informe o período desejado e use Aplicar filtros. Leia o período indicado em cada gráfico, pois alguns mostram a situação atual ou a atividade de hoje.",
          "Abra Produtos produzidos para conferir quantidades físicas concluídas."
        ]
      }
    ]
  },
  {
    "id": "atividade-recente",
    "group": "dashboard",
    "title": "Ver a atividade recente",
    "summary": "Confira as ações mais recentes da fábrica e localize o pedido ou o item envolvido.",
    "sections": [
      {
        "title": "Como consultar",
        "steps": [
          "Abra Dashboard e depois Atividade recente.",
          "Leia a ação, a hora, a etapa e a conta que aparece no registro.",
          "Para buscar uma ação mais antiga ou filtrar por colaborador, abra Sistema e depois Auditoria."
        ]
      }
    ]
  },
  {
    "id": "ranking",
    "group": "dashboard",
    "title": "Ler o ranking de operadores",
    "summary": "Compare a quantidade de movimentações e finalizações registradas hoje por conta.",
    "sections": [
      {
        "title": "Como interpretar",
        "text": "Abra Ranking na Dashboard. Movimentações mostra ações registradas no fluxo. Finalizações mostra as conclusões de hoje. Para entender uma ação específica e quem assinou, consulte a Auditoria."
      }
    ]
  }
]
MANUAL;
