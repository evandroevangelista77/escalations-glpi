<?php

/** Baixa o relatório executivo de KPIs do escalonamento em PDF (logotipo opcional em todas as páginas). */

use GlpiPlugin\Escalations\Kpi;
use GlpiPlugin\Escalations\KpiReport;
use GlpiPlugin\Escalations\Menu;

Menu::guard(false, false, 'slo');

$month = Kpi::period((string) ($_GET['mes'] ?? ''));
$policy = (int) ($_GET['policy'] ?? 0);
$pdf = KpiReport::pdf(KpiReport::data($month, $policy), getUserName((int) Session::getLoginUserID()));
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="KPIs-Escalations-' . $month . '-v' . PLUGIN_ESCALATIONS_VERSION . '.pdf"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: private, no-store');
echo $pdf;
