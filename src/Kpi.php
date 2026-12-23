<?php

namespace GlpiPlugin\Escalations;

use RuntimeException;
use Session;

/**
 * KPIs do escalonamento: automáticos (calculados dos dados que o plugin grava) e manuais (lançados por mês).
 * Cada um tem meta, margem de atenção, sentido (maior ou menor é melhor), desvio e tratativa (causa + plano de ação).
 */
class Kpi
{
    public const TABLE   = 'glpi_plugin_escalations_kpis';
    public const VALUES  = 'glpi_plugin_escalations_kpi_values';
    public const ACTIONS = 'glpi_plugin_escalations_kpi_actions';

    public const UNITS = ['%' => 'Percentual (%)', 'min' => 'Tempo (minutos)', 'qtd' => 'Quantidade', 'nota' => 'Nota', 'R$' => 'Valor (R$)'];
    public const DIRECTIONS = ['up' => 'Quanto maior, melhor', 'down' => 'Quanto menor, melhor'];
    public const STATUS = [
        'bad'    => ['Fora da meta', '#ef4444'],
        'warn'   => ['Atenção', '#f59e0b'],
        'ok'     => ['Dentro da meta', '#22c55e'],
        'none'   => ['Sem meta', '#6366f1'],
        'nodata' => ['Sem dado', '#94a3b8'],
    ];
    public const MONTHS = ['', 'jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];

    /** Indicadores automáticos: código => [nome, unidade, sentido, meta, margem, como é calculado]. */
    public const AUTO = [
        'ack_slo'    => ['Cumprimento do SLO de ACK', '%', 'up', 95, 5, 'Casos abertos no mês cujo ACK não estourou o prazo ÷ total (cancelados fora).'],
        'res_slo'    => ['Cumprimento do SLO de resolução', '%', 'up', 95, 5, 'Casos abertos no mês resolvidos sem estourar o prazo de resolução ÷ total.'],
        'crit_ack'   => ['ACK no prazo em casos altos e críticos', '%', 'up', 98, 3, 'Cumprimento do ACK só para severidade Alta e Crítica.'],
        'mtta'       => ['Tempo médio de ACK (MTTA)', 'min', 'down', 15, 5, 'Média de (ACK − abertura) dos casos assumidos.'],
        'mttr'       => ['Tempo médio de resolução (MTTR)', 'min', 'down', 240, 60, 'Média de (resolução − abertura) dos casos resolvidos.'],
        'ack_delay'  => ['Atraso médio do ACK nos estouros', 'min', 'down', 10, 10, 'Média do tempo além do prazo de ACK, só nos casos que estouraram.'],
        'res_delay'  => ['Atraso médio da resolução nos estouros', 'min', 'down', 60, 30, 'Média do tempo além do prazo de resolução, só nos casos que estouraram.'],
        'beyond_n1'  => ['Casos que passaram do N1', '%', 'down', 25, 10, 'Casos que subiram ao menos um nível ÷ total.'],
        'exhausted'  => ['Cadeias esgotadas sem ACK', 'qtd', 'down', 0, 1, 'Casos em que ninguém assumiu em nenhum nível.'],
        'noack'      => ['Resolvidos sem ACK', '%', 'down', 5, 5, 'Casos encerrados sem ninguém ter assumido ÷ total.'],
        'fail'       => ['Falhas de entrega dos avisos', '%', 'down', 2, 3, 'Envios que falharam em definitivo ÷ envios concluídos (e-mail, Teams, WhatsApp).'],
        'recurrence' => ['Reincidência (ocorrências agrupadas)', '%', 'down', 10, 5, 'Casos com mais de uma ocorrência ÷ total.'],
        'ticket_sla' => ['SLA de solução dos chamados', '%', 'up', 90, 5, 'Chamados do GLPI abertos no mês, com prazo, solucionados (ou ainda) dentro do prazo. Não filtra por hierarquia.'],
        'volume'     => ['Volume de escalonamentos', 'qtd', 'down', null, 0, 'Casos abertos no mês (cancelados fora).'],
    ];

    private static array $cache = [];

    // ------------------------------------------------------------------ períodos

    public static function period(string $p): string
    {
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $p) ? $p : date('Y-m');
    }

    public static function label(string $p): string
    {
        return self::MONTHS[(int) substr($p, 5, 2)] . '/' . substr($p, 2, 2);
    }

    /** Os $n meses que terminam em $end (do mais antigo ao mais novo). */
    public static function months(string $end, int $n = 6): array
    {
        $out = [];
        $base = strtotime($end . '-01');
        for ($i = $n - 1; $i >= 0; $i--) {
            $out[] = date('Y-m', strtotime("-$i month", $base));
        }
        return $out;
    }

    // ------------------------------------------------------------------ cálculo automático

    /** Todos os indicadores automáticos de um mês (null = sem dado) e a base usada. $policy = 0: todas as hierarquias. */
    public static function compute(string $month, int $policy = 0): array
    {
        global $DB;
        $key = "$month|$policy";
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $from = $month . '-01 00:00:00';
        $to = date('Y-m-d H:i:s', strtotime('+1 month', strtotime($from)));
        $rows = self::monthRows($month, $policy);
        $total = count($rows);
        $v = array_fill_keys(array_keys(self::AUTO), null);
        $ids = [];
        $ackB = $resB = $beyond = $noack = $rec = $crit = $critB = 0;
        $tta = $ttr = $dack = $dres = [];
        foreach ($rows as $e) {
            $ids[] = (int) $e['id'];
            $open = strtotime($e['opened_at']);
            $ackB += (int) $e['ack_breached'];
            $resB += (int) $e['resolve_breached'];
            $beyond += (int) $e['level'] > 1 ? 1 : 0;
            $rec += (int) $e['occurrences'] > 1 ? 1 : 0;
            $noack += !$e['acked_at'] && $e['state'] === 'resolved' ? 1 : 0;
            if ((int) $e['severity'] >= 4) {
                $crit++;
                $critB += (int) $e['ack_breached'];
            }
            if ($e['acked_at']) {
                $tta[] = max(0, strtotime($e['acked_at']) - $open) / 60;
            }
            if ($e['state'] === 'resolved' && $e['resolved_at']) {
                $ttr[] = max(0, strtotime($e['resolved_at']) - $open) / 60;
            }
            foreach (self::overdue($e) as $kind => $o) {
                if ($kind === 'ack') {
                    $dack[] = $o['over'] / 60;
                } else {
                    $dres[] = $o['over'] / 60;
                }
            }
        }
        $avg = fn (array $a) => $a ? round(array_sum($a) / count($a), 1) : null;
        $pct = fn (int $n, int $t) => $t ? round($n / $t * 100, 1) : null;
        $v['volume'] = $total;
        $v['ack_slo'] = $total ? round(100 - $ackB / $total * 100, 1) : null;
        $v['res_slo'] = $total ? round(100 - $resB / $total * 100, 1) : null;
        $v['crit_ack'] = $crit ? round(100 - $critB / $crit * 100, 1) : null;
        $v['mtta'] = $avg($tta);
        $v['mttr'] = $avg($ttr);
        $v['ack_delay'] = $total ? ($avg($dack) ?? 0.0) : null;
        $v['res_delay'] = $total ? ($avg($dres) ?? 0.0) : null;
        $v['beyond_n1'] = $pct($beyond, $total);
        $v['noack'] = $pct($noack, $total);
        $v['recurrence'] = $pct($rec, $total);
        if ($ids) {
            $v['exhausted'] = count(array_unique(array_column(iterator_to_array($DB->request(['SELECT' => ['escalations_id'], 'FROM' => Log::TABLE,
                'WHERE' => ['event' => 'exhausted', 'escalations_id' => $ids]]), false), 'escalations_id')));
            $sent = countElementsInTable(Escalation::DELIVERIES, ['escalations_id' => $ids, 'channel' => ['email', 'teams', 'whatsapp'], 'status' => ['sent', 'failed']]);
            $v['fail'] = $pct(countElementsInTable(Escalation::DELIVERIES, ['escalations_id' => $ids, 'channel' => ['email', 'teams', 'whatsapp'], 'status' => 'failed']), $sent);
        }
        $t = $met = 0;
        $now = date('Y-m-d H:i:s');
        foreach ($DB->request(['SELECT' => ['status', 'solvedate', 'closedate', 'time_to_resolve'], 'FROM' => 'glpi_tickets',
            'WHERE' => [['date' => ['>=', $from]], ['date' => ['<', $to]], 'is_deleted' => 0, ['NOT' => ['time_to_resolve' => null]]], 'LIMIT' => 50000]) as $tk) {
            $t++;
            $end = $tk['solvedate'] ?: $tk['closedate'];
            $late = (int) $tk['status'] >= 5 && $end ? $end > $tk['time_to_resolve'] : $now > $tk['time_to_resolve'];
            $met += $late ? 0 : 1;
        }
        $v['ticket_sla'] = $pct($met, $t);
        return self::$cache[$key] = ['values' => $v, 'total' => $total, 'ack_breaches' => $ackB, 'res_breaches' => $resB];
    }

    /** Escalonamentos abertos no mês (sem os cancelados), do mais novo ao mais antigo. */
    public static function monthRows(string $month, int $policy = 0): array
    {
        global $DB;
        $from = $month . '-01 00:00:00';
        $to = date('Y-m-d H:i:s', strtotime('+1 month', strtotime($from)));
        $where = [['opened_at' => ['>=', $from]], ['opened_at' => ['<', $to]], ['NOT' => ['state' => 'cancelled']]];
        if ($policy) {
            $where['policies_id'] = $policy;
        }
        return iterator_to_array($DB->request(['FROM' => Escalation::TABLE, 'WHERE' => $where, 'ORDER' => ['opened_at DESC'], 'LIMIT' => 50000]), false);
    }

    /** Os casos por trás de um cálculo automático no mês: [texto de apoio, registros]. */
    public static function casesFor(string $code, string $month, int $policy = 0): array
    {
        global $DB;
        $rows = self::monthRows($month, $policy);
        $ids = array_map(fn ($e) => (int) $e['id'], $rows);
        $pick = fn (callable $f) => array_values(array_filter($rows, $f));
        $from = function (string $table, array $where) use ($DB, $ids) {
            return $ids ? array_flip(array_map('intval', array_column(iterator_to_array($DB->request(['SELECT' => ['escalations_id'], 'FROM' => $table, 'WHERE' => $where + ['escalations_id' => $ids]]), false), 'escalations_id'))) : [];
        };
        switch ($code) {
            case 'ack_slo':
            case 'ack_delay':
                return ['Casos que estouraram o prazo de ACK.', $pick(fn ($e) => (bool) (int) $e['ack_breached'])];
            case 'res_slo':
            case 'res_delay':
                return ['Casos que estouraram o prazo de resolução.', $pick(fn ($e) => (bool) (int) $e['resolve_breached'])];
            case 'crit_ack':
                return ['Casos críticos (severidade 4 e 5) do mês.', $pick(fn ($e) => (int) $e['severity'] >= 4)];
            case 'mtta':
                return ['Casos com ACK, que entram na média.', $pick(fn ($e) => (bool) $e['acked_at'])];
            case 'mttr':
                return ['Casos resolvidos, que entram na média.', $pick(fn ($e) => $e['state'] === 'resolved' && $e['resolved_at'])];
            case 'beyond_n1':
                return ['Casos que subiram além do primeiro nível.', $pick(fn ($e) => (int) $e['level'] > 1)];
            case 'noack':
                return ['Resolvidos sem que ninguém assumisse.', $pick(fn ($e) => !$e['acked_at'] && $e['state'] === 'resolved')];
            case 'recurrence':
                return ['Casos com ocorrências repetidas.', $pick(fn ($e) => (int) $e['occurrences'] > 1)];
            case 'exhausted':
                $hit = $from(Log::TABLE, ['event' => 'exhausted']);
                return ['Passaram por todos os níveis sem ninguém assumir.', $pick(fn ($e) => isset($hit[(int) $e['id']]))];
            case 'fail':
                $hit = $from(Escalation::DELIVERIES, ['channel' => ['email', 'teams', 'whatsapp'], 'status' => 'failed']);
                return ['Casos com pelo menos um envio que falhou.', $pick(fn ($e) => isset($hit[(int) $e['id']]))];
            default:
                return ['Escalonamentos abertos no mês.', $rows];
        }
    }

    /** Chamados com prazo de solução abertos no mês (base do cumprimento de SLA). */
    public static function monthTickets(string $month): array
    {
        global $DB;
        $from = $month . '-01 00:00:00';
        $to = date('Y-m-d H:i:s', strtotime('+1 month', strtotime($from)));
        return iterator_to_array($DB->request(['SELECT' => ['id', 'name', 'date', 'time_to_resolve'], 'FROM' => 'glpi_tickets',
            'WHERE' => [['date' => ['>=', $from]], ['date' => ['<', $to]], 'is_deleted' => 0, ['NOT' => ['time_to_resolve' => null]]], 'ORDER' => ['date DESC'], 'LIMIT' => 2000]), false);
    }

    /** Quanto um caso passou dos prazos (segundos): ['ack' => [limit, spent, over], 'res' => ...]. Vazio se dentro. */
    public static function overdue(array $e): array
    {
        $out = [];
        $open = strtotime($e['opened_at']);
        $resolved = $e['resolved_at'] ? strtotime($e['resolved_at']) : null;
        foreach ([['ack', 'ack_due_at', 'ack_breached', $e['acked_at'] ? strtotime($e['acked_at']) : ($resolved ?? time())], ['res', 'resolve_due_at', 'resolve_breached', $resolved ?? time()]] as [$k, $due, $flag, $end]) {
            if ((int) $e[$flag] && $e[$due]) {
                $limit = max(1, strtotime($e[$due]) - $open);
                $spent = max(0, $end - $open);
                $out[$k] = ['limit' => $limit, 'spent' => $spent, 'over' => max(0, $spent - $limit)];
            }
        }
        return $out;
    }

    /** Desvios por caso no mês: cada prazo estourado e cada cadeia esgotada, do maior atraso para o menor. */
    public static function caseDeviations(string $month, int $policy = 0): array
    {
        global $DB;
        $from = $month . '-01 00:00:00';
        $to = date('Y-m-d H:i:s', strtotime('+1 month', strtotime($from)));
        $where = [['opened_at' => ['>=', $from]], ['opened_at' => ['<', $to]], ['NOT' => ['state' => 'cancelled']]];
        if ($policy) {
            $where['policies_id'] = $policy;
        }
        $names = array_map(fn ($p) => $p['name'], Policy::all());
        $out = [];
        foreach ($DB->request(['FROM' => Escalation::TABLE, 'WHERE' => $where, 'LIMIT' => 50000]) as $e) {
            foreach (self::overdue($e) as $k => $o) {
                $out[] = ['id' => (int) $e['id'], 'trace' => $e['trace_id'], 'title' => $e['title'], 'policy' => $names[(int) $e['policies_id']] ?? '—', 'severity' => (int) $e['severity'],
                    'level' => (int) $e['level'], 'state' => $e['state'], 'kind' => $k === 'ack' ? 'ACK' : 'Resolução', 'opened' => $e['opened_at'],
                    'limit' => $o['limit'], 'spent' => $o['spent'], 'over' => $o['over'], 'pct' => round($o['over'] / $o['limit'] * 100)];
            }
        }
        usort($out, fn ($a, $b) => $b['over'] <=> $a['over']);
        return $out;
    }

    /** Tempos e cumprimento por hierarquia no mês (para o quadro executivo). */
    public static function byPolicy(string $month): array
    {
        $out = [];
        foreach (Policy::all() as $p) {
            $c = self::compute($month, (int) $p['id']);
            if ($c['total']) {
                $out[] = ['id' => (int) $p['id'], 'name' => $p['name'], 'total' => $c['total']] + $c['values'];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ definições, valores e tratativas

    public static function get(int $id): ?array
    {
        global $DB;
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id]]) as $r) {
            return $r;
        }
        return null;
    }

    public static function all(bool $onlyActive = true): array
    {
        global $DB;
        $crit = ['FROM' => self::TABLE, 'ORDER' => ['kind', 'sort', 'name']];
        if ($onlyActive) {
            $crit['WHERE'] = ['is_active' => 1];
        }
        return iterator_to_array($DB->request($crit), false);
    }

    /** Cria os indicadores automáticos padrão, só quando a tabela está vazia (o que o administrador apagar não volta). */
    public static function installDefaults(): void
    {
        global $DB;
        if (countElementsInTable(self::TABLE)) {
            return;
        }
        $n = 0;
        foreach (self::AUTO as $code => [$name, $unit, $dir, $target, $margin, $how]) {
            $DB->insert(self::TABLE, ['name' => $name, 'kind' => 'auto', 'code' => $code, 'unit' => $unit, 'direction' => $dir, 'target' => $target, 'margin' => $margin,
                'description' => $how, 'sort' => ++$n, 'is_active' => 1, 'date_creation' => date('Y-m-d H:i:s')]);
        }
    }

    public static function canManage(): bool
    {
        return Escalation::canManage();
    }

    /** Lançar valor e registrar tratativa: administrador ou o responsável pelo KPI. */
    public static function canFill(array $k): bool
    {
        return self::canManage() || ((int) $k['users_id_owner'] > 0 && (int) $k['users_id_owner'] === (int) Session::getLoginUserID());
    }

    private static function num($v): ?float
    {
        $s = trim((string) $v);
        if ($s === '') {
            return null;
        }
        $s = str_contains($s, ',') ? str_replace(['.', ','], ['', '.'], $s) : $s;
        if (!is_numeric($s)) {
            throw new RuntimeException('Informe um número válido.', 422);
        }
        return (float) $s;
    }

    public static function save(array $in, int $id = 0): int
    {
        global $DB;
        $cur = $id ? self::get($id) : null;
        $kind = $cur['kind'] ?? (($in['kind'] ?? '') === 'auto' ? 'auto' : 'manual');
        $code = $kind === 'auto' ? (string) ($cur['code'] ?? $in['code'] ?? '') : '';
        if ($kind === 'auto' && !isset(self::AUTO[$code])) {
            throw new RuntimeException('Escolha qual cálculo automático usar.', 422);
        }
        $name = trim((string) ($in['name'] ?? '')) ?: ($kind === 'auto' ? self::AUTO[$code][0] : '');
        if ($name === '') {
            throw new RuntimeException('Informe o nome do KPI.', 422);
        }
        $row = [
            'name' => mb_substr($name, 0, 150), 'kind' => $kind, 'code' => $code,
            'unit' => $kind === 'auto' ? self::AUTO[$code][1] : (isset(self::UNITS[$in['unit'] ?? '']) ? $in['unit'] : '%'),
            'direction' => $kind === 'auto' ? self::AUTO[$code][2] : (($in['direction'] ?? '') === 'down' ? 'down' : 'up'),
            'target' => self::num($in['target'] ?? ''), 'margin' => abs((float) (self::num($in['margin'] ?? '') ?? 0)),
            'policies_id' => (int) ($in['policies_id'] ?? 0), 'users_id_owner' => (int) ($in['users_id_owner'] ?? 0),
            'description' => trim((string) ($in['description'] ?? '')) ?: ($kind === 'auto' ? self::AUTO[$code][5] : ''),
            'is_active' => empty($in['is_active']) ? 0 : 1, 'date_mod' => date('Y-m-d H:i:s'),
        ];
        if ($cur) {
            $DB->update(self::TABLE, $row, ['id' => $id]);
            return $id;
        }
        $DB->insert(self::TABLE, $row + ['sort' => 100, 'date_creation' => date('Y-m-d H:i:s')]);
        return (int) $DB->insertId();
    }

    public static function delete(int $id): void
    {
        global $DB;
        $DB->delete(self::VALUES, ['kpis_id' => $id]);
        $DB->delete(self::ACTIONS, ['kpis_id' => $id]);
        $DB->delete(self::TABLE, ['id' => $id]);
    }

    /** Valores lançados de um KPI manual: período => linha. */
    public static function values(int $id): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['FROM' => self::VALUES, 'WHERE' => ['kpis_id' => $id], 'ORDER' => ['period']]) as $r) {
            $out[$r['period']] = $r;
        }
        return $out;
    }

    public static function setValue(int $id, string $period, $value, string $comment): void
    {
        global $DB;
        $k = self::get($id);
        if (!$k || $k['kind'] !== 'manual') {
            throw new RuntimeException('Só KPI manual recebe lançamento.', 422);
        }
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) || $period > date('Y-m')) {
            throw new RuntimeException('Informe um mês válido, até o atual.', 422);
        }
        $val = self::num($value);
        if ($val === null) {
            $DB->delete(self::VALUES, ['kpis_id' => $id, 'period' => $period]);
            return;
        }
        $row = ['value' => $val, 'comment' => mb_substr(trim($comment), 0, 500), 'users_id' => (int) Session::getLoginUserID(), 'date_mod' => date('Y-m-d H:i:s')];
        if (countElementsInTable(self::VALUES, ['kpis_id' => $id, 'period' => $period])) {
            $DB->update(self::VALUES, $row, ['kpis_id' => $id, 'period' => $period]);
        } else {
            $DB->insert(self::VALUES, $row + ['kpis_id' => $id, 'period' => $period]);
        }
    }

    public static function actions(int $kpiId = 0, string $period = ''): array
    {
        global $DB;
        $w = [];
        if ($kpiId) {
            $w['kpis_id'] = $kpiId;
        }
        if ($period !== '') {
            $w['period'] = $period;
        }
        return iterator_to_array($DB->request(['FROM' => self::ACTIONS, 'ORDER' => ['status DESC', 'due_date']] + ($w ? ['WHERE' => $w] : [])), false);
    }

    public static function saveAction(int $kpiId, array $in): void
    {
        global $DB;
        $cause = trim((string) ($in['cause'] ?? ''));
        $action = trim((string) ($in['plan'] ?? ''));
        if ($cause === '' || $action === '') {
            throw new RuntimeException('Informe a causa do desvio e o plano de ação.', 422);
        }
        $due = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($in['due_date'] ?? '')) ? $in['due_date'] : null;
        $DB->insert(self::ACTIONS, ['kpis_id' => $kpiId, 'period' => self::period((string) ($in['period'] ?? '')), 'cause' => $cause, 'plan' => $action,
            'users_id' => (int) ($in['users_id'] ?? 0), 'due_date' => $due, 'status' => 'open', 'date_creation' => date('Y-m-d H:i:s')]);
    }

    public static function toggleAction(int $kpiId, int $actionId): void
    {
        global $DB;
        foreach ($DB->request(['FROM' => self::ACTIONS, 'WHERE' => ['id' => $actionId, 'kpis_id' => $kpiId]]) as $a) {
            $done = $a['status'] !== 'done';
            $DB->update(self::ACTIONS, ['status' => $done ? 'done' : 'open', 'done_at' => $done ? date('Y-m-d H:i:s') : null], ['id' => $actionId]);
        }
    }

    // ------------------------------------------------------------------ avaliação

    /** Valor de um KPI no mês. $policy (filtro da tela) só vale para KPI automático sem hierarquia própria. */
    public static function value(array $k, string $month, int $policy = 0): ?float
    {
        if ($k['kind'] === 'auto') {
            $v = self::compute($month, (int) $k['policies_id'] ?: $policy)['values'][$k['code']] ?? null;
            return $v === null ? null : (float) $v;
        }
        $v = self::values((int) $k['id'])[$month]['value'] ?? null;
        return $v === null ? null : (float) $v;
    }

    /** status, desvio (realizado − meta) e desvio percentual sobre a meta. */
    public static function evaluate(array $k, ?float $value): array
    {
        $target = $k['target'] === null || $k['target'] === '' ? null : (float) $k['target'];
        if ($value === null) {
            return ['status' => 'nodata', 'value' => null, 'target' => $target, 'dev' => null, 'devPct' => null];
        }
        if ($target === null) {
            return ['status' => 'none', 'value' => $value, 'target' => null, 'dev' => null, 'devPct' => null];
        }
        $margin = (float) $k['margin'];
        $gap = $k['direction'] === 'up' ? $target - $value : $value - $target; // > 0 = pior que a meta
        $status = $gap <= 0.00001 ? 'ok' : ($gap <= $margin + 0.00001 ? 'warn' : 'bad');
        return ['status' => $status, 'value' => $value, 'target' => $target, 'dev' => round($value - $target, 2), 'devPct' => $target != 0.0 ? round(($value - $target) / $target * 100, 1) : null];
    }

    /** Quadro completo do mês: cada KPI com avaliação, série dos últimos $n meses e tratativas. */
    public static function board(string $month, int $policy = 0, int $n = 6): array
    {
        $months = self::months($month, $n);
        $out = [];
        foreach (self::all() as $k) {
            if ($policy && (int) $k['policies_id'] && (int) $k['policies_id'] !== $policy) {
                continue;
            }
            $series = [];
            foreach ($months as $m) {
                $series[$m] = self::value($k, $m, $policy);
            }
            $out[] = $k + ['eval' => self::evaluate($k, $series[$month]), 'series' => $series, 'actions' => self::actions((int) $k['id'], $month)];
        }
        return $out;
    }

    public static function count(array $board): array
    {
        $c = array_fill_keys(array_keys(self::STATUS), 0);
        foreach ($board as $k) {
            $c[$k['eval']['status']]++;
        }
        return $c;
    }

    // ------------------------------------------------------------------ formatação

    /** Desvio percentual legível; acima de 999% vira ">999%". */
    public static function pctLabel(?float $v): string
    {
        if ($v === null) {
            return '—';
        }
        return abs($v) > 999 ? ($v > 0 ? '>' : '<-') . '999%' : ($v > 0 ? '+' : '') . number_format($v, 1, ',', '.') . '%';
    }

    public static function fmt(?float $v, string $unit, bool $signed = false): string
    {
        if ($v === null) {
            return '—';
        }
        $sign = $signed && $v > 0 ? '+' : '';
        $dec = abs($v - round($v)) > 0.049 ? 1 : 0;
        return match ($unit) {
            '%'     => $sign . number_format($v, $dec, ',', '.') . ($signed ? ' p.p.' : '%'),
            'min'   => $sign . ($v < 0 ? '-' : '') . (abs($v) >= 120 ? Ui::dur((int) round(abs($v) * 60)) : number_format(abs($v), $dec, ',', '.') . ' min'),
            'R$'    => $sign . 'R$ ' . number_format($v, 2, ',', '.'),
            default => $sign . number_format($v, abs($v - round($v)) > 0.001 ? 2 : 0, ',', '.'),
        };
    }
}
