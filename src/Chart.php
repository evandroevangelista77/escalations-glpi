<?php

namespace GlpiPlugin\Escalations;

/**
 * Gráficos da tela no padrão dos plugins OAK: Apache ECharts que o GLPI já traz (public/js/charts.js desenha).
 * O PHP só entrega os dados num atributo JSON; a página precisa chamar Html::requireJs('charts').
 */
class Chart
{
    private static function node(string $cls, array $data, string $aria): string
    {
        return "<div class='$cls' role='img' aria-label='" . Ui::e($aria) . "' data-chart='" . Ui::e(json_encode($data, JSON_UNESCAPED_UNICODE)) . "'></div>";
    }

    /**
     * Linhas e/ou barras por mês.
     * @param array $labels  rótulos do eixo X
     * @param array $series  [['name' =>, 'color' =>, 'values' => [float|null], 'type' => 'line'|'bar'], ...]
     * @param array $drawers chave da gaveta de cada mês (clicar no ponto ou na barra abre)
     */
    public static function months(array $labels, array $series, ?float $target = null, string $unit = '', string $aria = '', array $drawers = []): string
    {
        $has = false;
        foreach ($series as &$s) {
            $s['values'] = array_values($s['values']);
            $s['type'] ??= 'line';
            $has = $has || (bool) array_filter($s['values'], fn ($v) => $v !== null);
        }
        unset($s);
        if (!$has) {
            return "<div class='text-secondary small p-3'>Sem dados no período.</div>";
        }
        return self::node('esc-echart', ['labels' => array_values($labels), 'series' => $series, 'target' => $target,
            'targetLabel' => $target !== null ? 'meta ' . Kpi::fmt($target, $unit) : '', 'unit' => $unit, 'drawers' => array_values($drawers)], $aria);
    }

    /** Minigráfico de tendência para a linha da tabela. */
    public static function spark(array $values, string $color): string
    {
        $vals = array_values($values);
        if (count(array_filter($vals, fn ($v) => $v !== null)) < 2) {
            return "<span class='text-secondary small'>—</span>";
        }
        return self::node('esc-espark', ['spark' => $vals, 'color' => $color], 'Tendência dos últimos meses');
    }
}
