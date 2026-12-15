<?php

return <<<'MANUAL'
[
  {
    "id": "usuarios",
    "group": "gestao",
    "title": "Criar e administrar usuários",
    "summary": "Gerencie as contas de acesso e as permissões de cada perfil.",
    "sections": [
      {
        "title": "Como cadastrar uma conta",
        "steps": [
          "Abra Usuários e selecione Usuários do sistema.",
          "No formulário Novo usuário, preencha o nome, o login e a senha. Escolha Administrador, Operador ou Painel conforme o trabalho da pessoa.",
          "Para contas compatíveis, ative o PIN se esse for o modo de entrada usado. Confira se a conta está ativa e salve."
        ]
      },
      {
        "title": "Como ajustar uma conta existente",
        "text": "Busque pelo nome ou login. Use a edição para atualizar o perfil ou o modo de entrada. Para operadores, confira também as etapas vinculadas."
      }
    ]
  },
  {
    "id": "colaboradores",
    "group": "gestao",
    "title": "Cadastrar colaboradores e padrões",
    "summary": "Identifique quem executou uma tarefa, mesmo quando várias pessoas usam o mesmo tablet.",
    "sections": [
      {
        "title": "Como cadastrar",
        "steps": [
          "Abra Usuários e depois Colaboradores.",
          "Escolha a função, cadastre o nome e defina o padrão solicitado. Use de quatro a nove pontos sem repetir pontos.",
          "Salve e confira se a pessoa está ativa. Oriente cada colaborador a usar o próprio padrão."
        ]
      },
      {
        "title": "Conta e colaborador",
        "text": "A conta é usada para entrar no sistema. O colaborador usa seu padrão para assinar operações depois que o tablet já está conectado."
      }
    ]
  },
  {
    "id": "estagios",
    "group": "gestao",
    "title": "Configurar estágios e filas de produção",
    "summary": "Defina as etapas e a ordem em que os produtos passam por elas.",
    "sections": [
      {
        "title": "Como montar uma fila",
        "steps": [
          "Abra Estágios de Produção. Em Estágios cadastrados, confira se as etapas que você precisa já existem.",
          "Em Filas de produção, crie ou edite uma fila e organize as etapas na ordem do trabalho.",
          "Confira os operadores vinculados a cada etapa e qual fila o produto vai usar na confirmação do pedido."
        ]
      },
      {
        "title": "Como criar uma conferência",
        "text": "Nas configurações da etapa, inclua as perguntas do checklist. Na finalização, o operador responde Sim ou Não a cada pergunta apresentada."
      }
    ]
  },
  {
    "id": "prazos",
    "group": "gestao",
    "title": "Configurar prazos de entrega",
    "summary": "Escolha quando o prazo do pedido muda de cor para chamar a atenção da fábrica.",
    "sections": [
      {
        "title": "Onde ajustar",
        "steps": [
          "Abra Estágios de Produção e depois Prazos de entrega.",
          "Preencha Laranja começa em e Vermelho começa em. Use números negativos para dias antes da entrega, zero para o dia da entrega e números positivos para dias depois.",
          "Confira a prévia. Por exemplo, laranja em -2 e vermelho em 1 deixam o prazo em laranja desde dois dias antes e em vermelho no primeiro dia de atraso.",
          "Selecione Salvar limites e confira as cores nos itens em produção."
        ]
      },
      {
        "title": "O que a cor indica",
        "text": "A cor ajuda a ver a proximidade do prazo informado no pedido. Alterar os limites muda quando cada cor começa a aparecer."
      }
    ]
  },
  {
    "id": "avisos-da-fabrica",
    "group": "gestao",
    "title": "Configurar avisos da fábrica",
    "summary": "Publique um recado na TV ou indique quem deve conferir novos pedidos.",
    "sections": [
      {
        "title": "Como publicar um recado",
        "steps": [
          "Abra Estágios de Produção e depois Painel da fábrica.",
          "Escreva a mensagem que deve aparecer na TV e salve. Confira o recado no painel de produção."
        ]
      },
      {
        "title": "Como escolher quem confirma novos pedidos",
        "text": "Na configuração Ver novos pedidos, habilite a conta do tablet e escolha o colaborador que vai assinar. Somente esse colaborador pode registrar a conferência por aquele tablet."
      }
    ]
  },
  {
    "id": "notificacoes",
    "group": "gestao",
    "title": "Enviar e acompanhar notificações",
    "summary": "Envie comunicados aos operadores e veja quem recebeu ou respondeu.",
    "sections": [
      {
        "title": "Como enviar",
        "steps": [
          "Abra Notificações. Na área de comunicação com operadores, escolha o destinatário ou o envio coletivo.",
          "Escreva a mensagem e escolha a resposta quando houver essa opção. Use OK para simples confirmação ou Sim/Não para uma pergunta.",
          "Confira o retorno na lista de entregas. Se necessário, ajuste a data pesquisada."
        ]
      },
      {
        "title": "Como programar mensagens",
        "text": "Na área de recorrências, escolha os dias, o horário e o período de envio. Acompanhe as respostas e pause a programação quando ela deixar de ser necessária."
      }
    ]
  },
  {
    "id": "auditoria",
    "group": "gestao",
    "title": "Pesquisar na auditoria",
    "summary": "Localize um registro pelo pedido, pela ação ou por quem executou o trabalho.",
    "sections": [
      {
        "title": "Como consultar",
        "steps": [
          "Abra Sistema e depois Auditoria.",
          "Escolha uma categoria ou busque pelo número do pedido, nome do colaborador, conta ou etapa.",
          "Confira o momento da ação e os detalhes. Use a opção de carregar mais quando o registro procurado for mais antigo."
        ]
      }
    ]
  },
  {
    "id": "atualizacoes",
    "group": "gestao",
    "title": "Consultar novidades do sistema",
    "summary": "Veja o que mudou na versão disponível para o seu perfil.",
    "sections": [
      {
        "title": "Como consultar",
        "text": "Abra Sistema e depois Atualizações. Se a tela mostrar um aviso de novidade ao entrar, use a opção de ver as atualizações para abrir o histórico."
      }
    ]
  }
]
MANUAL;
