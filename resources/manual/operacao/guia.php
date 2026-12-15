<?php

return <<<'MANUAL'
[
  {
    "id": "entrar-no-tablet",
    "group": "acesso",
    "title": "Entrar no tablet de produção",
    "summary": "Use a conta da sua estação e confira a etapa antes de começar.",
    "sections": [
      {
        "title": "Como entrar",
        "steps": [
          "Abra a tela de acesso do operador. Se a conta usar PIN, digite o PIN autorizado para o tablet.",
          "Confira o nome da etapa no topo do painel. Se houver mais de uma etapa disponível, escolha a que vai trabalhar.",
          "Use Identificar quando o painel pedir seu padrão. Ao terminar, encerre sua identificação ou saia da conta conforme a rotina da fábrica."
        ]
      }
    ]
  },
  {
    "id": "producao-da-etapa",
    "group": "operacao",
    "title": "Trabalhar na produção da etapa",
    "summary": "Encontre o item do seu posto e registre o início e o fim do trabalho.",
    "sections": [
      {
        "title": "Como iniciar e finalizar",
        "steps": [
          "Confira a etapa no topo da tela. Localize o pedido e compare o produto e a variação com o item que tem em mãos.",
          "No cartão certo, toque em Iniciar quando começar a trabalhar.",
          "Quando terminar, toque em Finalizar. Se aparecer uma lista de conferência, responda cada pergunta com Sim ou Não e confirme.",
          "Confira se o cartão saiu da etapa ou ficou com a situação esperada."
        ]
      },
      {
        "title": "Se o item precisar voltar",
        "text": "Use Retornar etapa quando essa opção aparecer. Confira a etapa de destino e informe o motivo solicitado. Um item na primeira etapa pode não ter uma etapa anterior disponível."
      }
    ]
  },
  {
    "id": "identificar-colaborador",
    "group": "operacao",
    "title": "Assinar com o seu padrão",
    "summary": "Identifique-se para registrar quem fez cada operação no tablet.",
    "sections": [
      {
        "title": "Como usar o padrão",
        "steps": [
          "Toque em Identificar ou aguarde o pedido de assinatura ao executar uma ação.",
          "Desenhe seu padrão. Confira se o seu nome apareceu no topo.",
          "A identificação comum vale por cinco minutos. Algumas confirmações pedem o padrão de novo. Para encerrar antes, toque no seu nome no topo."
        ]
      }
    ],
    "tip": "Quando trocar de pessoa no tablet, encerre a identificação anterior e faça a sua."
  },
  {
    "id": "pausas",
    "group": "operacao",
    "title": "Pausar e retomar o trabalho",
    "summary": "Use a pausa do item para um trabalho específico e a pausa geral quando toda a etapa parar.",
    "sections": [
      {
        "title": "Como pausar um item",
        "steps": [
          "No cartão do item, toque em Pausar e informe o motivo que a tela pedir.",
          "Quando voltar ao mesmo item, toque em Retomar no cartão e confira a situação."
        ]
      },
      {
        "title": "Como pausar a etapa",
        "text": "Use Refeição, Expediente ou Outro no topo da tela quando a pausa for geral. Para continuar, use Retomar trabalho. Faça a identificação quando solicitada."
      }
    ]
  },
  {
    "id": "todos-os-pedidos",
    "group": "operacao",
    "title": "Consultar todos os pedidos e confirmar avisos",
    "summary": "Veja os pedidos em andamento e confira os novos avisos da sua equipe.",
    "sections": [
      {
        "title": "Como consultar",
        "steps": [
          "Abra Menu e depois Todos os pedidos.",
          "Procure pelo pedido, pelo cliente ou pelo item. Confira a situação, a fila e a etapa na lista.",
          "Se estiver habilitado para conferir um pedido novo, leia o aviso, toque em OK, estou ciente deste pedido e desenhe seu padrão."
        ]
      },
      {
        "title": "Se o aviso estiver ocupando a TV",
        "text": "Quando disponível, Ocultar da TV por 1 hora tira o aviso da tela temporariamente. A confirmação do responsável continua pendente."
      }
    ]
  },
  {
    "id": "minhas-movimentacoes",
    "group": "operacao",
    "title": "Consultar minhas movimentações",
    "summary": "Veja os registros feitos na conta e na etapa que você está usando.",
    "sections": [
      {
        "title": "Como consultar",
        "steps": [
          "Abra Menu e depois Minhas movimentações.",
          "Confira a hora, a ação, o pedido, o item e o nome de quem assinou.",
          "Use a opção de carregar mais para ver registros anteriores. Se estiver procurando outra etapa, volte à produção e selecione a etapa certa."
        ]
      }
    ]
  },
  {
    "id": "notificacoes",
    "group": "operacao",
    "title": "Ler, responder e enviar notificações",
    "summary": "Confirme os recados recebidos ou mande uma mensagem para a administração.",
    "sections": [
      {
        "title": "Como responder",
        "steps": [
          "Leia o comunicado quando aparecer ou abra Menu e depois Notificações para consultar os recebidos.",
          "Escolha OK, confirmar ou responda Sim ou Não, conforme o comunicado.",
          "Desenhe seu padrão quando solicitado. Confira a resposta registrada no histórico."
        ]
      },
      {
        "title": "Como enviar uma mensagem",
        "text": "Na área de mensagens enviadas, escolha o administrador, escreva o que aconteceu e selecione Enviar notificação."
      }
    ]
  },
  {
    "id": "atualizacoes",
    "group": "acesso",
    "title": "Ver o que mudou no tablet",
    "summary": "Consulte as novidades da sua tela de trabalho.",
    "sections": [
      {
        "title": "Como consultar",
        "text": "Abra Menu e depois Atualizações. Leia os itens recentes para entender as mudanças nas telas que você usa."
      }
    ]
  }
]
MANUAL;
