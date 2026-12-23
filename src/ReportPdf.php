<?php

namespace GlpiPlugin\Escalations;

/**
 * TCPDF do relatório executivo: faixa azul-marinho no topo de TODAS as páginas (exceto a capa, que tem o próprio desenho)
 * com o logotipo (opcional, em public/img/logo.png), e rodapé com título, confidencialidade e "Página x de y".
 */
class ReportPdf extends \TCPDF
{
    public const NAVY = [15, 23, 42];

    public ?string $logoData = null;
    public float $logoRatio = 1.55;
    public string $footerText = '';
    public string $headerRight = '';
    public bool $cover = false;

    public function Header()
    {
        if ($this->PageNo() === 1) { // a capa (página 1) tem o próprio desenho
            return;
        }
        $this->SetFillColor(...self::NAVY);
        $pw = $this->getPageWidth();
        $this->Rect(0, 0, $pw, 20, 'F');
        $this->SetFillColor(37, 99, 235); // filete azul sob a faixa
        $this->Rect(0, 20, $pw, 0.9, 'F');
        if ($this->logoData !== null) {
            $h = 16;
            $this->Image('@' . $this->logoData, 12, 2, $h * $this->logoRatio, $h, 'PNG', '', '', false, 300);
        }
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('helvetica', 'B', 11);
        $this->SetXY(40, 5.5);
        $this->Cell(90, 5, 'ESCALATIONS', 0, 0, 'L');
        $this->SetFont('helvetica', '', 7.5);
        $this->SetTextColor(148, 163, 184);
        $this->SetXY(40, 11);
        $this->Cell(90, 4, 'Operações · Escalations', 0, 0, 'L');
        $this->SetFont('helvetica', '', 8);
        $this->SetTextColor(203, 213, 225);
        $this->SetXY($pw - 100, 8);
        $this->Cell(88, 4, $this->headerRight, 0, 0, 'R');
    }

    public function Footer()
    {
        if ($this->PageNo() === 1) { // a capa (página 1) tem o próprio desenho
            return;
        }
        $this->SetDrawColor(203, 213, 225);
        $this->SetLineWidth(0.2);
        $pw = $this->getPageWidth();
        $line = $this->getPageHeight() - 12;
        $this->Line(14, $line, $pw - 14, $line);
        $this->SetY(-10.5);
        $this->SetFont('helvetica', '', 7.5);
        $this->SetTextColor(100, 116, 139);
        $this->SetX(14);
        $this->Cell($pw - 70, 4, $this->footerText, 0, 0, 'L');
        $this->Cell(42, 4, 'Página ' . $this->getAliasNumPage() . ' de ' . $this->getAliasNbPages(), 0, 0, 'R');
    }
}
