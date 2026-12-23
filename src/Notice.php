<?php

namespace GlpiPlugin\Escalations;

/**
 * Avisos dos plugins em pop-up (sem hierarquia, sem ACK): "chegou uma ideia nova para avaliar", "sua ideia virou iniciativa".
 * Usam o mesmo pop-up do escalonamento, mas aparecem para qualquer usuário logado (não exigem direito no Escalations)
 * e ficam até a pessoa clicar em "Ciente" ou abrir o item. Outros plugins chamam Api::notify().
 * Ligados/desligados em Configurações → Pop-up no GLPI ("Avisos dos plugins"), independente do pop-up de escalonamento.
 */
class Notice
{
    public const TABLE = 'glpi_plugin_escalations_notices';

    /** Tons dos avisos: info (azul), success (verde), warning (âmbar), danger (vermelho). */
    public const TONES = ['info' => '#3b82f6', 'success' => '#22c55e', 'warning' => '#f59e0b', 'danger' => '#ef4444'];

    public static function enabled(): bool
    {
        global $DB;
        return Settings::bool('notices_enabled') && $DB->tableExists(self::TABLE);
    }

    /**
     * Grava um aviso para cada usuário (um por plugin/tipo/chave/usuário: chamar de novo não duplica).
     *
     * @return int quantos avisos novos
     */
    public static function create(string $plugin, string $type, string $key, array $users, string $title, string $summary = '', string $url = '', string $tone = 'info', string $label = ''): int
    {
        global $DB;
        $muted = array_filter(array_map('trim', explode(',', Settings::get('muted_plugins'))));
        if (in_array(Api::slug($plugin), $muted, true)) {
            return 0;
        }
        $now = date('Y-m-d H:i:s');
        $n = 0;
        foreach (array_unique(array_filter(array_map('intval', $users))) as $uid) {
            $dedup = mb_substr(Api::slug($plugin) . ':' . Api::slug($type) . ':' . $key . ':' . $uid, 0, 190);
            if (countElementsInTable(self::TABLE, ['dedup_key' => $dedup])) {
                continue;
            }
            $DB->insert(self::TABLE, [
                'plugin_key' => mb_substr(Api::slug($plugin), 0, 40), 'type_key' => mb_substr(Api::slug($type), 0, 60), 'ref_key' => mb_substr($key, 0, 120), 'dedup_key' => $dedup,
                'users_id' => $uid, 'label' => mb_substr($label, 0, 100), 'title' => mb_substr($title, 0, 255), 'summary' => mb_substr($summary, 0, 1000), 'url' => mb_substr($url, 0, 500),
                'tone' => isset(self::TONES[$tone]) ? $tone : 'info', 'status' => 'queued', 'date_creation' => $now,
            ]);
            $n++;
        }
        return $n;
    }

    /** Avisos ainda não lidos do usuário, no formato do pop-up. */
    public static function pending(int $uid, int $limit = 5): array
    {
        global $DB, $CFG_GLPI;
        if (!self::enabled()) {
            return [];
        }
        $now = date('Y-m-d H:i:s');
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['users_id' => $uid, 'status' => ['queued', 'shown']], 'ORDER' => ['id'], 'LIMIT' => $limit]) as $r) {
            if ($r['status'] === 'queued') {
                $DB->update(self::TABLE, ['status' => 'shown', 'shown_at' => $now], ['id' => $r['id']]);
            }
            $url = (string) $r['url'];
            if ($url !== '' && str_starts_with($url, '/') && !str_starts_with($url, (string) $CFG_GLPI['root_doc'] . '/')) {
                $url = $CFG_GLPI['root_doc'] . $url;
            }
            $out[] = [
                'id' => 'n' . (int) $r['id'], 'notice' => true, 'label' => (string) ($r['label'] ?: 'Aviso'), 'title' => (string) $r['title'], 'summary' => (string) $r['summary'],
                'url' => $url, 'color' => self::TONES[$r['tone']] ?? self::TONES['info'], 'age' => Ui::dur(time() - strtotime((string) $r['date_creation'])), 'can_ack' => false,
            ];
        }
        return $out;
    }

    /** "Ciente" (ou abriu o item): o aviso não aparece mais. */
    public static function read(int $id, int $uid): void
    {
        global $DB;
        $DB->update(self::TABLE, ['status' => 'read', 'read_at' => date('Y-m-d H:i:s')], ['id' => $id, 'users_id' => $uid]);
    }
}
