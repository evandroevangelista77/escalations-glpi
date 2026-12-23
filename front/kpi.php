<?php

use GlpiPlugin\Escalations\Chart;
use GlpiPlugin\Escalations\Drawer;
use GlpiPlugin\Escalations\Kpi;
use GlpiPlugin\Escalations\Menu;
use GlpiPlugin\Escalations\Policy;
use GlpiPlugin\Escalations\Ui;

Menu::guard(false, false, 'slo');
$self = Menu::url('/front/kpi.php');
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$kpi = $id ? Kpi::get($id) : null;
if ($id && !$kpi) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}
$month = Kpi::period((string) ($_GET['mes'] ?? $_POST['period'] ?? ''));

// ------------------------------------------------------------------ gravação (o redirecionamento fica fora do try/catch)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = (string) ($_POST['action'] ?? '');
    $allowed = in_array($do, ['save', 'delete'], true) ? Kpi::canManage() : ($kpi && Kpi::canFill($kpi));
    if (!$allowed) {
        throw new \Glpi\Exception\Http\AccessDeniedHttpException();
    }
    $go = $self . ($id ? '?id=' . $id . '&mes=' . $month : '?novo=1');
    $msg = '';
    $err = '';
    try {
        switch ($do) {
            case 'save':
                $id = Kpi::save($_POST, $id);
                $go = $self . '?id=' . $id . '&mes=' . $month;
                $msg = 'KPI salvo.' . (($_POST['kind'] ?? '') === 'manual' ? ' Agora lance o valor do mês.' : '');
                break;
            case 'delete':
                Kpi::delete($id);
                $go = Menu::url('/front/kpis.php');
                $msg = 'KPI excluído.';
                break;
            case 'value':
                Kpi::setValue($id, (string) ($_POST['period'] ?? ''), $_POST['value'] ?? '', (string) ($_POST['comment'] ?? ''));
                $msg = 'Lançamento gravado.';
                break;
            case 'plan':
                Kpi::saveAction($id, $_POST);
                $msg = 'Tratativa registrada.';
                break;
            case 'toggle':
                Kpi::toggleAction($id, (int) ($_POST['action_id'] ?? 0));
                $msg = 'Tratativa atualizada.';
                break;
            default:
                throw new RuntimeException('Ação desconhecida.', 422);
        }
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
    Session::addMessageAfterRedirect($err !== '' ? $err : $msg, false, $err !== '' ? ERROR : INFO);
    Html::redirect($go);
}

Menu::header($kpi ? $kpi['name'] : 'Novo KPI', 'kpis');
$users = Ui::users();
$polNames = array_map(fn ($p) => $p['name'], Policy::all());
$back = Ui::button('Voltar', Menu::url('/front/kpis.php?mes=' . $month), 'ti-arrow-left', 'btn-outline-secondary');
echo "<div class='esc-dash'>";
echo Ui::title($kpi ? $kpi['name'] : 'Novo KPI', $kpi ? (string) $kpi['description'] : 'Automático usa um cálculo pronto do plugin; manual recebe um valor lançado por mês.', $back);

$plain = fn ($v) => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float) $v, 2, ',', ''), '0'), ',');

if ($kpi) {
    $months = Kpi::months($month, 12);
    $series = [];
    foreach ($months as $m) {
        $series[$m] = Kpi::value($kpi, $m);
    }
    $e = Kpi::evaluate($kpi, $series[$month]);
    [$stLabel, $stColor] = Kpi::STATUS[$e['status']];
    $pol = (int) $kpi['policies_id'];
    $hist = '';
    foreach (array_reverse($series, true) as $m => $val) {
        $ev = Kpi::evaluate($kpi, $val);
        $hist .= Drawer::item(Kpi::label($m), $ev['dev'] !== null ? 'desvio ' . Kpi::fmt($ev['dev'], $kpi['unit'], true) : Kpi::STATUS[$ev['status']][0], Ui::e(Kpi::fmt($val, $kpi['unit'])),
            $self . '?id=' . $id . '&mes=' . $m, Kpi::STATUS[$ev['status']][1]);
    }
    $acts = '';
    foreach (Kpi::actions($id, $month) as $a) {
        $acts .= Drawer::item($a['cause'], $a['plan'] . ($a['due_date'] ? ' · prazo ' . Ui::date($a['due_date']) : ''), Ui::e($a['status'] === 'done' ? 'Concluída' : 'Em aberto'), '', $a['status'] === 'done' ? '#22c55e' : '#f59e0b');
    }
    $actsHtml = Drawer::section('Tratativas do mês') . ($acts ?: "<div class='text-secondary'>Nenhuma tratativa registrada.</div>");
    if ($kpi['kind'] === 'auto') {
        if ($kpi['code'] === 'ticket_sla') {
            $tk = Kpi::monthTickets($month);
            $behind = Drawer::tickets($tk, 'Chamados com prazo abertos no mês.', (string) count($tk));
        } else {
            [$lead, $cs] = Kpi::casesFor((string) $kpi['code'], $month, $pol);
            $behind = Drawer::cases($cs, $lead, null, null, 'Nenhum caso no mês.');
        }
    } else {
        $launch = Kpi::values($id)[$month] ?? null;
        $behind = $launch
            ? Drawer::item('Lançado por ' . Ui::userName((int) $launch['users_id']), Ui::dt($launch['date_mod']) . ($launch['comment'] ? ' · ' . $launch['comment'] : ''), Ui::e(Kpi::fmt((float) $launch['value'], $kpi['unit'])))
            : "<div class='text-secondary'>Nenhum valor lançado para " . Ui::e(Kpi::label($month)) . '.</div>';
    }
    $margin = $plain($kpi['margin']) ?: '0';
    $up = $kpi['direction'] === 'up';
    Drawer::add('d-status', 'Situação em ' . Kpi::label($month), 'ti-traffic-lights', $stColor, Drawer::lead('Verde: ' . ($up ? 'igual ou acima' : 'igual ou abaixo') . ' da meta. Amarelo: fora da meta por até ' . $margin . ' (margem). Vermelho: além da margem.')
        . Drawer::item('Realizado', '', Ui::e(Kpi::fmt($e['value'], $kpi['unit']))) . Drawer::item('Meta', '', Ui::e(Kpi::fmt($e['target'], $kpi['unit']))) . $actsHtml);
    Drawer::add('d-value', 'Realizado em ' . Kpi::label($month), 'ti-chart-bar', '#3b82f6', ($kpi['description'] ? Drawer::lead((string) $kpi['description']) : '') . $behind);
    Drawer::add('d-target', 'Meta e medição', 'ti-target', '#6366f1', Drawer::lead((string) $kpi['description'] ?: 'Sem descrição de como é medido.')
        . Drawer::item('Meta', '', Ui::e(Kpi::fmt($e['target'], $kpi['unit']))) . Drawer::item('Margem de atenção', '', Ui::e($margin)) . Drawer::item('Sentido', '', Ui::e(Kpi::DIRECTIONS[$kpi['direction']]))
        . Drawer::item('Abrangência', '', Ui::e($pol ? ($polNames[$pol] ?? 'Hierarquia') : 'Todas as hierarquias'))
        . Drawer::item('Responsável', '', Ui::e((int) $kpi['users_id_owner'] ? Ui::userName((int) $kpi['users_id_owner']) : '— ninguém —')));
    Drawer::add('d-dev', 'Desvio mês a mês', 'ti-chart-line', $stColor, Drawer::lead('Desvio = realizado − meta. Clique num mês para abri-lo.') . $hist . $actsHtml);

    echo "<div class='esc-kpis'>"
        . Ui::kpi('Situação em ' . Kpi::label($month), Ui::e($stLabel), $kpi['kind'] === 'auto' ? 'cálculo automático' : 'lançamento manual', $stColor, 'd-status')
        . Ui::kpi('Realizado', Ui::e(Kpi::fmt($e['value'], $kpi['unit'])), Kpi::DIRECTIONS[$kpi['direction']], '#3b82f6', 'd-value')
        . Ui::kpi('Meta', Ui::e(Kpi::fmt($e['target'], $kpi['unit'])), 'margem de atenção: ' . $plain($kpi['margin']), '#6366f1', 'd-target')
        . Ui::kpi('Desvio', Ui::e(Kpi::fmt($e['dev'], $kpi['unit'], true)), $e['devPct'] === null ? '' : Kpi::pctLabel($e['devPct']) . ' sobre a meta', $stColor, 'd-dev')
        . '</div>';
    $keys = [];
    foreach ($months as $m) {
        $ev = Kpi::evaluate($kpi, $series[$m]);
        $body = Drawer::item('Realizado', '', Ui::e(Kpi::fmt($ev['value'], $kpi['unit'])), '', Kpi::STATUS[$ev['status']][1])
            . Drawer::item('Meta', '', Ui::e(Kpi::fmt($ev['target'], $kpi['unit']))) . Drawer::item('Desvio', Kpi::STATUS[$ev['status']][0], Ui::e(Kpi::fmt($ev['dev'], $kpi['unit'], true)));
        if ($kpi['kind'] === 'auto' && $kpi['code'] !== 'ticket_sla') {
            [$lead, $cs] = Kpi::casesFor((string) $kpi['code'], $m, $pol);
            $body .= Drawer::section('Casos do mês') . Drawer::cases($cs, $lead, null, null, 'Nenhum caso no mês.', 15);
        }
        Drawer::add("ch-$m", $kpi['name'] . ' · ' . Kpi::label($m), 'ti-chart-bar', Kpi::STATUS[$ev['status']][1], $body . Drawer::actions([['Abrir o mês', $self . '?id=' . $id . '&mes=' . $m, 'ti-calendar', 'btn-primary']]));
        $keys[] = "ch-$m";
    }
    Html::requireJs('charts');
    echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'>Evolução (12 meses)</h3></div><div class='card-body esc-chart-wide'>"
        . Chart::months(array_map([Kpi::class, 'label'], $months), [['name' => $kpi['name'], 'color' => '#3b82f6', 'values' => array_values($series)]], $e['target'], $kpi['unit'], 'Evolução do KPI', $keys) . '</div></div>';

    $fill = Kpi::canFill($kpi);
    if ($kpi['kind'] === 'manual') {
        $vals = Kpi::values($id);
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'>Lançamentos</h3></div>";
        if ($fill) {
            echo "<div class='card-body'>" . Ui::formOpen($self . '?id=' . $id) . "<input type='hidden' name='id' value='$id'><input type='hidden' name='action' value='value'><div class='row g-3'>"
                . Ui::field('Mês', Ui::input('period', $month, 'month', "required max='" . date('Y-m') . "'"), 'col-md-3')
                . Ui::field('Valor (' . $kpi['unit'] . ')', Ui::input('value', $plain($vals[$month]['value'] ?? ''), 'text', "inputmode='decimal'"), 'col-md-3', 'Em branco apaga o lançamento do mês.')
                . Ui::field('Comentário', Ui::input('comment', $vals[$month]['comment'] ?? '', 'text', "maxlength='500'"), 'col-md-4')
                . "<div class='col-md-2'><label class='form-label'>&nbsp;</label>" . Ui::submit('Lançar', 'go', '1', 'ti-check') . '</div></div>';
            Ui::closeForm();
            echo '</div>';
        }
        echo "<div class='table-responsive'><table class='table table-vcenter card-table table-sm'><thead><tr><th>Mês</th><th>Valor</th><th>Situação</th><th>Comentário</th><th>Lançado por</th></tr></thead><tbody>";
        foreach (array_reverse($vals, true) as $m => $r) {
            $ev = Kpi::evaluate($kpi, (float) $r['value']);
            echo '<tr><td><a href="' . Ui::e($self . '?id=' . $id . '&mes=' . $m) . '">' . Ui::e(Kpi::label($m)) . '</a></td><td>' . Ui::e(Kpi::fmt((float) $r['value'], $kpi['unit'])) . '</td><td>' . Ui::badge(Kpi::STATUS[$ev['status']][0], Kpi::STATUS[$ev['status']][1])
                . '</td><td>' . Ui::e($r['comment']) . '</td><td>' . Ui::e(Ui::userName((int) $r['users_id'])) . '<div class="small text-secondary">' . Ui::e(Ui::dt($r['date_mod'])) . '</div></td></tr>';
        }
        echo $vals ? '' : "<tr><td colspan='5' class='text-center text-secondary'>Nenhum valor lançado ainda.</td></tr>";
        echo '</tbody></table></div></div>';
    }

    // tratativas do desvio
    echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'>Tratativas dos desvios (causa e plano de ação)</h3></div>";
    if (in_array($e['status'], ['bad', 'warn'], true) && !Kpi::actions($id, $month)) {
        echo "<div class='card-body pb-0'><div class='esc-todo'>" . Ui::e(Kpi::label($month)) . ' está "' . Ui::e($stLabel) . '" e ainda não tem tratativa.</div></div>';
    }
    if ($fill) {
        echo "<div class='card-body'>" . Ui::formOpen($self . '?id=' . $id . '&mes=' . $month) . "<input type='hidden' name='id' value='$id'><input type='hidden' name='action' value='plan'><div class='row g-3'>"
            . Ui::field('Mês do desvio', Ui::input('period', $month, 'month', 'required'), 'col-md-3')
            . Ui::field('Responsável', Ui::select('users_id', $users, $kpi['users_id_owner'] ?: '', '', '— ninguém —'), 'col-md-5')
            . Ui::field('Prazo', Ui::input('due_date', '', 'date'), 'col-md-4')
            . Ui::field('Causa do desvio', "<textarea class='form-control' name='cause' rows='2' required></textarea>", 'col-md-6')
            . Ui::field('Plano de ação', "<textarea class='form-control' name='plan' rows='2' required></textarea>", 'col-md-6')
            . "<div class='col-12'>" . Ui::submit('Registrar tratativa', 'go', '1', 'ti-plus') . '</div></div>';
        Ui::closeForm();
        echo '</div>';
    }
    echo "<div class='table-responsive'><table class='table table-vcenter card-table table-sm'><thead><tr><th>Mês</th><th>Causa</th><th>Plano de ação</th><th>Responsável</th><th>Prazo</th><th>Situação</th><th></th></tr></thead><tbody>";
    $acts = Kpi::actions($id);
    foreach ($acts as $a) {
        $late = $a['status'] === 'open' && $a['due_date'] && $a['due_date'] < date('Y-m-d');
        echo '<tr><td>' . Ui::e(Kpi::label($a['period'])) . '</td><td>' . Ui::e($a['cause']) . '</td><td>' . Ui::e($a['plan']) . '</td><td>' . Ui::e(Ui::userName((int) $a['users_id'])) . '</td><td' . ($late ? " class='text-danger fw-bold'" : '') . '>' . Ui::e(Ui::date($a['due_date']))
            . '</td><td>' . Ui::badge($a['status'] === 'done' ? 'Concluída' : ($late ? 'Atrasada' : 'Em aberto'), $a['status'] === 'done' ? '#22c55e' : ($late ? '#ef4444' : '#f59e0b')) . '</td><td>';
        if ($fill) {
            echo Ui::formOpen($self . '?id=' . $id . '&mes=' . $month, 'd-inline') . "<input type='hidden' name='id' value='$id'><input type='hidden' name='action' value='toggle'><input type='hidden' name='action_id' value='" . (int) $a['id'] . "'>"
                . Ui::submit($a['status'] === 'done' ? 'Reabrir' : 'Concluir', 'go', '1', $a['status'] === 'done' ? 'ti-rotate' : 'ti-check', 'btn-sm btn-outline-secondary');
            Ui::closeForm();
        }
        echo '</td></tr>';
    }
    echo $acts ? '' : "<tr><td colspan='7' class='text-center text-secondary'>Nenhuma tratativa registrada.</td></tr>";
    echo '</tbody></table></div></div>';
}

// ------------------------------------------------------------------ definição
if (Kpi::canManage()) {
    $k = $kpi ?: ['name' => '', 'kind' => 'manual', 'code' => '', 'unit' => '%', 'direction' => 'up', 'target' => '', 'margin' => 5, 'policies_id' => 0, 'users_id_owner' => 0, 'description' => '', 'is_active' => 1];
    echo Ui::formOpen($self . ($id ? '?id=' . $id . '&mes=' . $month : '?novo=1'), 'card mb-3') . "<input type='hidden' name='id' value='$id'><input type='hidden' name='action' value='save'>"
        . "<div class='card-header'><h3 class='card-title'>Definição e meta</h3></div><div class='card-body'><div class='row g-3'>";
    if (!$kpi) {
        echo Ui::field('Como o valor é obtido', Ui::select('kind', ['manual' => 'Manual (lançado por mês)', 'auto' => 'Automático (calculado pelo plugin)'], $k['kind']), 'col-md-4')
            . Ui::field('Cálculo automático', Ui::select('code', array_map(fn ($a) => $a[0], Kpi::AUTO), '', '', '— só para automático —'), 'col-md-8', 'Unidade, sentido e fórmula vêm do cálculo escolhido.');
    }
    echo Ui::field('Nome', Ui::input('name', $k['name'], 'text', "maxlength='150' placeholder='em branco no automático usa o nome do cálculo'"), 'col-md-8')
        . Ui::field('Responsável', Ui::select('users_id_owner', $users, $k['users_id_owner'] ?: '', '', '— ninguém —'), 'col-md-4', 'Pode lançar valores e tratativas.');
    if (!$kpi || $kpi['kind'] === 'manual') {
        echo Ui::field('Unidade (manual)', Ui::select('unit', Kpi::UNITS, $k['unit']), 'col-md-4')
            . Ui::field('Sentido (manual)', Ui::select('direction', Kpi::DIRECTIONS, $k['direction']), 'col-md-4');
    }
    echo Ui::field('Meta', Ui::input('target', $plain($k['target']), 'text', "inputmode='decimal'"), 'col-md-2', 'Em branco = sem meta.')
        . Ui::field('Margem de atenção', Ui::input('margin', $plain($k['margin']), 'text', "inputmode='decimal'"), 'col-md-2', 'Quanto pode passar antes de ficar vermelho.')
        . Ui::field('Hierarquia', Ui::select('policies_id', $polNames, $k['policies_id'] ?: '', '', 'Todas'), 'col-md-4', 'No automático, calcula só essa hierarquia.')
        . Ui::field('Como é medido', "<textarea class='form-control' name='description' rows='2'>" . Ui::e($k['description']) . '</textarea>', 'col-12')
        . "<div class='col-md-3'>" . Ui::check('is_active', (bool) $k['is_active'], 'KPI ativo') . '</div>'
        . "</div></div><div class='card-footer d-flex justify-content-between'><div>" . ($kpi ? Ui::submit('Excluir', 'action', 'delete', 'ti-trash', 'btn-outline-danger', "data-confirm='Excluir este KPI, seus lançamentos e tratativas?'") : '') . '</div>'
        . Ui::submit('Salvar', 'go', '1', 'ti-device-floppy') . '</div>';
    Ui::closeForm();
}
echo '</div>';
Menu::footer();
