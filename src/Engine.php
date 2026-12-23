<?php

namespace GlpiPlugin\Escalations;

use Throwable;

/**
 * Motor do escalonamento. A cada minuto (ação automática escalationsrun) ele:
 *  1. sobe de nível (ou repete o último) os escalonamentos sem ACK cujo tempo acabou;
 *  2. confere o SLO de ACK e de resolução: aviso ao atingir o limite de alerta e outro ao estourar;
 *  3. reenvia o que falhou;
 *  4. observa os chamados (SLA) e fecha o que o chamado ou o evento já resolveu (TicketWatcher).
 * Tudo vira log rastreável.
 */
class Engine
{
    /** Roda um ciclo. Devolve quantas ações fez. */
    public static function tick(): int
    {
        global $DB;
        $t0 = microtime(true);
        $n = 0;
        Settings::set(['last_tick' => date('Y-m-d H:i:s')]);
        $now = date('Y-m-d H:i:s');

        // 1. subir de nível
        foreach ($DB->request(['FROM' => Escalation::TABLE, 'WHERE' => ['state' => 'open', ['NOT' => ['next_action_at' => null]], 'next_action_at' => ['<=', $now]], 'LIMIT' => 200]) as $e) {
            if ($e['silenced_until'] && $e['silenced_until'] > $now) {
                continue;
            }
            try {
                $n += self::advance($e);
            } catch (Throwable $t) {
                Log::write($e, 'system', ['status' => 'fail', 'message' => 'Erro ao subir o nível: ' . $t->getMessage()]);
                Log::file('advance ' . $e['trace_id'] . ': ' . $t->getMessage());
            }
        }
        // 2. SLO
        foreach ($DB->request(['FROM' => Escalation::TABLE, 'WHERE' => ['state' => ['open', 'acked']], 'LIMIT' => 500]) as $e) {
            try {
                $n += self::slo($e);
            } catch (Throwable $t) {
                Log::file('slo ' . $e['trace_id'] . ': ' . $t->getMessage());
            }
        }
        // 3. reenvios
        try {
            $n += Dispatcher::retries();
        } catch (Throwable $t) {
            Log::file('retries: ' . $t->getMessage());
        }
        // 4. chamados e eventos
        try {
            $n += TicketWatcher::scan();
        } catch (Throwable $t) {
            Log::file('scan: ' . $t->getMessage());
        }
        // 5. envio automático do PDF de KPIs
        try {
            $n += KpiSend::runDue();
        } catch (Throwable $t) {
            Log::file('kpisend: ' . $t->getMessage());
        }
        Settings::set(['last_tick_ms' => (string) (int) round((microtime(true) - $t0) * 1000)]);
        return $n;
    }

    /** Inicia o nível $pos: define quando sobe e avisa os alvos. */
    public static function startLevel(array $e, int $pos): bool
    {
        global $DB;
        $level = Policy::level((int) $e['policies_id'], $pos);
        if (!$level) {
            Log::write($e, 'no_recipient', ['status' => 'fail', 'message' => 'A hierarquia não tem o nível ' . $pos . '. Cadastre os níveis em Hierarquias.']);
            return false;
        }
        $now = date('Y-m-d H:i:s');
        $DB->update(Escalation::TABLE, ['level' => $pos, 'level_since' => $now, 'repeats' => 0,
            'next_action_at' => date('Y-m-d H:i:s', time() + (int) $level['wait_min'] * 60), 'date_mod' => $now], ['id' => $e['id']]);
        $e = Escalation::get((int) $e['id']);
        $names = Policy::targetNames($level);
        Log::write($e, 'level_start', ['level' => $pos, 'status' => 'ok', 'actor' => 'system',
            'message' => 'Nível N' . $pos . ' · ' . $level['name'] . ' iniciado (' . implode(', ', $names) . '). Sem ACK em ' . (int) $level['wait_min'] . ' min, sobe.',
            'detail' => ['channels' => $level['channel_list'], 'targets' => $names, 'wait_min' => (int) $level['wait_min']]]);
        self::notify($e, $level, 0);
        return true;
    }

    /** Avisa os alvos do nível por todos os canais dele. */
    public static function notify(array $e, array $level, int $round): void
    {
        global $DB;
        $roles = self::recipientRoles($e, $level);
        $users = array_keys($roles);
        $channels = $level['channel_list'];
        if (in_array('popup', $channels, true) && !in_array('hub', $channels, true) && Channels::enabled('hub') && Settings::bool('hub_with_popup')) {
            $channels[] = 'hub'; // quem recebe o pop-up recebe também o alerta no app Mobile Hub
        }
        if (!$users) {
            Log::write($e, 'no_recipient', ['level' => (int) $level['position'], 'status' => 'warn',
                'message' => 'Nenhum usuário ativo encontrado nos alvos do nível N' . $level['position'] . '; seguindo para o próximo nível agora.']);
            $DB->update(Escalation::TABLE, ['next_action_at' => date('Y-m-d H:i:s')], ['id' => $e['id']]);
        }
        if ($users) {
            Bridge::notify($e, $users, '[' . mb_strtoupper(Escalation::severity((int) $e['severity'])[0]) . '] ' . $e['title'], 'Nível N' . $level['position'] . ' · ' . $level['name'] . ': assuma para interromper a escalada.', Bridge::levelLevel((int) $e['severity']));
        }
        foreach ($channels as $ch) {
            if ($ch === 'teams') {
                Dispatcher::deliver($e, $level, 'teams', 0, $round);
                continue;
            }
            foreach ($roles as $uid => $role) {
                Dispatcher::deliver($e, $level, $ch, $uid, $round, 'level', $role);
            }
        }
    }

    /** Sem ACK: sobe para o próximo nível, repete o último ou dá a cadeia por esgotada. */
    private static function advance(array $e): int
    {
        global $DB;
        $pos = (int) $e['level'];
        $policy = Policy::get((int) $e['policies_id']);
        if (!$policy) {
            return 0;
        }
        $waited = Ui::dur(time() - strtotime((string) ($e['level_since'] ?: $e['opened_at'])));
        if (Policy::level((int) $policy['id'], $pos + 1)) {
            Log::write($e, 'escalate', ['level' => $pos + 1, 'status' => 'warn', 'actor' => 'system',
                'message' => 'Sem ACK após ' . $waited . ' no nível N' . $pos . ': subindo para N' . ($pos + 1) . '.', 'detail' => ['from' => $pos, 'to' => $pos + 1, 'waited_s' => time() - strtotime((string) $e['level_since'])]]);
            self::startLevel($e, $pos + 1);
            return 1;
        }
        $level = Policy::level((int) $policy['id'], $pos);
        if ($level && (int) $e['repeats'] < (int) $policy['max_repeats']) {
            $round = (int) $e['repeats'] + 1;
            $DB->update(Escalation::TABLE, ['repeats' => $round, 'next_action_at' => date('Y-m-d H:i:s', time() + (int) $policy['repeat_min'] * 60), 'date_mod' => date('Y-m-d H:i:s')], ['id' => $e['id']]);
            Log::write($e, 'repeat', ['level' => $pos, 'status' => 'warn', 'actor' => 'system',
                'message' => 'Último nível sem ACK: repetindo o aviso (' . $round . ' de ' . (int) $policy['max_repeats'] . ').']);
            self::notify(Escalation::get((int) $e['id']), $level, $round);
            return 1;
        }
        $DB->update(Escalation::TABLE, ['next_action_at' => null, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $e['id']]);
        Log::write($e, 'exhausted', ['level' => $pos, 'status' => 'fail', 'actor' => 'system',
            'message' => 'A cadeia esgotou sem ACK. Avisando o responsável pela hierarquia.']);
        Dispatcher::notifyOwner(Escalation::get((int) $e['id']), 'exhausted');
        return 1;
    }

    /** Alerta e estouro do SLO de ACK e de resolução (cada um avisa uma vez). */
    private static function slo(array $e): int
    {
        global $DB;
        $policy = Policy::get((int) $e['policies_id']);
        if (!$policy) {
            return 0;
        }
        $n = 0;
        $now = time();
        $opened = strtotime((string) $e['opened_at']);
        $warn = (int) $policy['slo_warn_pct'] / 100;
        $checks = [];
        if ($e['state'] === 'open' && $e['ack_due_at']) {
            $checks[] = ['ack', strtotime($e['ack_due_at']), 'ack_warned', 'ack_breached', (int) $policy['ack_slo_min']];
        }
        if ($e['resolve_due_at']) {
            $checks[] = ['resolve', strtotime($e['resolve_due_at']), 'resolve_warned', 'resolve_breached', (int) $policy['resolve_slo_min']];
        }
        foreach ($checks as [$slo, $due, $warnCol, $breachCol, $minutes]) {
            $label = $slo === 'ack' ? 'ACK' : 'resolução';
            $total = max(1, $due - $opened);
            if (!(int) $e[$breachCol] && $now >= $due) {
                $DB->update(Escalation::TABLE, [$breachCol => 1, $warnCol => 1, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $e['id']]);
                Log::write($e, 'slo_breach', ['status' => 'fail', 'actor' => 'system', 'message' => 'SLO de ' . $label . ' estourado (' . $minutes . ' min). Aberto há ' . Ui::dur($now - $opened) . '.',
                    'detail' => ['slo' => $slo, 'limit_min' => $minutes, 'age_s' => $now - $opened]]);
                Dispatcher::notifyOwner(Escalation::get((int) $e['id']), 'slo_breach:' . $slo);
                $n++;
            } elseif (!(int) $e[$warnCol] && !(int) $e[$breachCol] && ($now - $opened) >= $total * $warn) {
                $DB->update(Escalation::TABLE, [$warnCol => 1, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $e['id']]);
                Log::write($e, 'slo_warn', ['status' => 'warn', 'actor' => 'system', 'message' => 'SLO de ' . $label . ' em risco: ' . (int) $policy['slo_warn_pct'] . '% do prazo de ' . $minutes . ' min já passou.',
                    'detail' => ['slo' => $slo, 'limit_min' => $minutes, 'left_s' => $due - $now]]);
                Dispatcher::notifyOwner(Escalation::get((int) $e['id']), 'slo_warn:' . $slo);
                $n++;
            }
        }
        return $n;
    }

    // ------------------------------------------------------------------ destinatários

    /** Usuários ativos acionados pelo nível (ids), com ou sem poder de agir. */
    public static function recipients(array $e, array $level): array
    {
        return array_keys(self::recipientRoles($e, $level));
    }

    /**
     * Usuários ativos acionados pelo nível: id => papel. "act" = escalado (pode agir); "notify" = só é notificado.
     * Quem aparece nos dois papéis fica como escalado. Quem foi marcado como "somente notificado" nas Permissões (usuário ou
     * perfil) recebe como notificado, mesmo que o nível o liste como escalado.
     */
    public static function recipientRoles(array $e, array $level): array
    {
        global $DB;
        $roles = [];
        $put = function (array $ids, string $role) use (&$roles): void {
            foreach ($ids as $id) {
                $id = (int) $id;
                if ($id && (($roles[$id] ?? 'notify') !== 'act')) {
                    $roles[$id] = $role;
                }
            }
        };
        foreach ($level['targets'] as $t) {
            $id = (int) $t['items_id'];
            $role = ($t['role'] ?? 'act') === 'notify' ? 'notify' : 'act';
            switch ($t['type']) {
                case 'user':
                    $put([$id], $role);
                    break;
                case 'group':
                case 'groupmgr':
                    $where = ['groups_id' => $id];
                    if ($t['type'] === 'groupmgr') {
                        $where['is_manager'] = 1;
                    }
                    $members = [];
                    foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_groups_users', 'WHERE' => $where]) as $r) {
                        $members[] = (int) $r['users_id'];
                    }
                    $put($members, $role);
                    break;
                case 'source': // pessoas que o plugin de origem mandou junto com o item
                    $put(explode(',', (string) ($e['source_users'] ?? '')), $role);
                    break;
                case 'supervisor':
                    // sem gestor cadastrado, vale o reserva indicado pelo plugin de origem
                    $put(self::supervisorsOf(self::baseUsers($e, (int) $level['position'])) ?: explode(',', (string) ($e['source_fallback'] ?? '')), $role);
                    break;
                default: // plantão: v0.2
                    break;
            }
        }
        if (!$roles) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_users', 'WHERE' => ['id' => array_keys($roles), 'is_active' => 1, 'is_deleted' => 0]]) as $u) {
            $uid = (int) $u['id'];
            $out[$uid] = $roles[$uid] === 'act' && !Perms::notifyOnly($uid) ? 'act' : 'notify';
        }
        return $out;
    }

    /** Quem já foi acionado nos níveis anteriores e os técnicos atribuídos ao chamado: base para "gestor do responsável". */
    private static function baseUsers(array $e, int $pos): array
    {
        global $DB;
        $ids = [];
        foreach ($DB->request(['SELECT' => 'users_id', 'DISTINCT' => true, 'FROM' => Escalation::DELIVERIES, 'WHERE' => ['escalations_id' => $e['id'], 'level' => ['<', $pos], 'kind' => 'level', ['NOT' => ['users_id' => 0]]]]) as $r) {
            $ids[] = (int) $r['users_id'];
        }
        if ($e['source'] === 'ticket' && (int) $e['items_id']) {
            foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => (int) $e['items_id'], 'type' => 2]]) as $r) {
                $ids[] = (int) $r['users_id'];
            }
        }
        return array_values(array_unique(array_filter($ids)));
    }

    private static function supervisorsOf(array $users): array
    {
        global $DB;
        if (!$users || !$DB->fieldExists('glpi_users', 'users_id_supervisor')) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['SELECT' => 'users_id_supervisor', 'FROM' => 'glpi_users', 'WHERE' => ['id' => $users]]) as $r) {
            if ((int) $r['users_id_supervisor']) {
                $out[] = (int) $r['users_id_supervisor'];
            }
        }
        return $out;
    }
}
