<?php

namespace GlpiPlugin\Escalations;

/**
 * Gaveta lateral (a mesma dos plugins Marketing, CRM, PMO...). Cada tela registra o conteúdo com
 * Drawer::add() e, no fim, Menu::footer() imprime os <template id="dr-chave">; um elemento com
 * data-drawer="chave" abre a gaveta (drawer.js).
 */
class Drawer
{
    private static array $templates = [];

    public static function add(string $key, string $title, string $icon, string $color, string $html): void
    {
        self::$templates[$key] = [$title, $icon, $color, $html];
    }

    public static function has(string $key): bool
    {
        return isset(self::$templates[$key]);
    }

    public static function flush(): string
    {
        $out = '';
        foreach (self::$templates as $key => [$title, $icon, $color, $html]) {
            $out .= "<template id='dr-" . Ui::e($key) . "' data-title='" . Ui::e($title) . "' data-icon='" . Ui::e($icon) . "' data-color='" . Ui::e($color) . "'><div>$html</div></template>";
        }
        self::$templates = [];
        return $out;
    }

    /** Texto de apoio no topo da gaveta. */
    public static function lead(string $text): string
    {
        return "<div class='esc-dr-lead'>" . Ui::e($text) . '</div>';
    }

    public static function section(string $text): string
    {
        return "<div class='esc-dr-sec'>" . Ui::e($text) . '</div>';
    }

    /** Um item: título, linha de apoio, valor/selo à direita (HTML já seguro) e, se houver, o link. */
    public static function item(string $title, string $meta = '', string $right = '', string $url = '', string $color = '#3b82f6'): string
    {
        $tag = $url !== '' ? 'a' : 'div';
        return "<$tag class='esc-dr-item' style='--oc:$color'" . ($url !== '' ? " href='" . Ui::e($url) . "'" : '') . "><div class='d-flex justify-content-between gap-2 align-items-center'><div><div class='t'>"
            . Ui::e($title) . '</div>' . ($meta !== '' ? "<div class='m'>" . Ui::e($meta) . '</div>' : '') . '</div>' . ($right !== '' ? "<div class='text-end'>$right</div>" : '') . "</div></$tag>";
    }

    /**
     * Lista de itens [título, meta, direita, url, cor] com texto de apoio e total opcional.
     * Sem itens, mostra uma mensagem.
     */
    public static function list(array $items, string $lead = '', string $totalLabel = '', string $totalValue = '', string $empty = 'Nada a mostrar aqui.'): string
    {
        $html = $lead !== '' ? self::lead($lead) : '';
        foreach ($items as $i) {
            $html .= self::item($i[0], $i[1] ?? '', $i[2] ?? '', $i[3] ?? '', $i[4] ?? '#3b82f6');
        }
        if (!$items) {
            $html .= "<div class='text-secondary'>" . Ui::e($empty) . '</div>';
        }
        if ($totalLabel !== '') {
            $html .= "<div class='esc-dr-total'><span>" . Ui::e($totalLabel) . "</span><span>$totalValue</span></div>";
        }
        return $html;
    }

    /**
     * Lista de escalonamentos por trás de um número. Só mostra os que o usuário pode ver (até $max).
     * $meta e $right recebem o registro e devolvem a linha de apoio e o HTML da direita.
     */
    public static function cases(array $rows, string $lead, ?callable $meta = null, ?callable $right = null, string $empty = 'Nada nesta condição.', int $max = 50): string
    {
        $items = [];
        $total = 0;
        foreach ($rows as $e) {
            if (!Escalation::canSee($e)) {
                continue;
            }
            $total++;
            if (count($items) >= $max) {
                continue;
            }
            $sev = Escalation::severity((int) $e['severity']);
            $items[] = [
                $e['title'],
                $meta ? $meta($e) : $e['trace_id'] . ' · N' . (int) $e['level'] . ' · ' . (Escalation::STATES[$e['state']][0] ?? $e['state']) . ' · aberto em ' . Ui::dt($e['opened_at']),
                $right ? $right($e) : Ui::badge($sev[0], $sev[1]),
                Escalation::url((int) $e['id']),
                $sev[1],
            ];
        }
        if ($total > $max) {
            $lead .= " Mostrando {$max} de {$total}.";
        }
        return self::list($items, $lead, 'Escalonamentos', (string) $total, $empty);
    }

    /** Chamados por trás de um número: só os que o usuário pode abrir. */
    public static function tickets(array $tickets, string $lead, string $total, int $max = 40): string
    {
        global $CFG_GLPI;
        $items = [];
        foreach ($tickets as $t) {
            if (count($items) >= $max) {
                break;
            }
            $obj = new \Ticket();
            if (!$obj->getFromDB((int) $t['id']) || !$obj->canViewItem()) {
                continue;
            }
            $items[] = ['#' . (int) $t['id'] . ' · ' . $t['name'], 'aberto em ' . Ui::dt($t['date']) . ' · prazo ' . Ui::dt($t['time_to_resolve']), '', $CFG_GLPI['root_doc'] . '/front/ticket.form.php?id=' . (int) $t['id']];
        }
        return self::list($items, $lead . (count($tickets) > count($items) ? ' Mostrando ' . count($items) . ' de ' . count($tickets) . '.' : ''), 'Chamados', $total, 'Nenhum chamado para mostrar.');
    }

    /** Botões no pé da gaveta: [[rótulo, url, ícone, classe], ...]. */
    public static function actions(array $buttons): string
    {
        $html = "<div class='esc-dr-actions'>";
        foreach ($buttons as [$label, $url, $icon, $cls]) {
            $html .= Ui::button($label, $url, $icon, $cls);
        }
        return $html . '</div>';
    }
}
