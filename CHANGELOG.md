# Changelog

## 0.6.0
- Envio automático do PDF de KPIs por e-mail: destinatários, mensal, semanal ou data única, com registro na Caixa de saída e nos Logs.

## 0.5.2
- Todos os cartões abrem a gaveta lateral com a lista por trás do número.
- Gráficos em Apache ECharts (o do GLPI), com dica e clique no mês.
- PDF executivo de KPIs em A4 paisagem.

## 0.5.0
- KPIs automáticos e manuais, metas, desvios, tratativas e PDF executivo.

## 0.4.x
- Avisos de outros plugins em pop-up (`Api::notify`), aviso antecipado de prazo, pessoas indicadas pelo plugin de origem e canal para o app móvel (plugin Mobile Hub, não incluído).

## 0.4.0
- Permissões em camadas: direitos por perfil (reconhecer, resolver, silenciar, cancelar, logs, SLO/gaps, ver todos, criar, administrar), editáveis dentro do plugin com modelos de perfil; "somente notificado" e escopo de hierarquias por perfil; exceções por usuário (permitir/negar); papel no nível (escalado ou somente notificado).
- Quem só é notificado recebe e-mail informativo, pop-up informativo e WhatsApp sem a linha de ACK.
- Tela de permissões efetivas de quem aparece nas hierarquias.

## 0.3.0
- Caixa de saída (cópia de cada e-mail, cartão do Teams e mensagem de WhatsApp) e modo simulação por canal.

## 0.2.0
- API para outros plugins (`Api::escalate`, `track`, `resolve`); problemas, mudanças, projetos e tarefas de projeto como origens; análise de gaps; origens ativas configuráveis (por padrão só o GLPI).

## 0.1.0
- Hierarquias com níveis, regras, ACK, e-mail com histórico, pop-up, Teams, WhatsApp, logs rastreáveis com hash encadeado, SLO e SLA, webhook de eventos.
