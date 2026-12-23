<?php

namespace GlpiPlugin\Escalations;

use DateTimeImmutable;
use GLPIMailer;
use RuntimeException;
use Symfony\Component\Mime\Address;
use Throwable;

/**
 * Envio automático do PDF executivo de KPIs: cada agenda tem destinatários e data (mensal, semanal ou data única).
 * O motor (a cada minuto) envia o que venceu; a próxima data é reservada antes do envio, para nunca mandar duas vezes.
 */
class KpiSend
{
    public const TABLE = 'glpi_plugin_escalations_kpisends';
    public const FREQUENCIES = ['monthly' => 'Todo mês', 'weekly' => 'Toda semana', 'once' => 'Uma única vez'];
    public const WEEKDAYS = [1 => 'Segunda-feira', 2 => 'Terça-feira', 3 => 'Quarta-feira', 4 => 'Quinta-feira', 5 => 'Sexta-feira', 6 => 'Sábado', 7 => 'Domingo'];
    public const REFS = ['previous' => 'Mês anterior (fechado)', 'current' => 'Mês corrente (parcial)'];
    public const STATUS = ['ok' => ['Enviado', '#22c55e'], 'sim' => ['Simulado', '#3b82f6'], 'partial' => ['Parcial', '#f59e0b'], 'fail' => ['Falhou', '#ef4444'], '' => ['Nunca enviado', '#64748b']];
    private const RETRY_MIN = 30;
    private const MAX_RETRIES = 3;

    public static function all(): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => self::TABLE, 'ORDER' => ['is_active DESC', 'next_run_at', 'name']]), false);
    }

    public static function get(int $id): ?array
    {
        global $DB;
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id]]) as $r) {
            return $r;
        }
        return null;
    }

    public static function userIds(array $s): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) ($s['users'] ?? '')))));
    }

    /** Endereços avulsos, um por linha, vírgula ou ponto e vírgula. Devolve [válidos, inválidos]. */
    public static function parseEmails(string $text): array
    {
        $ok = [];
        $bad = [];
        foreach (preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY) as $m) {
            if (filter_var($m, FILTER_VALIDATE_EMAIL)) {
                $ok[strtolower($m)] = $m;
            } else {
                $bad[] = $m;
            }
        }
        return [array_values($ok), $bad];
    }

    /** Próximo disparo estritamente depois de $after (Y-m-d H:i:s) ou null quando não há mais. */
    public static function nextRun(array $s, string $after): ?string
    {
        $time = preg_match('/^\d{2}:\d{2}$/', (string) $s['send_time']) ? $s['send_time'] : '08:00';
        $from = new DateTimeImmutable($after);
        if ($s['frequency'] === 'once') {
            $at = $s['send_date'] ? new DateTimeImmutable($s['send_date'] . ' ' . $time . ':00') : null;
            return $at && $at > $from ? $at->format('Y-m-d H:i:s') : null;
        }
        if ($s['frequency'] === 'weekly') {
            $day = $from->setTime((int) substr($time, 0, 2), (int) substr($time, 3, 2));
            for ($i = 0; $i <= 7; $i++) {
                $at = $day->modify("+$i day");
                if ((int) $at->format('N') === (int) $s['weekday'] && $at > $from) {
                    return $at->format('Y-m-d H:i:s');
                }
            }
            return null;
        }
        // mensal: dia 29 a 31 cai no último dia dos meses mais curtos
        $first = $from->modify('first day of this month');
        for ($i = 0; $i <= 2; $i++) {
            $m = $first->modify("+$i month");
            $at = $m->setDate((int) $m->format('Y'), (int) $m->format('n'), min(max(1, (int) $s['day']), (int) $m->format('t')))
                ->setTime((int) substr($time, 0, 2), (int) substr($time, 3, 2));
            if ($at > $from) {
                return $at->format('Y-m-d H:i:s');
            }
        }
        return null;
    }

    public static function refMonth(array $s): string
    {
        return $s['ref'] === 'current' ? date('Y-m') : date('Y-m', strtotime('-1 month', strtotime(date('Y-m-01'))));
    }

    /** "Todo dia 5 às 08:00", "Toda segunda-feira às 08:00", "Em 10/01/2027 às 08:00". */
    public static function when(array $s): string
    {
        return match ($s['frequency']) {
            'weekly' => (((int) $s['weekday']) >= 6 ? 'Todo ' : 'Toda ') . mb_strtolower(self::WEEKDAYS[(int) $s['weekday']] ?? '—') . ' às ' . $s['send_time'],
            'once'   => 'Em ' . Ui::date($s['send_date']) . ' às ' . $s['send_time'],
            default  => 'Todo dia ' . (int) $s['day'] . ' às ' . $s['send_time'],
        };
    }

    public static function save(array $in, int $id = 0): int
    {
        global $DB;
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw new RuntimeException('Informe o nome do envio.', 422);
        }
        $freq = (string) ($in['frequency'] ?? 'monthly');
        if (!isset(self::FREQUENCIES[$freq])) {
            throw new RuntimeException('Frequência inválida.', 422);
        }
        $time = (string) ($in['send_time'] ?? '');
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
            throw new RuntimeException('Informe o horário (HH:MM).', 422);
        }
        $date = (string) ($in['send_date'] ?? '');
        if ($freq === 'once' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new RuntimeException('Informe a data do envio.', 422);
        }
        $known = Ui::users();
        $users = array_values(array_filter(array_map('intval', (array) ($in['users'] ?? [])), fn ($u) => isset($known[$u])));
        [$emails, $bad] = self::parseEmails((string) ($in['emails'] ?? ''));
        if ($bad) {
            throw new RuntimeException('E-mail inválido: ' . implode(', ', $bad), 422);
        }
        if (!$users && !$emails) {
            throw new RuntimeException('Escolha quem recebe: pelo menos um usuário ou um e-mail.', 422);
        }
        $row = [
            'name' => mb_substr($name, 0, 150), 'users' => implode(',', $users), 'emails' => implode("\n", $emails), 'frequency' => $freq,
            'day' => min(31, max(1, (int) ($in['day'] ?? 1))), 'weekday' => min(7, max(1, (int) ($in['weekday'] ?? 1))), 'send_date' => $freq === 'once' ? $date : null,
            'send_time' => $time, 'ref' => isset(self::REFS[$in['ref'] ?? '']) ? $in['ref'] : 'previous', 'policies_id' => (int) ($in['policies_id'] ?? 0),
            'message' => mb_substr(trim((string) ($in['message'] ?? '')), 0, 2000), 'is_active' => empty($in['is_active']) ? 0 : 1, 'retries' => 0, 'date_mod' => date('Y-m-d H:i:s'),
        ];
        $row['next_run_at'] = $row['is_active'] ? self::nextRun($row, date('Y-m-d H:i:s')) : null;
        if ($row['is_active'] && $row['next_run_at'] === null) {
            throw new RuntimeException('A data e o horário do envio já passaram.', 422);
        }
        if ($id) {
            $DB->update(self::TABLE, $row, ['id' => $id]);
            return $id;
        }
        $DB->insert(self::TABLE, $row + ['users_id_author' => (int) ($_SESSION['glpiID'] ?? 0), 'date_creation' => date('Y-m-d H:i:s')]);
        return (int) $DB->insertId();
    }

    public static function delete(int $id): void
    {
        global $DB;
        $DB->delete(self::TABLE, ['id' => $id]);
    }

    /** Chamado pelo motor: envia as agendas vencidas. */
    public static function runDue(): int
    {
        global $DB;
        if (!$DB->tableExists(self::TABLE)) {
            return 0;
        }
        $now = date('Y-m-d H:i:s');
        $n = 0;
        $due = iterator_to_array($DB->request(['FROM' => self::TABLE, 'WHERE' => ['is_active' => 1, ['NOT' => ['next_run_at' => null]], 'next_run_at' => ['<=', $now]], 'LIMIT' => 10]), false);
        foreach ($due as $s) {
            // reserva a vez antes de enviar: dois ciclos juntos não mandam o mesmo relatório duas vezes
            $next = self::nextRun($s, $now);
            $DB->update(self::TABLE, ['next_run_at' => $next, 'is_active' => $next === null ? 0 : 1], ['id' => $s['id'], 'next_run_at' => $s['next_run_at']]);
            if ($DB->affectedRows() !== 1) {
                continue;
            }
            $r = self::send($s);
            $n += $r['sent'];
            // ninguém recebeu: tenta de novo em meia hora, até 3 vezes (envio parcial não repete, para não duplicar)
            if ($r['status'] === 'fail' && (int) $s['retries'] < self::MAX_RETRIES) {
                $DB->update(self::TABLE, ['next_run_at' => date('Y-m-d H:i:s', time() + self::RETRY_MIN * 60), 'is_active' => 1, 'retries' => (int) $s['retries'] + 1], ['id' => $s['id']]);
            } else {
                $DB->update(self::TABLE, ['retries' => 0], ['id' => $s['id']]);
            }
        }
        return $n;
    }

    /** Destinatários da agenda: [['id','email','name']], sem repetir endereço. Quem não tem e-mail entra em $missing. */
    public static function recipients(array $s, array &$missing = []): array
    {
        $out = [];
        foreach (self::userIds($s) as $uid) {
            $u = new \User();
            if (!$u->getFromDB($uid) || !$u->fields['is_active'] || $u->fields['is_deleted']) {
                continue;
            }
            $mail = Channels::userEmail($uid);
            if ($mail === '') {
                $missing[] = Ui::userName($uid);
                continue;
            }
            $out[strtolower($mail)] = ['id' => $uid, 'email' => $mail, 'name' => Ui::userName($uid)];
        }
        foreach (self::parseEmails((string) $s['emails'])[0] as $mail) {
            $out[strtolower($mail)] ??= ['id' => 0, 'email' => $mail, 'name' => ''];
        }
        return array_values($out);
    }

    /** Monta a mensagem com o PDF anexo (também usado na conferência, sem enviar). */
    public static function compose(array $s, array $to, string $month, string $pdf): GLPIMailer
    {
        global $CFG_GLPI;
        $label = Kpi::label($month) . ($month === date('Y-m') ? ' (parcial)' : '');
        $mail = new GLPIMailer();
        $em = $mail->getEmail();
        $from = (string) ($CFG_GLPI['from_email'] ?? '') ?: (string) ($CFG_GLPI['admin_email'] ?? '');
        if ($from !== '') {
            $em->from(new Address($from, (string) ($CFG_GLPI['from_email_name'] ?? '') ?: (string) ($CFG_GLPI['admin_email_name'] ?? 'Escalations')));
        }
        $em->to(new Address($to['email'], $to['name']));
        $em->subject(self::subject($month));
        $text = self::text($s, $month);
        $em->text($text);
        $em->html('<div style="font-family:Arial,sans-serif;font-size:14px;color:#1e293b"><p>' . nl2br(Ui::e($text)) . '</p></div>');
        $em->attach($pdf, 'KPIs-Escalations-' . $month . '-v' . PLUGIN_ESCALATIONS_VERSION . '.pdf', 'application/pdf');
        return $mail;
    }

    private static function subject(string $month): string
    {
        return 'Relatório executivo de KPIs do escalonamento · ' . Kpi::label($month);
    }

    private static function text(array $s, string $month): string
    {
        $msg = trim((string) $s['message']);
        return ($msg !== '' ? $msg . "\n\n" : '')
            . 'Segue em anexo o relatório executivo de KPIs do escalonamento, referente a ' . Kpi::label($month) . ($month === date('Y-m') ? ' (parcial)' : '') . ".\n\n"
            . 'Envio automático "' . $s['name'] . "\" · Escalations. Documento confidencial, de uso interno.";
    }

    /** Envia agora. Devolve ['status' => ok|sim|partial|fail, 'sent' => n, 'info' => texto]. */
    public static function send(array $s): array
    {
        global $DB, $CFG_GLPI;
        $sim = Channels::sinked('email');
        $missing = [];
        $errors = [];
        $sent = 0;
        try {
            $to = self::recipients($s, $missing);
            if (!$to) {
                throw new RuntimeException('Nenhum destinatário com e-mail.');
            }
            if (!$sim && !Settings::bool('mail_enabled')) {
                throw new RuntimeException('O canal e-mail está desligado em Configurações.');
            }
            if (!$sim && empty($CFG_GLPI['notifications_mailing'])) {
                throw new RuntimeException('As notificações por e-mail estão desligadas no GLPI (Configurar → Notificações).');
            }
            $month = self::refMonth($s);
            $pdf = KpiReport::pdf(KpiReport::data($month, (int) $s['policies_id']), 'Envio automático');
            foreach ($to as $t) {
                $error = '';
                try {
                    $mail = self::compose($s, $t, $month, $pdf);
                    if (!$sim && !$mail->send()) {
                        $error = (string) ($mail->getError() ?: 'verifique a configuração de e-mail do GLPI');
                    }
                } catch (Throwable $e) {
                    $error = $e->getMessage();
                }
                $error === '' ? $sent++ : $errors[] = $t['email'] . ': ' . $error;
                Outbox::record(['id' => 0, 'trace_id' => 'KPI-' . (int) $s['id']], ['id' => 0, 'level' => 0, 'channel' => 'email', 'users_id' => $t['id'], 'recipient' => $t['email']],
                    [self::subject($month), '', self::text($s, $month) . "\n\nAnexo: PDF executivo (" . (int) round(strlen($pdf) / 1024) . ' KB)'], $error !== '' ? 'fail' : ($sim ? 'sim' : 'sent'), $error);
            }
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
        foreach ($missing as $name) {
            $errors[] = $name . ' não tem e-mail cadastrado';
        }
        $status = $sent === 0 ? 'fail' : ($errors ? 'partial' : ($sim ? 'sim' : 'ok'));
        $info = ($sent ? $sent . ' destinatário(s)' . ($sim ? ' (simulação: nada saiu)' : '') : 'Ninguém recebeu') . ($errors ? '. ' . implode('; ', $errors) : '');
        $DB->update(self::TABLE, ['last_run_at' => date('Y-m-d H:i:s'), 'last_status' => $status, 'last_info' => mb_substr($info, 0, 500)], ['id' => (int) $s['id']]);
        Log::write(null, 'kpi_send', ['channel' => 'email', 'status' => $status === 'fail' ? 'fail' : ($status === 'partial' ? 'warn' : 'ok'), 'message' => 'Envio de KPIs "' . $s['name'] . '": ' . $info]);
        return ['status' => $status, 'sent' => $sent, 'info' => $info];
    }
}
