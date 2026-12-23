<?php

use GlpiPlugin\Escalations\Chart;
use GlpiPlugin\Escalations\Drawer;
use GlpiPlugin\Escalations\Escalation;
use GlpiPlugin\Escalations\Kpi;
use GlpiPlugin\Escalations\Menu;
use GlpiPlugin\Escalations\Policy;
use GlpiPlugin\Escalations\Ui;
use GlpiPlugin\Escalations\Views;

Menu::guard(false, false, 'slo');
Menu::header('KPIs', 'kpis');

$month = Kpi::period((string) ($_GET['mes'] ?? ''));
$policy = (int) ($_GET['policy'] ?? 0);
$page = max(1, (int) ($_GET['page'] ?? 1));
$per = 50;

$board = Kpi::board($month, $policy);
$count = Kpi::count($board);
$cases = Kpi::caseDeviations($month, $policy);
$months = Kpi::months($month, 6);
$labels = array_map([Kpi::class, 'label'], $months);
$polNames = array_map(fn ($p) => $p['name'], Policy::all());

echo "<div class='esc-dash'>";
$qs = http_build_query(['mes' => $month, 'policy' => $policy]);
echo Ui::title('KPIs do escalonamento', 'Indicadores automáticos e lançados à mão, com meta, desvio, tempos e plano de ação. Mês de referência: ' . Kpi::label($month) . ($month === date('Y-m') ? ' (parcial)' : '') . '.',
    Ui::button('PDF executivo', Menu::url('/front/kpi_pdf.php?' . $qs), 'ti-file-type-pdf', 'btn-primary')
    . (Kpi::canManage() ? Ui::button('Envio automático', Menu::url('/front/kpi_envio.php'), 'ti-mail-forward', 'btn-outline-primary') : '')
    . (Kpi::canManage() ? Ui::button('Novo KPI', Menu::url('/front/kpi.php?novo=1'), 'ti-plus', 'btn-outline-primary') : ''));
echo Views::engineBanner();

$monthOpts = [];
foreach (array_reverse(Kpi::months(date('Y-m'), 12)) as $m) {
    $monthOpts[$m] = Kpi::label($m);
}
echo "<form method='get' class='card card-body mb-3'><div class='esc-filters'>"
    . Ui::filter('Mês', Ui::select('mes', $monthOpts, $month))
    . Ui::filter('Hierarquia', Ui::select('policy', $polNames, $policy ?: '', '', 'Todas'), 'min-width:220px')
    . "<div><button class='btn btn-primary'><i class='ti ti-search me-1'></i>Filtrar</button></div></div></form>";

// ------------------------------------------------------------------ indicadores (cada cartão abre a lista por trás do número)
$listOf = function (string $status) use ($board) {
    $items = [];
    foreach ($board as $k) {
        if ($k['eval']['status'] !== $status) {
            continue;
        }
        $e = $k['eval'];
        $items[] = [$k['name'], 'Meta ' . Kpi::fmt($e['target'], $k['unit']) . ($e['dev'] !== null ? ' · desvio ' . Kpi::fmt($e['dev'], $k['unit'], true) : ''), Ui::e(Kpi::fmt($e['value'], $k['unit'])),
            Menu::url('/front/kpi.php?id=' . (int) $k['id'] . '&mes=' . ($k['series'] ? array_key_last($k['series']) : '')), Kpi::STATUS[$status][1]];
    }
    return $items;
};
foreach (['ok', 'warn', 'bad'] as $st) {
    Drawer::add("kst_$st", Kpi::STATUS[$st][0], 'ti-target', Kpi::STATUS[$st][1], Drawer::list($listOf($st), 'KPIs em ' . Kpi::label($month) . '.', 'KPIs', (string) $count[$st], 'Nenhum KPI nesta situação.'));
}
$caseItems = [];
foreach (array_slice($cases, 0, 40) as $c) {
    $caseItems[] = [$c['title'], $c['trace'] . ' · ' . $c['kind'] . ' · prazo ' . Ui::dur($c['limit']) . ' · levou ' . Ui::dur($c['spent']), '+' . Ui::e(Ui::dur($c['over'])), Escalation::url($c['id']), '#ef4444'];
}
Drawer::add('kcases', 'Casos fora do prazo', 'ti-clock-exclamation', '#ef4444', Drawer::list($caseItems, 'Os maiores atrasos do mês (até 40).', 'Desvios', (string) count($cases), 'Nenhum prazo estourado no mês.'));

$now = Kpi::compute($month, $policy);
$v = $now['values'];
$graded = $count['ok'] + $count['warn'] + $count['bad'];
$adh = [];
foreach (['bad', 'warn', 'ok'] as $st) {
    $adh = array_merge($adh, $listOf($st));
}
Drawer::add('kadh', 'Aderência às metas', 'ti-target-arrow', '#6366f1', Drawer::list($adh, 'KPIs no verde divididos pelos KPIs com meta e dado. Os que puxam para baixo aparecem primeiro.', 'Na meta', $count['ok'] . ' de ' . $graded, 'Nenhum KPI com meta e dado neste mês.'));
$rowsMonth = Kpi::monthRows($month, $policy);
$spent = fn (array $e, string $end) => strtotime($e[$end]) - strtotime($e['opened_at']);
foreach ([['kmtta', 'Tempo médio de ACK (MTTA)', 'mtta', 'acked_at', '#14b8a6'], ['kmttr', 'Tempo médio de resolução (MTTR)', 'mttr', 'resolved_at', '#0ea5e9']] as [$key, $title, $code, $end, $color]) {
    [$lead, $cs] = Kpi::casesFor($code, $month, $policy);
    usort($cs, fn ($a, $b) => $spent($b, $end) <=> $spent($a, $end));
    Drawer::add($key, $title, 'ti-clock', $color, Drawer::cases($cs, $lead . ' Do mais lento ao mais rápido.', null, fn ($e) => Ui::e(Ui::dur($spent($e, $end))), 'Nenhum caso no mês.'));
}
Drawer::add('kvol', 'Escalonamentos do mês', 'ti-bell-ringing', '#8b5cf6', Drawer::cases($rowsMonth, 'Abertos em ' . Kpi::label($month) . ' (sem os cancelados).', null, null, 'Nenhum escalonamento no mês.'));
echo "<div class='esc-kpis'>"
    . Ui::kpi('Aderência às metas', $graded ? number_format($count['ok'] / $graded * 100, 0) . '%' : '—', $count['ok'] . ' de ' . $graded . ' KPIs com meta e dado', '#6366f1', 'kadh')
    . Ui::kpi('Dentro da meta', (string) $count['ok'], 'KPIs no verde', '#22c55e', 'kst_ok')
    . Ui::kpi('Atenção', (string) $count['warn'], 'dentro da margem', '#f59e0b', 'kst_warn')
    . Ui::kpi('Fora da meta', (string) $count['bad'], 'pedem tratativa', '#ef4444', 'kst_bad')
    . Ui::kpi('Casos fora do prazo', (string) count($cases), 'ACK e resolução estourados', count($cases) ? '#ef4444' : '#22c55e', 'kcases')
    . Ui::kpi('MTTA', Kpi::fmt($v['mtta'], 'min'), 'tempo médio até o ACK', '#14b8a6', 'kmtta')
    . Ui::kpi('MTTR', Kpi::fmt($v['mttr'], 'min'), 'tempo médio até resolver', '#0ea5e9', 'kmttr')
    . Ui::kpi('Escalonamentos', (string) $now['total'], 'abertos no mês', '#8b5cf6', 'kvol')
    . '</div>';

// ------------------------------------------------------------------ gráficos executivos
$serie = fn (string $code) => array_map(fn ($m) => Kpi::compute($m, $policy)['values'][$code], $months);
$targetOf = function (string $code) use ($board): ?float {
    foreach ($board as $k) {
        if ($k['kind'] === 'auto' && $k['code'] === $code && !(int) $k['policies_id']) {
            return $k['eval']['target'];
        }
    }
    return null;
};
// clicar num mês de um gráfico abre os casos daquele mês
$drill = function (string $code, string $title, string $color) use ($months, $policy): array {
    $keys = [];
    foreach ($months as $m) {
        $key = "ch-$code-$m";
        [$lead, $cs] = Kpi::casesFor($code, $m, $policy);
        $head = '';
        if ($code === 'ack_slo') {
            [, $res] = Kpi::casesFor('res_slo', $m, $policy);
            $head = Drawer::section('Estouraram o prazo de resolução') . Drawer::cases($res, '', null, null, 'Nenhum.', 15);
            $lead = '';
            $cs = array_values($cs);
            $body = Drawer::section('Estouraram o prazo de ACK') . Drawer::cases($cs, '', null, null, 'Nenhum.', 15) . $head;
        } else {
            $body = Drawer::cases($cs, $lead, null, null, 'Nenhum caso no mês.', 15);
        }
        Drawer::add($key, $title . ' · ' . Kpi::label($m), 'ti-chart-bar', $color, $body . Drawer::actions([['Ver o mês', Menu::url('/front/kpis.php?mes=' . $m . '&policy=' . $policy), 'ti-calendar', 'btn-primary']]));
        $keys[] = $key;
    }
    return $keys;
};
Html::requireJs('charts');
$card = fn (string $title, string $body) => "<div class='card'><div class='card-header'><h3 class='card-title'>" . Ui::e($title) . "</h3></div><div class='card-body'>$body</div></div>";
echo "<div class='esc-charts'>"
    . $card('Cumprimento dos SLOs (%)', Chart::months($labels, [
        ['name' => 'ACK', 'color' => '#3b82f6', 'values' => $serie('ack_slo')], ['name' => 'Resolução', 'color' => '#14b8a6', 'values' => $serie('res_slo')]], $targetOf('ack_slo'), '%', 'Cumprimento de ACK e resolução nos últimos 6 meses', $drill('ack_slo', 'Cumprimento dos SLOs', '#3b82f6')))
    . $card('Tempo médio de ACK (min)', Chart::months($labels, [['name' => 'MTTA', 'color' => '#6366f1', 'values' => $serie('mtta'), 'type' => 'bar']], $targetOf('mtta'), 'min', 'MTTA por mês', $drill('mtta', 'Casos com ACK', '#6366f1')))
    . $card('Tempo médio de resolução (min)', Chart::months($labels, [['name' => 'MTTR', 'color' => '#0ea5e9', 'values' => $serie('mttr'), 'type' => 'bar']], $targetOf('mttr'), 'min', 'MTTR por mês', $drill('mttr', 'Casos resolvidos', '#0ea5e9')))
    . $card('Volume e prazos estourados', Chart::months($labels, [
        ['name' => 'Escalonamentos', 'color' => '#8b5cf6', 'values' => $serie('volume'), 'type' => 'bar'],
        ['name' => 'ACK estourado', 'color' => '#ef4444', 'values' => array_map(fn ($m) => Kpi::compute($m, $policy)['ack_breaches'], $months), 'type' => 'bar']], null, 'qtd', 'Volume por mês', $drill('volume', 'Escalonamentos abertos', '#8b5cf6')))
    . '</div>';

// ------------------------------------------------------------------ Tabela principal dos KPIs, por situação
$users = Ui::users();
$groups = [];
foreach (Kpi::STATUS as $st => [$label, $color]) {
    $rows = [];
    foreach ($board as $k) {
        $e = $k['eval'];
        if ($e['status'] !== $st) {
            continue;
        }
        $id = 'kpi' . (int) $k['id'];
        $url = Menu::url('/front/kpi.php?id=' . (int) $k['id'] . '&mes=' . $month);
        $hist = [];
        foreach (array_reverse($k['series'], true) as $m => $val) {
            $ev = Kpi::evaluate($k, $val);
            $hist[] = [Kpi::label($m), $ev['dev'] !== null ? 'desvio ' . Kpi::fmt($ev['dev'], $k['unit'], true) : Kpi::STATUS[$ev['status']][0], Ui::e(Kpi::fmt($val, $k['unit'])), '', Kpi::STATUS[$ev['status']][1]];
        }
        $acts = '';
        foreach ($k['actions'] as $a) {
            $acts .= Drawer::item($a['cause'], $a['plan'] . ($a['due_date'] ? ' · prazo ' . Ui::date($a['due_date']) : ''), Ui::e($a['status'] === 'done' ? 'Concluída' : 'Em aberto'), '', $a['status'] === 'done' ? '#22c55e' : '#f59e0b');
        }
        Drawer::add($id, $k['name'], 'ti-chart-dots', $color,
            Drawer::lead((string) $k['description']) . Drawer::list($hist, '', 'Meta', Ui::e(Kpi::fmt($e['target'], $k['unit'])))
            . ($acts ? Drawer::section('Tratativas do mês') . $acts : '') . Drawer::actions([['Abrir KPI', $url, 'ti-external-link', 'btn-primary']]));
        $rows[] = [
            'name' => $k['name'], 'url' => $url, 'drawer' => $id, 'late' => $st === 'bad',
            'sub' => ($k['kind'] === 'auto' ? 'Automático' : 'Manual') . ' · ' . ((int) $k['policies_id'] ? ($polNames[(int) $k['policies_id']] ?? 'Hierarquia') : 'Geral') . ($st === 'bad' && !$k['actions'] ? ' · sem tratativa' : ($k['actions'] ? ' · ' . count($k['actions']) . ' tratativa(s)' : '')),
            'cells' => [
                [Ui::e(Kpi::fmt($e['target'], $k['unit'])), 'esc-cell-val'],
                [Ui::e(Kpi::fmt($e['value'], $k['unit'])), 'esc-cell-val'],
                [Ui::e(Kpi::fmt($e['dev'], $k['unit'], true)), 'esc-cell-dl' . (in_array($st, ['bad', 'warn'], true) ? ' late' : '')],
                [Ui::e(Kpi::pctLabel($e['devPct'])), 'esc-cell-val'],
                [Ui::stCell($label, $color), 'esc-cell-st'],
                [Chart::spark($k['series'], $color), ''],
                [(int) $k['users_id_owner'] ? Ui::avatar($users[(int) $k['users_id_owner']] ?? '#' . $k['users_id_owner']) : Ui::avatar(''), ''],
            ],
        ];
    }
    if ($rows) {
        $groups[] = ['title' => $label, 'color' => $color, 'rows' => $rows];
    }
}
echo "<div class='esc-kpi-table'>" . Ui::mainTable([['Meta', '82px'], ['Realizado', '96px'], ['Desvio', '92px'], ['Desvio %', '72px'], ['Situação', '108px'], ['6 meses', '100px'], ['Resp.', '46px']], $groups, 'Nenhum KPI ativo. Crie o primeiro em "Novo KPI".') . '</div>';

// ------------------------------------------------------------------ tempos por hierarquia
$by = Kpi::byPolicy($month);
echo "<div class='card mt-4 mb-3'><div class='card-header'><h3 class='card-title'>Tempos e cumprimento por hierarquia</h3></div><div class='table-responsive'><table class='table table-vcenter card-table esc-nowrap'><thead><tr><th>Hierarquia</th><th>Casos</th><th>ACK no prazo</th><th>Resolução no prazo</th><th>MTTA</th><th>MTTR</th><th>Atraso médio ACK</th><th>Atraso médio resolução</th><th>Passou do N1</th></tr></thead><tbody>";
foreach ($by as $r) {
    echo '<tr><td><a href="' . Ui::e(Menu::url('/front/kpis.php?mes=' . $month . '&policy=' . $r['id'])) . '">' . Ui::e($r['name']) . '</a></td><td>' . (int) $r['total'] . '</td><td>' . Ui::e(Kpi::fmt($r['ack_slo'], '%')) . '</td><td>' . Ui::e(Kpi::fmt($r['res_slo'], '%'))
        . '</td><td>' . Ui::e(Kpi::fmt($r['mtta'], 'min')) . '</td><td>' . Ui::e(Kpi::fmt($r['mttr'], 'min')) . '</td><td>' . Ui::e(Kpi::fmt($r['ack_delay'], 'min')) . '</td><td>' . Ui::e(Kpi::fmt($r['res_delay'], 'min')) . '</td><td>' . Ui::e(Kpi::fmt($r['beyond_n1'], '%')) . '</td></tr>';
}
echo $by ? '' : "<tr><td colspan='9' class='text-center text-secondary'>Nenhum escalonamento no mês.</td></tr>";
echo '</tbody></table></div></div>';

// ------------------------------------------------------------------ todos os desvios por caso
echo "<div class='card mb-3' id='desvios'><div class='card-header'><h3 class='card-title'>Todos os desvios de prazo do mês (" . count($cases) . ")</h3></div><div class='table-responsive'><table class='table table-vcenter card-table table-hover'><thead><tr><th>Caso</th><th>Hierarquia</th><th>Severidade</th><th>Prazo</th><th>Limite</th><th>Levou</th><th>Atraso</th><th>% acima</th></tr></thead><tbody>";
foreach (array_slice($cases, ($page - 1) * $per, $per) as $c) {
    $sev = Escalation::severity($c['severity']);
    echo '<tr><td><a href="' . Ui::e(Escalation::url($c['id'])) . '">' . Ui::e($c['title']) . '</a><div class="small text-secondary">' . Ui::e($c['trace']) . ' · ' . Ui::e(Ui::dt($c['opened'])) . '</div></td><td>' . Ui::e($c['policy']) . '</td><td>' . Ui::badge($sev[0], $sev[1])
        . '</td><td>' . Ui::e($c['kind']) . '</td><td>' . Ui::e(Ui::dur($c['limit'])) . '</td><td>' . Ui::e(Ui::dur($c['spent'])) . '</td><td class="text-danger fw-bold">+' . Ui::e(Ui::dur($c['over'])) . '</td><td>' . (int) $c['pct'] . '%</td></tr>';
}
echo $cases ? '' : "<tr><td colspan='8' class='text-center text-secondary'>Nenhum prazo estourado no mês.</td></tr>";
echo '</tbody></table></div>' . Ui::pager(count($cases), $page, $per, ['mes' => $month, 'policy' => $policy]) . '</div>';

echo '</div>';
Menu::footer();
