<?php

namespace GlpiPlugin\Escalations;

/**
 * Horas úteis pelo calendário do GLPI (mesma regra do núcleo: faixas por dia da semana e feriados, inclusive os
 * perpétuos, comparados por mês-dia). Carrega cada calendário uma vez por requisição, então serve para muitas linhas.
 *
 * Qual calendário vale para o prazo de um chamado (igual ao GLPI ao calcular o SLA):
 *   - SLA "calendário do chamado" → calendário da entidade (Entidade → Assistência → Calendário, com herança);
 *   - SLA com calendário próprio → esse calendário;
 *   - sem calendário, ou calendário sem nenhum dia útil → 24×7.
 *
 * O mesmo arquivo existe no plugin Central de Chamados (só o namespace muda): manter os dois iguais.
 */
class BusinessTime
{
    private static array $calendars = [];
    private static array $slas = [];
    private static array $entities = [];

    /** Faixas e feriados de um calendário, ou null quando ele conta 24×7 (inexistente ou sem dia útil). */
    public static function load(int $calendarId): ?array
    {
        global $DB;
        if ($calendarId <= 0) {
            return null;
        }
        if (array_key_exists($calendarId, self::$calendars)) {
            return self::$calendars[$calendarId];
        }
        $seg = [];
        foreach ($DB->request(['SELECT' => ['day', 'begin', 'end'], 'FROM' => 'glpi_calendarsegments', 'WHERE' => ['calendars_id' => $calendarId], 'ORDER' => ['day', 'begin']]) as $s) {
            if ((string) $s['end'] > (string) $s['begin']) {
                $seg[(int) $s['day']][] = [(string) $s['begin'], (string) $s['end']];
            }
        }
        if (!$seg) {
            return self::$calendars[$calendarId] = null;
        }
        $hol = [];
        foreach ($DB->request([
            'SELECT' => ['glpi_holidays.begin_date', 'glpi_holidays.end_date', 'glpi_holidays.is_perpetual'],
            'FROM' => 'glpi_calendars_holidays',
            'INNER JOIN' => ['glpi_holidays' => ['ON' => ['glpi_calendars_holidays' => 'holidays_id', 'glpi_holidays' => 'id']]],
            'WHERE' => ['glpi_calendars_holidays.calendars_id' => $calendarId],
        ]) as $h) {
            if (!empty($h['begin_date']) && !empty($h['end_date'])) {
                $hol[] = (int) $h['is_perpetual']
                    ? [substr((string) $h['begin_date'], 5, 5), substr((string) $h['end_date'], 5, 5), true]
                    : [substr((string) $h['begin_date'], 0, 10), substr((string) $h['end_date'], 0, 10), false];
            }
        }
        return self::$calendars[$calendarId] = ['seg' => $seg, 'hol' => $hol];
    }

    public static function isHoliday(array $cal, string $ymd): bool
    {
        foreach ($cal['hol'] as [$b, $e, $perpetual]) {
            $d = $perpetual ? substr($ymd, 5, 5) : $ymd;
            if ($b <= $d && $d <= $e) {
                return true;
            }
        }
        return false;
    }

    /** Segundos úteis entre dois instantes (timestamps). Sem calendário = tempo corrido. */
    public static function seconds(int $calendarId, int $from, int $to): int
    {
        if ($to <= $from) {
            return 0;
        }
        $cal = self::load($calendarId);
        if ($cal === null) {
            return $to - $from;
        }
        $total = 0;
        $day = strtotime(date('Y-m-d', $from));
        for ($i = 0; $day <= $to && $i < 3700; $i++, $day = strtotime('+1 day', $day)) {
            $ymd = date('Y-m-d', $day);
            $dow = (int) date('w', $day);
            if (empty($cal['seg'][$dow]) || self::isHoliday($cal, $ymd)) {
                continue;
            }
            foreach ($cal['seg'][$dow] as [$b, $e]) {
                $sb = strtotime("$ymd $b");
                $se = strtotime("$ymd $e");
                $total += max(0, min($se, $to) - max($sb, $from));
            }
        }
        return $total;
    }

    /** O instante está dentro do expediente do calendário? (sempre sim em 24×7) */
    public static function isWorking(int $calendarId, int $ts): bool
    {
        $cal = self::load($calendarId);
        if ($cal === null) {
            return true;
        }
        $ymd = date('Y-m-d', $ts);
        if (self::isHoliday($cal, $ymd)) {
            return false;
        }
        $hms = date('H:i:s', $ts);
        foreach ($cal['seg'][(int) date('w', $ts)] ?? [] as [$b, $e]) {
            if ($b <= $hms && $hms < $e) {
                return true;
            }
        }
        return false;
    }

    /** Calendário da entidade (com herança), como o GLPI usa para "calendário do chamado". */
    public static function entityCalendar(int $entityId): int
    {
        return self::$entities[$entityId] ??= (int) \Entity::getUsedConfig('calendars_strategy', $entityId, 'calendars_id', 0);
    }

    /** Calendário que o GLPI usa para o prazo do SLA de um chamado (0 = 24×7). */
    public static function slaCalendar(int $slaId, int $entityId, string $table = 'glpi_slas'): int
    {
        global $DB;
        if ($slaId <= 0) {
            return 0;
        }
        $key = "$table:$slaId";
        if (!array_key_exists($key, self::$slas)) {
            self::$slas[$key] = $DB->request(['SELECT' => ['calendars_id', 'use_ticket_calendar'], 'FROM' => $table, 'WHERE' => ['id' => $slaId]])->current() ?: null;
        }
        $sla = self::$slas[$key];
        if (!$sla) {
            return 0;
        }
        $cid = (int) $sla['use_ticket_calendar'] ? self::entityCalendar($entityId) : (int) $sla['calendars_id'];
        return self::load($cid) === null ? 0 : $cid;
    }

    /** Calendário do prazo de solução do chamado; sem SLA, o da entidade (prazo digitado à mão). */
    public static function ticketCalendar(array $t): int
    {
        $sla = (int) ($t['slas_id_ttr'] ?? 0);
        $entity = (int) ($t['entities_id'] ?? 0);
        if ($sla > 0) {
            return self::slaCalendar($sla, $entity);
        }
        $cid = self::entityCalendar($entity);
        return self::load($cid) === null ? 0 : $cid;
    }

    /**
     * Quanto do prazo de solução já foi consumido, em horas úteis (0 a 100+), ou null sem prazo.
     * Desconta o tempo em pendente (sla_waiting_duration e o período pendente atual).
     */
    public static function slaPct(array $t, ?int $now = null): ?float
    {
        $due = $t['time_to_resolve'] ?? null;
        if (!$due) {
            return null;
        }
        $now ??= time();
        $cid = self::ticketCalendar($t);
        $start = strtotime((string) $t['date']);
        $dueTs = strtotime((string) $due);
        $open = in_array((int) ($t['status'] ?? 1), [1, 2, 3, 4], true);
        $end = $open ? $now : strtotime((string) (($t['solvedate'] ?? null) ?: (($t['closedate'] ?? null) ?: date('Y-m-d H:i:s', $now))));
        $wait = (int) ($t['sla_waiting_duration'] ?? 0);
        if ($open && (int) ($t['status'] ?? 0) === 4 && !empty($t['begin_waiting_date'])) {
            $wait += self::seconds($cid, strtotime((string) $t['begin_waiting_date']), $now);
        }
        $total = self::seconds($cid, $start, $dueTs) - (int) ($t['sla_waiting_duration'] ?? 0);
        if ($total <= 0) {
            return $end >= $dueTs ? 100.0 : 0.0;
        }
        return round(max(0, (self::seconds($cid, $start, $end) - $wait) / $total * 100), 1);
    }

    /** Segundos úteis até o prazo (negativo = atrasado há N segundos úteis). */
    public static function remaining(array $t, ?int $now = null): ?int
    {
        $due = $t['time_to_resolve'] ?? null;
        if (!$due) {
            return null;
        }
        $now ??= time();
        $cid = self::ticketCalendar($t);
        $dueTs = strtotime((string) $due);
        return $now <= $dueTs ? self::seconds($cid, $now, $dueTs) : -self::seconds($cid, $dueTs, $now);
    }

    /** Duração legível: "2 d 3 h", "4 h 10 min", "25 min". */
    public static function human(int $s): string
    {
        $s = abs($s);
        if ($s >= DAY_TIMESTAMP) {
            return floor($s / DAY_TIMESTAMP) . ' d' . (($h = floor(($s % DAY_TIMESTAMP) / HOUR_TIMESTAMP)) ? " $h h" : '');
        }
        if ($s >= HOUR_TIMESTAMP) {
            return floor($s / HOUR_TIMESTAMP) . ' h' . (($m = floor(($s % HOUR_TIMESTAMP) / MINUTE_TIMESTAMP)) ? " $m min" : '');
        }
        return max(1, (int) floor($s / MINUTE_TIMESTAMP)) . ' min';
    }

    /** Para os testes: esquece os calendários já carregados. */
    public static function reset(): void
    {
        self::$calendars = self::$slas = self::$entities = [];
    }
}
