/**
 * Gráficos do Escalations no padrão dos plugins OAK (Apache ECharts do GLPI, /lib/echarts.js): degradê, barras
 * arredondadas, valores visíveis, meta tracejada, dica ao passar o mouse e clique abrindo a gaveta do mês.
 * Cada nó .esc-echart / .esc-espark traz os dados no atributo data-chart (JSON, passa na CSP).
 */
(() => {
    const rgba = (hex, a) => { const n = parseInt(hex.slice(1), 16); return `rgba(${(n >> 16) & 255},${(n >> 8) & 255},${n & 255},${a})`; };
    const vgrad = (c, a, b) => new echarts.graphic.LinearGradient(0, 0, 0, 1, [{offset: 0, color: rgba(c, a)}, {offset: 1, color: rgba(c, b)}]);
    const num = (v) => (v === null || v === undefined ? '—' : Number(v).toLocaleString('pt-BR', {maximumFractionDigits: 1}));

    function theme() {
        const body = getComputedStyle(document.body);
        const rgb = (body.color.match(/\d+(\.\d+)?/g) || [30, 41, 59]).slice(0, 3).map(Number);
        const dark = (rgb[0] + rgb[1] + rgb[2]) / 3 > 140;
        const alpha = (a) => `rgba(${rgb[0]},${rgb[1]},${rgb[2]},${a})`;
        return {dark, font: body.fontFamily || 'sans-serif', text: alpha(0.92), muted: alpha(0.62), grid: alpha(0.1)};
    }

    function option(d, t) {
        const suffix = d.unit === '%' ? '%' : (d.unit === 'min' ? ' min' : '');
        const lines = d.series.filter((s) => s.type === 'line');
        const all = d.series.flatMap((s) => s.values).concat(d.target === null ? [] : [d.target]).filter((v) => v !== null);
        const min = d.unit === '%' && Math.min(...all) >= 40 ? Math.floor((Math.min(...all) - 5) / 10) * 10 : 0;
        const labels = d.series.length === 1 || d.labels.length <= 6;
        return {
            textStyle: {fontFamily: t.font, color: t.text},
            animationDuration: 900,
            animationEasing: 'cubicOut',
            grid: {left: 6, right: 18, top: d.series.length > 1 || d.target !== null ? 40 : 22, bottom: 4, containLabel: true},
            legend: d.series.length > 1 ? {top: 0, right: 4, icon: 'circle', itemWidth: 9, itemHeight: 9, itemGap: 14, textStyle: {color: t.muted, fontSize: 12}} : undefined,
            // a meta tem legenda própria, no canto, para não cobrir barras e valores
            graphic: d.target === null ? [] : [{type: 'text', left: 6, top: 4, silent: true, style: {text: '- - -  ' + d.targetLabel, fill: '#ef4444', fontSize: 12, fontWeight: 600, fontFamily: t.font}}],
            tooltip: {
                trigger: 'axis', confine: true, padding: [9, 13], borderWidth: 1, borderColor: t.grid,
                backgroundColor: t.dark ? 'rgba(15,23,42,.96)' : 'rgba(255,255,255,.98)',
                textStyle: {color: t.dark ? '#e2e8f0' : '#1e293b', fontFamily: t.font, fontSize: 12},
                extraCssText: 'border-radius:10px;box-shadow:0 12px 32px rgba(0,0,0,.38);',
                formatter: (ps) => `<b>${d.labels[ps[0].dataIndex]}</b><br>` + ps.map((p) => `${p.marker} ${p.seriesName}: <b>${num(p.value)}${p.value === null ? '' : suffix}</b>`).join('<br>')
                    + (d.target !== null ? `<br><span style="opacity:.7">${d.targetLabel}</span>` : '')
                    + (d.drawers.length ? '<br><span style="opacity:.6;font-size:11px">Clique para ver os detalhes</span>' : ''),
            },
            xAxis: {type: 'category', data: d.labels, boundaryGap: true, axisLine: {lineStyle: {color: t.grid}}, axisTick: {show: false}, axisLabel: {color: t.muted, fontSize: 11}},
            yAxis: {type: 'value', min, max: d.unit === '%' ? 100 : (v) => (d.target > v.max ? Math.ceil(d.target * 1.15) : null),
                axisLabel: {color: t.muted, fontSize: 11}, splitLine: {lineStyle: {color: t.grid, type: 'dashed'}}},
            series: d.series.map((s, i) => {
                const meta = i === 0 && d.target !== null ? {silent: true, symbol: 'none', lineStyle: {color: '#ef4444', type: 'dashed', width: 1.4},
                    label: {show: false}, data: [{yAxis: d.target}]} : undefined;
                const label = {show: labels, position: 'top', color: t.text, fontSize: 10, fontWeight: 600, formatter: (p) => (p.value === null ? '' : num(Math.round(p.value)))};
                if (s.type === 'bar') {
                    return {name: s.name, type: 'bar', barMaxWidth: 22, barGap: '20%', data: s.values, cursor: d.drawers.length ? 'pointer' : 'default',
                        itemStyle: {color: vgrad(s.color, 1, 0.45), borderRadius: [5, 5, 0, 0]}, emphasis: {itemStyle: {color: s.color}}, label, markLine: meta};
                }
                return {name: s.name, type: 'line', smooth: 0.25, symbol: 'circle',
                    // com duas linhas, o valor da mais alta vai em cima e o da mais baixa embaixo
                    data: s.values.map((v, k) => ({value: v, label: {position: lines.some((o) => o !== s && o.values[k] !== null && (o.values[k] > v || (o.values[k] === v && i > 0))) ? 'bottom' : 'top'}})), symbolSize: 8, cursor: d.drawers.length ? 'pointer' : 'default',
                    lineStyle: {width: 3, color: s.color}, itemStyle: {color: s.color, borderColor: '#fff', borderWidth: 2},
                    areaStyle: {color: vgrad(s.color, lines.length > 1 ? 0.18 : 0.28, 0.01)},
                    label: {...label, position: undefined, color: lines.length > 1 ? s.color : t.text}, markLine: meta};
            }),
        };
    }

    const spark = (d) => ({
        grid: {left: 3, right: 6, top: 5, bottom: 3},
        xAxis: {type: 'category', show: false, data: d.spark.map((_, i) => i)},
        yAxis: {type: 'value', show: false, scale: true},
        series: [{type: 'line', smooth: 0.25, data: d.spark, connectNulls: true, showSymbol: false, silent: true, lineStyle: {width: 2.2, color: d.color}, areaStyle: {color: vgrad(d.color, 0.28, 0.02)},
            markPoint: {symbol: 'circle', symbolSize: 6, itemStyle: {color: d.color}, label: {show: false}, data: [{coord: [d.spark.length - 1, d.spark[d.spark.length - 1]]}]}}],
    });

    function init() {
        if (typeof window.echarts === 'undefined') return false;
        const t = theme();
        document.querySelectorAll('.esc-echart[data-chart], .esc-espark[data-chart]').forEach((el) => {
            if (echarts.getInstanceByDom(el)) return;
            const d = JSON.parse(el.dataset.chart);
            const chart = echarts.init(el);
            chart.setOption(d.spark ? spark(d) : option(d, t));
            if (!d.spark && d.drawers.length) {
                // clique na barra, no ponto ou na coluna do mês
                chart.getZr().on('click', (ev) => {
                    if (!chart.containPixel('grid', [ev.offsetX, ev.offsetY])) return;
                    const i = Math.round(chart.convertFromPixel({xAxisIndex: 0}, ev.offsetX));
                    if (d.drawers[i]) window.OakDrawer?.fromTemplate(d.drawers[i]);
                });
            }
            new ResizeObserver(() => chart.resize()).observe(el);
        });
        return true;
    }

    // o ECharts do GLPI vem no rodapé: desenha assim que ele existir, sem esperar imagens e requisições da página (evento load)
    let tries = 0;
    const start = () => { if (!init() && ++tries < 600) setTimeout(start, 200); };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
