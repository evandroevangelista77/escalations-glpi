<?php

/** Envio automático do PDF de KPIs: agendas com destinatários e data. */

use GlpiPlugin\Escalations\Channels;
use GlpiPlugin\Escalations\Drawer;
use GlpiPlugin\Escalations\KpiSend;
use GlpiPlugin\Escalations\Menu;
use GlpiPlugin\Escalations\Policy;
use GlpiPlugin\Escalations\Settings;
use GlpiPlugin\Escalations\Ui;
use GlpiPlugin\Escalations\Views;

Menu::guard(false, true);
$self = Menu::url('/front/kpi_envio.php');
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$send = $id ? KpiSend::get($id) : null;
if ($id && !$send) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

// ------------------------------------------------------------------ gravação (o redirecionamento fica fora do try/catch)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = (string) ($_POST['action'] ?? '');
    $go = $self . ($id ? '?id=' . $id : '?novo=1');
    $msg = '';
    $err = '';
    try {
        switch ($do) {
            case 'save':
                $id = KpiSend::save($_POST, $id);
                $go = $self . '?id=' . $id;
                $saved = KpiSend::get($id);
                $msg = 'Envio salvo.' . ($saved['next_run_at'] ? ' Próximo disparo: ' . Ui::dt($saved['next_run_at']) . '.' : ' Está pausado.');
                break;
            case 'delete':
                KpiSend::delete($id);
                $go = $self;
                $msg = 'Envio excluído.';
                break;
            case 'now':
                if (!$send) {
                    throw new RuntimeException('Salve o envio antes.', 422);
                }
                $r = KpiSend::send($send);
                $r['status'] === 'fail' ? $err = $r['info'] : $msg = $r['info'];
                break;
            default:
                throw new RuntimeException('Ação desconhecida.', 422);
        }
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
    Session::addMessageAfterRedirect(htmlescape($err !== '' ? $err : $msg), false, $err !== '' ? ERROR : INFO);
    Html::redirect($go);
}

Menu::header('Envio automático de KPIs', 'kpis');
$form = $send !== null || isset($_GET['novo']);
$users = Ui::users();
$polNames = array_map(fn ($p) => $p['name'], Policy::all());

echo "<div class='esc-dash'>";
echo Ui::title('Envio automático de KPIs', 'O PDF executivo vai por e-mail, sozinho, para quem você escolher, na data configurada.',
    Ui::button('Voltar aos KPIs', Menu::url('/front/kpis.php'), 'ti-arrow-left', 'btn-outline-secondary') . Ui::button('Novo envio', $self . '?novo=1', 'ti-plus', 'btn-primary'));
echo Views::engineBanner();
if (Channels::sinked('email')) {
    echo "<div class='alert alert-info'>O e-mail está em <b>modo simulação</b> (Configurações): o relatório é montado e registrado na Caixa de saída, mas nada é enviado.</div>";
} elseif (!Settings::bool('mail_enabled') || empty($CFG_GLPI['notifications_mailing'])) {
    echo "<div class='alert alert-warning'>O e-mail está desligado. Ligue o canal em Configurações e as notificações por e-mail do GLPI para os envios saírem.</div>";
}

// ------------------------------------------------------------------ cartões (cada um abre a lista por trás do número)
$all = KpiSend::all();
$item = fn (array $s, string $right) => [$s['name'], KpiSend::when($s) . ($s['next_run_at'] ? ' · próximo ' . Ui::dt($s['next_run_at']) : ''), Ui::e($right), $self . '?id=' . (int) $s['id'], KpiSend::STATUS[$s['last_status']][1] ?? '#64748b'];
$active = array_values(array_filter($all, fn ($s) => $s['is_active']));
$sentOk = array_values(array_filter($all, fn ($s) => in_array($s['last_status'], ['ok', 'sim'], true)));
$failed = array_values(array_filter($all, fn ($s) => in_array($s['last_status'], ['fail', 'partial'], true)));
$next = array_values(array_filter($active, fn ($s) => $s['next_run_at']));
usort($next, fn ($a, $b) => strcmp($a['next_run_at'], $b['next_run_at']));
foreach ([['ks-active', 'Envios ativos', '#3b82f6', $active, 'Agendas que disparam sozinhas.'], ['ks-next', 'Próximos disparos', '#8b5cf6', $next, 'Na ordem em que vão sair.'],
    ['ks-ok', 'Último envio com sucesso', '#22c55e', $sentOk, 'Inclui envios simulados.'], ['ks-fail', 'Último envio com problema', '#ef4444', $failed, 'Abra para ver o motivo.']] as [$key, $title, $color, $list, $lead]) {
    Drawer::add($key, $title, 'ti-mail-forward', $color, Drawer::list(array_map(fn ($s) => $item($s, (string) (KpiSend::STATUS[$s['last_status']][0] ?? '')), $list), $lead, 'Envios', (string) count($list), 'Nenhum envio nesta condição.'));
}
echo "<div class='esc-kpis'>"
    . Ui::kpi('Envios ativos', (string) count($active), count($all) . ' cadastrado(s)', '#3b82f6', 'ks-active')
    . Ui::kpi('Próximo disparo', $next ? Ui::date($next[0]['next_run_at']) : '—', $next ? $next[0]['name'] : 'nada agendado', '#8b5cf6', 'ks-next')
    . Ui::kpi('Com sucesso', (string) count($sentOk), 'no último envio', '#22c55e', 'ks-ok')
    . Ui::kpi('Com problema', (string) count($failed), 'no último envio', '#ef4444', 'ks-fail') . '</div>';

// ------------------------------------------------------------------ formulário
if ($form) {
    $v = $send ?? ['name' => '', 'users' => '', 'emails' => '', 'frequency' => 'monthly', 'day' => 5, 'weekday' => 1, 'send_date' => '', 'send_time' => '08:00', 'ref' => 'previous', 'policies_id' => 0, 'message' => '', 'is_active' => 1];
    $days = array_combine(range(1, 31), array_map(fn ($d) => 'Dia ' . $d, range(1, 31)));
    $when = fn (string $freq, string $html) => "<div class='col-md-3' data-freq='$freq'>$html</div>";
    echo Ui::formOpen($self . ($id ? '?id=' . $id : '?novo=1'), 'card mb-3');
    echo Ui::input('id', $id, 'hidden');
    echo "<div class='card-header'><h3 class='card-title'>" . ($send ? 'Editar envio' : 'Novo envio') . "</h3></div><div class='card-body'><div class='row g-3'>"
        . Ui::field('Nome do envio', Ui::input('name', $v['name'], 'text', "required maxlength='150' placeholder='Ex.: Diretoria, fechamento do mês'"), 'col-md-6')
        . Ui::field('Mês do relatório', Ui::select('ref', KpiSend::REFS, $v['ref']), 'col-md-3')
        . Ui::field('Hierarquia', Ui::select('policies_id', $polNames, (int) $v['policies_id'] ?: '', '', 'Todas'), 'col-md-3')
        . Ui::field('Frequência', Ui::select('frequency', KpiSend::FREQUENCIES, $v['frequency'], 'data-freq-select'), 'col-md-3')
        . $when('monthly', "<label class='form-label'>Dia do mês</label>" . Ui::select('day', $days, (int) $v['day']) . "<div class='form-hint small text-secondary'>29 a 31 caem no último dia do mês.</div>")
        . $when('weekly', "<label class='form-label'>Dia da semana</label>" . Ui::select('weekday', KpiSend::WEEKDAYS, (int) $v['weekday']))
        . $when('once', "<label class='form-label'>Data</label>" . Ui::input('send_date', (string) $v['send_date'], 'date'))
        . Ui::field('Horário', Ui::input('send_time', $v['send_time'], 'time', 'required'), 'col-md-3')
        . Ui::field('Quem recebe (usuários do GLPI)', Ui::multi('users', $users, KpiSend::userIds($v), 8), 'col-md-6', 'Ctrl ou Cmd para marcar vários.')
        . Ui::field('Outros e-mails', "<textarea class='form-control' name='emails' rows='7' placeholder='um por linha'>" . Ui::e($v['emails']) . '</textarea>', 'col-md-6', 'O relatório é confidencial: confira os endereços de fora.')
        . Ui::field('Mensagem no e-mail (opcional)', "<textarea class='form-control' name='message' rows='3' maxlength='2000'>" . Ui::e($v['message']) . '</textarea>', 'col-12')
        . "<div class='col-12'>" . Ui::check('is_active', (bool) $v['is_active'], 'Ativo: enviar automaticamente') . '</div>';
    echo '</div>';
    if ($send && $send['last_run_at']) {
        [$label, $color] = KpiSend::STATUS[$send['last_status']] ?? KpiSend::STATUS[''];
        echo "<div class='mt-3 small'>Último envio em " . Ui::e(Ui::dt($send['last_run_at'])) . ': ' . Ui::badge($label, $color) . ' ' . Ui::e($send['last_info']) . '</div>';
    }
    echo "</div><div class='card-footer d-flex justify-content-between flex-wrap gap-2'><div>"
        . ($send ? Ui::submit('Excluir', 'action', 'delete', 'ti-trash', 'btn-outline-danger', "data-confirm='Excluir este envio automático?' formnovalidate") : '') . "</div><div class='d-flex gap-2'>"
        . ($send ? Ui::submit('Enviar agora', 'action', 'now', 'ti-send', 'btn-outline-primary', "data-confirm='Enviar o relatório agora para os destinatários salvos?' formnovalidate") : '')
        . Ui::submit('Salvar', 'action', 'save', 'ti-device-floppy') . '</div></div>';
    Ui::closeForm();
}

// ------------------------------------------------------------------ lista
$groups = [];
foreach ([[1, 'Ativos', '#22c55e'], [0, 'Pausados ou concluídos', '#64748b']] as [$flag, $title, $color]) {
    $rows = [];
    foreach ($all as $s) {
        if ((int) $s['is_active'] !== $flag) {
            continue;
        }
        [$label, $stColor] = KpiSend::STATUS[$s['last_status']] ?? KpiSend::STATUS[''];
        $names = array_merge(array_map(fn ($u) => Ui::userName($u), KpiSend::userIds($s)), KpiSend::parseEmails((string) $s['emails'])[0]);
        $key = 'ks-' . (int) $s['id'];
        Drawer::add($key, $s['name'], 'ti-mail-forward', $stColor,
            Drawer::item('Quando', KpiSend::when($s) . ($s['next_run_at'] ? ' · próximo ' . Ui::dt($s['next_run_at']) : ''), '', '', '#8b5cf6')
            . Drawer::item('Relatório', KpiSend::REFS[$s['ref']] . ' · ' . ($polNames[(int) $s['policies_id']] ?? 'Todas as hierarquias'), '', '', '#3b82f6')
            . Drawer::item('Quem recebe (' . count($names) . ')', implode(', ', $names), '', '', '#64748b')
            . Drawer::item('Último envio', $s['last_run_at'] ? Ui::dt($s['last_run_at']) . ' · ' . $s['last_info'] : 'Ainda não enviado', Ui::e($label), '', $stColor)
            . Drawer::actions([['Abrir envio', $self . '?id=' . (int) $s['id'], 'ti-external-link', 'btn-primary']]));
        $rows[] = ['name' => $s['name'], 'sub' => count($names) . ' destinatário(s) · ' . KpiSend::REFS[$s['ref']], 'url' => $self . '?id=' . (int) $s['id'], 'drawer' => $key, 'cells' => [
            [Ui::e(KpiSend::when($s)), ''], [Ui::e($s['next_run_at'] ? Ui::dt($s['next_run_at']) : '—'), ''], [Ui::e($s['last_run_at'] ? Ui::dt($s['last_run_at']) : '—'), ''], [Ui::stCell($label, $stColor), 'esc-st'],
        ]];
    }
    if ($rows) {
        $groups[] = ['title' => $title, 'color' => $color, 'rows' => $rows];
    }
}
echo Ui::mainTable([['Quando', '200px'], ['Próximo', '150px'], ['Último', '150px'], ['Situação', '130px']], $groups, 'Nenhum envio automático. Clique em "Novo envio".');
echo '</div>';
Menu::footer();
