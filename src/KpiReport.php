<?php

namespace GlpiPlugin\Escalations;

/**
 * Relatório executivo dos KPIs do escalonamento (A4 paisagem): capa, sumário executivo, painel de KPIs com desvios,
 * tendências, tempos por hierarquia, tratativas, casos fora do prazo e metodologia. Gráficos em vetor.
 */
class KpiReport
{
    private const NAVY = [15, 23, 42];
    private const BLUE = [37, 99, 235];
    private const MUTED = [100, 116, 139];
    private const LIGHT = [241, 245, 249];
    private const LINE = [203, 213, 225];
    private const RED = [220, 38, 38];
    private const L = 14;
    private const W = 269;

    private ReportPdf $p;

    // ------------------------------------------------------------------ dados

    public static function data(string $month, int $policy = 0): array
    {
        $months = Kpi::months($month, 6);
        $series = [];
        foreach ($months as $m) {
            $c = Kpi::compute($m, $policy);
            $series[$m] = $c['values'] + ['ack_breaches' => $c['ack_breaches'], 'res_breaches' => $c['res_breaches']];
        }
        $board = Kpi::board($month, $policy);
        $actions = [];
        foreach ($board as $k) {
            foreach ($k['actions'] as $a) {
                $actions[] = $a + ['kpi' => $k['name']];
            }
        }
        $pol = $policy ? (Policy::get($policy)['name'] ?? '') : '';
        return ['month' => $month, 'months' => $months, 'series' => $series, 'board' => $board, 'count' => Kpi::count($board), 'cases' => Kpi::caseDeviations($month, $policy),
            'byPolicy' => Kpi::byPolicy($month), 'actions' => $actions, 'now' => Kpi::compute($month, $policy), 'scope' => $pol !== '' ? $pol : 'Todas as hierarquias',
            'generated' => date('d/m/Y H:i'), 'partial' => $month === date('Y-m')];
    }

    public static function pdf(array $d, string $author): string
    {
        return (new self($d, $author))->build();
    }

    private function __construct(private array $d, private string $author)
    {
        $this->p = new ReportPdf('L', 'mm', 'A4', true, 'UTF-8');
        $f = dirname(__DIR__) . '/public/img/logo.png';
        if (is_file($f) && ($bytes = @file_get_contents($f)) !== false && ($info = @getimagesizefromstring($bytes))) {
            $this->p->logoData = $bytes;
            $this->p->logoRatio = $info[0] / max(1, $info[1]);
        }
    }

    private function build(): string
    {
        $p = $this->p;
        $p->SetCreator('Escalations');
        $p->SetAuthor($this->author);
        $p->SetTitle('Relatório Executivo de KPIs do Escalonamento');
        $p->SetMargins(self::L, 28, 14);
        $p->SetAutoPageBreak(false);
        $p->setCellPaddings(0, 0, 0, 0); // a largura medida é a largura útil: sem isso o texto quebra em duas linhas
        $p->footerText = 'Escalations · ' . $this->d['generated'] . ' · ' . self::t($this->author) . ' · Confidencial';
        $p->headerRight = 'KPIs do escalonamento · ' . Kpi::label($this->d['month']);
        $this->cover();
        $this->summary();
        $this->boardPage();
        $this->trends();
        $this->times();
        $this->deviations();
        $this->cases();
        $this->method();
        return $p->Output('kpis.pdf', 'S');
    }

    // ------------------------------------------------------------------ utilidades

    private static function t($v): string
    {
        $s = str_replace(['→', '≥', '≤', '−', '÷', '×'], ['>', '>=', '<=', '-', '/', 'x'], (string) $v);
        return (string) preg_replace('/[^\x{0009}\x{000A}\x{0020}-\x{00FF}\x{2013}\x{2014}\x{2018}\x{2019}\x{201C}\x{201D}\x{2022}\x{2026}]/u', '', $s);
    }

    private static function rgb(string $hex): array
    {
        $h = ltrim($hex, '#');
        return [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))];
    }

    private function txt(float $x, float $y, float $w, string $text, float $size = 9, bool $bold = false, array $color = self::NAVY, string $align = 'L'): void
    {
        $p = $this->p;
        $p->SetFont('helvetica', $bold ? 'B' : '', $size);
        $text = self::t($text);
        if ($p->GetStringWidth($text) > $w - 0.6) {
            while (mb_strlen($text) > 1 && $p->GetStringWidth(rtrim($text) . '...') > $w - 0.6) {
                $text = mb_substr($text, 0, -1);
            }
            $text = rtrim($text, ' ,;:-') . '...';
        }
        $p->SetTextColor(...$color);
        $p->SetXY($x, $y);
        $text = str_replace(' ', "\xc2\xa0", $text); // célula de uma linha: não deixar o TCPDF quebrar
        $p->Cell($w, $size * 0.45, $text, 0, 0, $align);
    }

    private function para(float $x, float $y, float $w, string $text, float $size = 9, array $color = self::NAVY): float
    {
        $this->p->SetFont('helvetica', '', $size);
        $this->p->SetTextColor(...$color);
        $this->p->SetXY($x, $y);
        $this->p->MultiCell($w, $size * 0.5, self::t($text), 0, 'L', false, 1);
        return $this->p->GetY();
    }

    private function page(string $title): float
    {
        $this->p->AddPage();
        $this->p->SetFillColor(...self::BLUE);
        $this->p->Rect(self::L, 28, 1.6, 8, 'F');
        $this->txt(self::L + 4, 28.6, self::W - 4, $title, 15, true);
        return 42;
    }

    private function h2(float $y, string $text): float
    {
        $this->txt(self::L, $y, self::W, $text, 10.5, true, self::BLUE);
        $this->p->SetLineWidth(0.2);
        $this->p->SetDrawColor(...self::LINE);
        $this->p->Line(self::L, $y + 5.2, self::L + self::W, $y + 5.2);
        return $y + 8;
    }

    private function tile(float $x, float $y, float $w, string $label, string $value, string $hint, array $color): void
    {
        $this->p->SetFillColor(255, 255, 255);
        $this->p->SetDrawColor(...self::LINE);
        $this->p->SetLineWidth(0.2);
        $this->p->RoundedRect($x, $y, $w, 24, 2, '1111', 'DF');
        $this->p->SetFillColor(...$color);
        $this->p->Rect($x, $y + 1.5, 1.4, 21, 'F');
        $this->txt($x + 4, $y + 3, $w - 6, mb_strtoupper($label), 6.8, true, self::MUTED);
        $this->txt($x + 4, $y + 8.5, $w - 6, $value, 15, true);
        $this->txt($x + 4, $y + 17.5, $w - 6, $hint, 6.8, false, self::MUTED);
    }

    /** $cols = [[título, largura, alinhamento]]; célula = texto ou [texto, cor]. Repete o cabeçalho na quebra. */
    private function table(float $y, array $cols, array $rows, string $empty = 'Nada a mostrar.'): float
    {
        // as larguras das colunas são proporções: esticam até a largura útil
        $scale = self::W / array_sum(array_column($cols, 1));
        $cols = array_map(fn ($c) => [$c[0], $c[1] * $scale, $c[2]], $cols);
        $head = function (float $y) use ($cols) {
            $this->p->SetFillColor(...self::NAVY);
            $this->p->Rect(self::L, $y, self::W, 6.5, 'F');
            $x = self::L;
            foreach ($cols as [$t, $w, $al]) {
                $this->txt($x + 1.5, $y + 1.7, $w - 3, $t, 7.2, true, [255, 255, 255], $al);
                $x += $w;
            }
            return $y + 6.5;
        };
        if ($y > 175) {
            $this->p->AddPage();
            $y = 28;
        }
        $y = $head($y);
        if (!$rows) {
            $this->txt(self::L + 2, $y + 2.5, self::W - 4, $empty, 8.5, false, self::MUTED);
            return $y + 9;
        }
        foreach ($rows as $i => $row) {
            if ($y > 188) {
                $this->p->AddPage();
                $y = $head(28);
            }
            if ($i % 2 === 0) {
                $this->p->SetFillColor(...self::LIGHT);
                $this->p->Rect(self::L, $y, self::W, 6.4, 'F');
            }
            $x = self::L;
            foreach ($cols as $k => [, $w, $al]) {
                $cell = $row[$k] ?? '';
                [$text, $color] = is_array($cell) ? $cell : [$cell, self::NAVY];
                $this->txt($x + 1.5, $y + 1.6, $w - 3, (string) $text, 7.8, is_array($cell), $color, $al);
                $x += $w;
            }
            $y += 6.4;
        }
        return $y + 4;
    }

    /** Gráfico de linhas/barras em vetor: $series = [[nome, cor, valores, 'line'|'bar']]. */
    private function chart(float $x, float $y, float $w, float $h, string $title, array $series, ?float $target, string $unit): void
    {
        $p = $this->p;
        $this->txt($x, $y, $w, $title, 8.8, true);
        $all = $target !== null ? [$target] : [];
        foreach ($series as $s) {
            $all = array_merge($all, array_filter($s[2], fn ($v) => $v !== null));
        }
        $top = $y + 9;
        $ph = $h - 19;
        $left = $x + 11;
        $pw = $w - 12;
        if (!$all) {
            $this->txt($x, $top + 8, $w, 'Sem dados no período.', 8, false, self::MUTED);
            return;
        }
        $min = $unit === '%' && min($all) >= 40 ? floor((min($all) - 5) / 10) * 10 : 0;
        $max = $unit === '%' ? 100 : (max($all) <= 0 ? 1 : max($all) * 1.18);
        $py = fn (float $v) => $top + $ph - ($v - $min) / max(0.0001, $max - $min) * $ph;
        $p->SetLineStyle(['width' => 0.15, 'dash' => 0, 'color' => self::LINE]);
        for ($g = 0; $g <= 4; $g++) {
            $v = $min + ($max - $min) * $g / 4;
            $p->Line($left, $py($v), $left + $pw, $py($v));
            $this->txt($x, $py($v) - 1.5, 10, number_format($v, 0, ',', '.'), 6, false, self::MUTED, 'R');
        }
        $labels = array_map([Kpi::class, 'label'], $this->d['months']);
        $slot = $pw / count($labels);
        $px = fn (int $i) => $left + $slot * $i + $slot / 2;
        foreach ($labels as $i => $lb) {
            $this->txt($px($i) - $slot / 2, $top + $ph + 1.2, $slot, $lb, 6.4, false, self::MUTED, 'C');
        }
        $bars = array_values(array_filter($series, fn ($s) => $s[3] === 'bar'));
        $bw = min(7.0, $slot * 0.7 / max(1, count($bars)));
        foreach ($bars as $bi => $s) {
            $p->SetFillColor(...$s[1]);
            foreach (array_values($s[2]) as $i => $v) {
                if ($v === null) {
                    continue;
                }
                $bx = $px($i) - $bw * count($bars) / 2 + $bw * $bi;
                $p->Rect($bx, $py((float) $v), $bw - 0.5, max(0.25, $top + $ph - $py((float) $v)), 'F');
                if (count($bars) === 1) {
                    $this->txt($bx - 3, $py((float) $v) - 3.2, $bw + 5.5, number_format((float) $v, 0, ',', '.'), 6, true, self::NAVY, 'C');
                }
            }
        }
        foreach ($series as $s) {
            if ($s[3] !== 'line') {
                continue;
            }
            $prev = null;
            $p->SetLineStyle(['width' => 0.6, 'dash' => 0, 'color' => $s[1]]);
            $p->SetFillColor(...$s[1]);
            foreach (array_values($s[2]) as $i => $v) {
                if ($v === null) {
                    $prev = null;
                    continue;
                }
                $pt = [$px($i), $py((float) $v)];
                if ($prev) {
                    $p->Line($prev[0], $prev[1], $pt[0], $pt[1]);
                }
                $p->Circle($pt[0], $pt[1], 0.8, 0, 360, 'F');
                $prev = $pt;
            }
        }
        if ($target !== null && $target >= $min && $target <= $max) {
            $p->SetLineStyle(['width' => 0.35, 'dash' => '2,1.4', 'color' => self::RED]);
            $p->Line($left, $py($target), $left + $pw, $py($target));
            $this->txt($x + $w - 34, $y + 4.6, 34, '- - meta ' . Kpi::fmt($target, $unit), 6.6, true, self::RED, 'R');
        }
        $p->SetLineStyle(['width' => 0.2, 'dash' => 0, 'color' => self::LINE]);
        $lx = $x + 11;
        foreach ($series as $s) {
            $p->SetFillColor(...$s[1]);
            $p->Rect($lx, $top + $ph + 6.4, 2.4, 2.4, 'F');
            $this->txt($lx + 3.4, $top + $ph + 6, 36, $s[0], 6.6, false, self::MUTED);
            $lx += 40;
        }
    }

    private function status(string $s): array
    {
        return self::rgb(Kpi::STATUS[$s][1]);
    }

    private function target(string $code): ?float
    {
        foreach ($this->d['board'] as $k) {
            if ($k['kind'] === 'auto' && $k['code'] === $code && !(int) $k['policies_id']) {
                return $k['eval']['target'];
            }
        }
        return null;
    }

    private function col(string $code): array
    {
        return array_column($this->d['series'], $code);
    }

    // ------------------------------------------------------------------ páginas

    private function cover(): void
    {
        $p = $this->p;
        $p->AddPage();
        $p->SetFillColor(...self::NAVY);
        $p->Rect(0, 0, 297, 210, 'F');
        $p->SetFillColor(...self::BLUE);
        $p->Rect(0, 0, 297, 3, 'F');
        if ($p->logoData !== null) {
            $h = 48;
            $p->Image('@' . $p->logoData, 148.5 - $h * $p->logoRatio / 2, 16, $h * $p->logoRatio, $h, 'PNG', '', '', false, 300);
        }
        $this->txt(0, 69, 297, 'ESCALATIONS', 13, true, [148, 163, 184], 'C');
        $p->SetLineStyle(['width' => 0.6, 'dash' => 0, 'color' => self::BLUE]);
        $p->Line(118.5, 79, 178.5, 79);
        $this->txt(14, 90, 269, 'Relatório Executivo', 30, true, [255, 255, 255], 'C');
        $this->txt(14, 107, 269, 'KPIs do Escalonamento', 22, false, [255, 255, 255], 'C');
        $this->txt(14, 123, 269, 'Metas, desvios, tempos de resposta e planos de ação', 10.5, false, [148, 163, 184], 'C');
        $this->txt(14, 136, 269, 'Mês de referência: ' . Kpi::label($this->d['month']) . ($this->d['partial'] ? ' (parcial)' : '') . ' · ' . $this->d['scope'], 11, true, [255, 255, 255], 'C');
        $this->txt(14, 166, 269, 'Posição em ' . $this->d['generated'], 10, true, [203, 213, 225], 'C');
        $this->txt(14, 173, 269, 'Preparado por ' . $this->author, 9, false, [148, 163, 184], 'C');
        $this->txt(14, 195, 269, 'Documento confidencial · uso interno · Escalations', 8, false, [100, 116, 139], 'C');
    }

    private function summary(): void
    {
        $d = $this->d;
        $c = $d['count'];
        $v = $d['now']['values'];
        $graded = $c['ok'] + $c['warn'] + $c['bad'];
        $y = $this->page('1. Sumário executivo');
        $w = (self::W - 16) / 5;
        $tiles = [
            ['Aderência às metas', $graded ? round($c['ok'] / $graded * 100) . '%' : '-', $c['ok'] . ' de ' . $graded . ' KPIs com meta e dado', self::BLUE],
            ['Fora da meta', (string) $c['bad'], $c['warn'] . ' em atenção · ' . $c['ok'] . ' dentro', self::RED],
            ['Escalonamentos', (string) $d['now']['total'], 'abertos no mês', [139, 92, 246]],
            ['ACK no prazo', Kpi::fmt($v['ack_slo'], '%'), $d['now']['ack_breaches'] . ' estouro(s)', self::BLUE],
            ['Resolução no prazo', Kpi::fmt($v['res_slo'], '%'), $d['now']['res_breaches'] . ' estouro(s)', [20, 184, 166]],
            ['Casos fora do prazo', (string) count($d['cases']), 'prazos de ACK e resolução estourados', self::RED],
            ['MTTA', Kpi::fmt($v['mtta'], 'min'), 'tempo médio até o ACK', [99, 102, 241]],
            ['MTTR', Kpi::fmt($v['mttr'], 'min'), 'tempo médio até resolver', [14, 165, 233]],
            ['Passaram do N1', Kpi::fmt($v['beyond_n1'], '%'), 'casos que subiram de nível', [245, 158, 11]],
        ];
        foreach ($tiles as $i => [$l, $val, $h, $col]) {
            $this->tile(self::L + ($i % 5) * ($w + 4), $y + intdiv($i, 5) * 28, $w, $l, $val, $h, $col);
        }
        $y += 60;

        $y = $this->h2($y, 'Situação dos KPIs');
        $total = max(1, array_sum($c));
        $x = self::L;
        foreach (Kpi::STATUS as $st => [$label]) {
            if ($c[$st]) {
                $bw = self::W * $c[$st] / $total;
                $this->p->SetFillColor(...$this->status($st));
                $this->p->Rect($x, $y, $bw, 7, 'F');
                $this->txt($x, $y + 1.6, $bw, (string) $c[$st], 9, true, [255, 255, 255], 'C');
                $x += $bw;
            }
        }
        $x = self::L;
        foreach (Kpi::STATUS as $st => [$label]) {
            $this->p->SetFillColor(...$this->status($st));
            $this->p->Rect($x, $y + 10, 2.6, 2.6, 'F');
            $this->txt($x + 4, $y + 9.6, 32, $label, 7.4, false, self::MUTED);
            $x += 36;
        }
        $y += 18;

        $y = $this->h2($y, 'Destaques do mês');
        $hl = [];
        $prevMonth = $d['months'][count($d['months']) - 2] ?? null;
        $prev = $prevMonth ? $d['series'][$prevMonth] : [];
        foreach (['ack_slo' => ['O cumprimento do ACK', '%'], 'mtta' => ['O tempo médio de ACK', 'min'], 'mttr' => ['O tempo médio de resolução', 'min']] as $code => [$name, $unit]) {
            if ($v[$code] !== null && ($prev[$code] ?? null) !== null && abs($v[$code] - $prev[$code]) >= 0.1) {
                $better = ($code === 'ack_slo') === ($v[$code] > $prev[$code]);
                $hl[] = $name . ($better ? ' melhorou' : ' piorou') . ': de ' . Kpi::fmt((float) $prev[$code], $unit) . ' em ' . Kpi::label($prevMonth) . ' para ' . Kpi::fmt((float) $v[$code], $unit) . '.';
            }
        }
        $bad = array_values(array_filter($d['board'], fn ($k) => $k['eval']['status'] === 'bad'));
        usort($bad, fn ($a, $b) => abs($b['eval']['devPct'] ?? 999) <=> abs($a['eval']['devPct'] ?? 999));
        foreach (array_slice($bad, 0, 4) as $k) {
            $hl[] = $k['name'] . ': ' . Kpi::fmt($k['eval']['value'], $k['unit']) . ' contra meta de ' . Kpi::fmt($k['eval']['target'], $k['unit']) . ' (desvio ' . Kpi::fmt($k['eval']['dev'], $k['unit'], true) . ')' . ($k['actions'] ? ', com plano de ação.' : ', ainda sem tratativa.');
        }
        if ($d['cases']) {
            $w0 = $d['cases'][0];
            $hl[] = 'Maior atraso: ' . $w0['trace'] . ' (' . $w0['kind'] . '), ' . Ui::dur($w0['over']) . ' além do prazo.';
        }
        if (!$hl) {
            $hl[] = 'Sem pontos críticos no mês.';
        }
        foreach ($hl as $line) {
            if ($y > 184) {
                break;
            }
            $this->p->SetFillColor(...self::BLUE);
            $this->p->Rect(self::L + 1, $y + 1.6, 1.6, 1.6, 'F');
            $y = $this->para(self::L + 6, $y, self::W - 6, $line, 9) + 2;
        }
    }

    private function boardPage(): void
    {
        $y = $this->page('2. Painel de KPIs: meta, realizado e desvio');
        $order = array_flip(array_keys(Kpi::STATUS));
        $board = $this->d['board'];
        usort($board, fn ($a, $b) => $order[$a['eval']['status']] <=> $order[$b['eval']['status']]);
        $rows = [];
        foreach ($board as $k) {
            $e = $k['eval'];
            $col = $this->status($e['status']);
            $rows[] = [$k['name'], $k['kind'] === 'auto' ? 'Auto' : 'Manual', Kpi::fmt($e['target'], $k['unit']), Kpi::fmt($e['value'], $k['unit']),
                in_array($e['status'], ['bad', 'warn'], true) ? [Kpi::fmt($e['dev'], $k['unit'], true), $col] : Kpi::fmt($e['dev'], $k['unit'], true),
                $e['devPct'] === null ? '-' : Kpi::pctLabel($e['devPct']), [Kpi::STATUS[$e['status']][0], $col]];
        }
        $this->table($y, [['KPI', 62, 'L'], ['Tipo', 13, 'L'], ['Meta', 22, 'R'], ['Realizado', 22, 'R'], ['Desvio', 23, 'R'], ['Desvio %', 16, 'R'], ['Situação', 26, 'R']], $rows, 'Nenhum KPI ativo.');
    }

    private function trends(): void
    {
        $this->page('3. Tendências (6 meses)');
        $w = (self::W - 12) / 3;
        $this->chart(self::L, 42, $w, 70, 'Cumprimento dos SLOs', [['ACK', [59, 130, 246], $this->col('ack_slo'), 'line'], ['Resolução', [20, 184, 166], $this->col('res_slo'), 'line']], $this->target('ack_slo'), '%');
        $this->chart(self::L + $w + 6, 42, $w, 70, 'Volume e ACK estourado', [['Escalonamentos', [139, 92, 246], $this->col('volume'), 'bar'], ['ACK estourado', self::RED, $this->col('ack_breaches'), 'bar']], null, 'qtd');
        $this->chart(self::L + 2 * ($w + 6), 42, $w, 70, 'Tempo médio de ACK (min)', [['MTTA', [99, 102, 241], $this->col('mtta'), 'bar']], $this->target('mtta'), 'min');
        $this->chart(self::L, 118, $w, 70, 'Tempo médio de resolução (min)', [['MTTR', [14, 165, 233], $this->col('mttr'), 'bar']], $this->target('mttr'), 'min');
        $this->chart(self::L + $w + 6, 118, $w, 70, 'Casos que passaram do N1 (%)', [['Passou do N1', [245, 158, 11], $this->col('beyond_n1'), 'line']], $this->target('beyond_n1'), 'qtd');
        $this->chart(self::L + 2 * ($w + 6), 118, $w, 70, 'Falhas de entrega (%)', [['Falhas', self::RED, $this->col('fail'), 'line']], $this->target('fail'), 'qtd');

        // KPIs manuais: um gráfico por indicador
        $manual = array_values(array_filter($this->d['board'], fn ($k) => $k['kind'] === 'manual'));
        foreach (array_chunk($manual, 6) as $pageNo => $chunk) {
            $this->page('3.' . ($pageNo + 1) . ' KPIs manuais (6 meses)');
            foreach ($chunk as $i => $k) {
                $this->chart(self::L + ($i % 3) * ($w + 6), 42 + intdiv($i, 3) * 76, $w, 70, $k['name'], [['Realizado', self::BLUE, array_values($k['series']), 'bar']], $k['eval']['target'], $k['unit'] === '%' ? 'qtd' : $k['unit']);
            }
        }
    }

    private function times(): void
    {
        $y = $this->page('4. Tempos e prazos por hierarquia');
        $rows = [];
        foreach ($this->d['byPolicy'] as $r) {
            $rows[] = [$r['name'], (string) $r['total'], Kpi::fmt($r['ack_slo'], '%'), Kpi::fmt($r['res_slo'], '%'), Kpi::fmt($r['mtta'], 'min'), Kpi::fmt($r['mttr'], 'min'), Kpi::fmt($r['ack_delay'], 'min'), Kpi::fmt($r['res_delay'], 'min')];
        }
        $y = $this->table($y, [['Hierarquia', 56, 'L'], ['Casos', 12, 'R'], ['ACK prazo', 18, 'R'], ['Res. prazo', 18, 'R'], ['MTTA', 19, 'R'], ['MTTR', 19, 'R'], ['Atraso ACK', 20, 'R'], ['Atraso res.', 20, 'R']], $rows, 'Nenhum escalonamento no mês.');
        if (!$this->d['byPolicy']) {
            return;
        }
        foreach ([['mtta', 'MTTA por hierarquia', [99, 102, 241]], ['mttr', 'MTTR por hierarquia', [14, 165, 233]], ['ack_slo', 'ACK no prazo por hierarquia', [59, 130, 246]]] as [$code, $title, $color]) {
            if ($y > 130) {
                $this->p->AddPage();
                $y = 30;
            }
            $y = $this->h2($y + 2, $title);
            $max = max(1.0, ...array_map(fn ($r) => (float) ($r[$code] ?? 0), $this->d['byPolicy']));
            foreach (array_slice($this->d['byPolicy'], 0, 8) as $r) {
                $val = (float) ($r[$code] ?? 0);
                $this->txt(self::L, $y + 0.3, 72, $r['name'], 8);
                $this->p->SetFillColor(...self::LIGHT);
                $this->p->Rect(self::L + 76, $y, 164, 4.6, 'F');
                $this->p->SetFillColor(...$color);
                $this->p->Rect(self::L + 76, $y, max(0.4, 164 * $val / ($code === 'ack_slo' ? 100 : $max)), 4.6, 'F');
                $this->txt(self::L + self::W - 26, $y + 0.3, 26, Kpi::fmt($r[$code] === null ? null : $val, $code === 'ack_slo' ? '%' : 'min'), 8, true, self::NAVY, 'R');
                $y += 6.6;
            }
        }
    }

    private function deviations(): void
    {
        $y = $this->page('5. Desvios dos KPIs e tratativas');
        $off = array_values(array_filter($this->d['board'], fn ($k) => in_array($k['eval']['status'], ['bad', 'warn'], true)));
        if (!$off) {
            $this->para(self::L, $y, self::W, 'Todos os KPIs com meta e dado estão dentro da meta no mês.', 9);
            return;
        }
        foreach ($off as $k) {
            if ($y + ($k['actions'] ? 14 + 9 * count($k['actions']) : 18) > 196) {
                $this->p->AddPage();
                $y = 30;
            }
            $e = $k['eval'];
            $col = $this->status($e['status']);
            $this->p->SetFillColor(...$col);
            $this->p->Rect(self::L, $y, 1.4, 10, 'F');
            $this->txt(self::L + 4, $y + 0.4, self::W - 66, $k['name'], 9.4, true);
            $this->txt(self::L + self::W - 56, $y + 0.4, 56, Kpi::STATUS[$e['status']][0], 8.6, true, $col, 'R');
            $this->txt(self::L + 4, $y + 5.4, self::W - 4, 'Realizado ' . Kpi::fmt($e['value'], $k['unit']) . ' · meta ' . Kpi::fmt($e['target'], $k['unit']) . ' · desvio ' . Kpi::fmt($e['dev'], $k['unit'], true)
                . ($e['devPct'] === null ? '' : ' (' . Kpi::pctLabel($e['devPct']) . ')'), 8.2, false, self::MUTED);
            $y += 12;
            if (!$k['actions']) {
                $this->txt(self::L + 4, $y, self::W - 4, 'Sem tratativa registrada: informar causa, plano de ação, responsável e prazo.', 8, true, self::RED);
                $y += 7;
                continue;
            }
            foreach ($k['actions'] as $a) {
                if ($y > 185) {
                    $this->p->AddPage();
                    $y = 30;
                }
                $y = $this->para(self::L + 4, $y, self::W - 4, 'Causa: ' . $a['cause'], 8.2);
                $y = $this->para(self::L + 4, $y + 0.5, self::W - 4, 'Plano: ' . $a['plan'] . ' | Responsável: ' . Ui::userName((int) $a['users_id']) . ' | Prazo: ' . Ui::date($a['due_date']) . ' | ' . ($a['status'] === 'done' ? 'Concluída' : 'Em aberto'), 8.2, self::MUTED) + 2;
            }
            $y += 2;
        }
    }

    private function cases(): void
    {
        $y = $this->page('6. Todos os desvios de prazo do mês (' . count($this->d['cases']) . ')');
        $rows = [];
        foreach (array_slice($this->d['cases'], 0, 200) as $c) {
            $rows[] = [$c['trace'], $c['title'], $c['policy'], $c['kind'], Ui::dur($c['limit']), Ui::dur($c['spent']), ['+' . Ui::dur($c['over']), self::RED], $c['pct'] . '%'];
        }
        $y = $this->table($y, [['Rastreio', 30, 'L'], ['Caso', 44, 'L'], ['Hierarquia', 29, 'L'], ['Prazo', 17, 'L'], ['Limite', 14, 'R'], ['Levou', 17, 'R'], ['Atraso', 18, 'R'], ['Acima', 13, 'R']], $rows, 'Nenhum prazo estourado no mês.');
        if (count($this->d['cases']) > 200) {
            $this->txt(self::L, $y, self::W, 'Mostrando os 200 maiores atrasos; a lista completa está na tela KPIs.', 7.6, false, self::MUTED);
        }
    }

    private function method(): void
    {
        $y = $this->page('7. Como os indicadores são medidos');
        $rows = [];
        foreach ($this->d['board'] as $k) {
            if ($y > 180) {
                $this->p->AddPage();
                $y = 30;
            }
            $this->txt(self::L, $y, 82, $k['name'], 8.4, true);
            $y = max($y + 5.2, $this->para(self::L + 84, $y, self::W - 84, $k['description'] !== '' && $k['description'] !== null ? $k['description'] : 'Valor lançado manualmente por mês.', 8, self::MUTED) + 1.4);
        }
        $this->para(self::L, $y + 3, self::W, 'Desvio = realizado - meta (em pontos percentuais para indicadores em %). Situação: dentro da meta; atenção quando o desvio desfavorável não passa da margem definida; fora da meta acima disso. Os meses são contados pela data de abertura do escalonamento; o mês corrente é parcial.', 8.2, self::MUTED);
    }
}
