<?php
/**
 * Confere o envio automático de KPIs em um GLPI de teste, SEM enviar e-mail (força o modo simulação e restaura no fim).
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php plugins/escalations/tests/kpisend.php
 */
$root = getenv('GLPI_ROOT') ?: '/var/www/glpi';
chdir($root);
require $root . '/vendor/autoload.php';
(new Glpi\Kernel\Kernel('production'))->boot();
use GlpiPlugin\Escalations\{KpiSend, KpiReport, Kpi, Engine, Settings, Outbox, Log};
global $DB;
$_SESSION['glpi_currenttime'] = date('Y-m-d H:i:s');
$fail = 0;
$ok = function (string $what, bool $cond) use (&$fail) { echo ($cond ? 'OK   ' : 'FALHA '), $what, "\n"; $fail += $cond ? 0 : 1; };
$base = ['frequency' => 'monthly', 'day' => 31, 'weekday' => 1, 'send_date' => null, 'send_time' => '08:00'];
$ok('mensal dia 31 cai no fim de fevereiro', KpiSend::nextRun($base, '2027-02-01 00:00:00') === '2027-02-28 08:00:00');
$ok('mensal depois do horário vai para o mês seguinte', KpiSend::nextRun(['day' => 5] + $base, '2027-01-05 08:00:00') === '2027-02-05 08:00:00');
$ok('semanal acha a próxima segunda', KpiSend::nextRun(['frequency' => 'weekly'] + $base, '2026-12-23 10:00:00') === '2026-12-28 08:00:00');
$ok('data única no passado não dispara', KpiSend::nextRun(['frequency' => 'once', 'send_date' => '2026-01-01'] + $base, '2026-12-23 10:00:00') === null);

$sink = Settings::get('sink');
$outbox = Settings::get('outbox');
Settings::set(['sink' => trim($sink . ',email', ','), 'outbox' => '1']);
$id = 0;
try {
    $id = KpiSend::save(['name' => '[Teste ESC] envio', 'frequency' => 'once', 'send_date' => date('Y-m-d', strtotime('+1 day')), 'send_time' => '08:00', 'emails' => 'teste@example.com', 'is_active' => 1]);
    $ok('agenda salva com próximo disparo', !empty(KpiSend::get($id)['next_run_at']));
    $DB->update(KpiSend::TABLE, ['next_run_at' => date('Y-m-d H:i:s', time() - 60), 'send_date' => date('Y-m-d', strtotime('-1 day'))], ['id' => $id]);
    Engine::tick();
    $s = KpiSend::get($id);
    $ok('motor disparou a agenda vencida (simulado): ' . $s['last_info'], $s['last_status'] === 'sim');
    $ok('data única fica concluída e sem próximo disparo', !$s['is_active'] && $s['next_run_at'] === null);
    $ok('cópia na Caixa de saída', countElementsInTable(Outbox::TABLE, ['trace_id' => "KPI-$id"]) === 1);
    KpiSend::runDue();
    $ok('não envia duas vezes', countElementsInTable(Outbox::TABLE, ['trace_id' => "KPI-$id"]) === 1);
    $pdf = KpiReport::pdf(KpiReport::data(KpiSend::refMonth($s), 0), 'Teste');
    $em = KpiSend::compose($s, ['email' => 'teste@example.com', 'name' => ''], KpiSend::refMonth($s), $pdf)->getEmail();
    $att = $em->getAttachments();
    $ok('e-mail montado com o PDF anexo', count($att) === 1 && $att[0]->getBody() === $pdf && str_starts_with($pdf, '%PDF'));
} finally {
    if ($id) {
        KpiSend::delete($id);
        $DB->delete(Outbox::TABLE, ['trace_id' => "KPI-$id"]);
        $DB->delete(Log::TABLE, ['message' => ['LIKE', '%[Teste ESC] envio%']]);
    }
    Settings::set(['sink' => $sink, 'outbox' => $outbox]);
}
echo $fail ? "$fail falha(s)\n" : "tudo certo\n";
exit($fail ? 1 : 0);
