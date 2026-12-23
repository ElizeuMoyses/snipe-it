<?php

namespace App\Services;

use App\Models\AssetReturnReceipt;
use DateTimeInterface;
use TCPDF;

class AssetReturnPdf
{
    private const MARGIN = 18;
    private const WIDTH = 174;
    private const PAGE_BOTTOM = 277;
    private const COLUMN_GAP = 8;

    private const NAVY = [17, 39, 66];
    private const BLUE = [25, 83, 148];
    private const MUTED = [73, 93, 118];
    private const LINE = [211, 223, 236];
    private const PALE = [237, 244, 252];
    private const WHITE = [255, 255, 255];

    public function render(AssetReturnReceipt $receipt): string
    {
        $snapshot = $receipt->snapshot;
        $title = $receipt->physically_received
            ? "Termo de Devolução e\nDesvinculação de Ativo"
            : "Comprovante de\nDesvinculação de Ativo";
        $protocol = $receipt->protocol;

        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(self::MARGIN, 18, self::MARGIN);
        $pdf->SetAutoPageBreak(true, 297 - self::PAGE_BOTTOM);
        $pdf->setCellPaddings(0, 0, 0, 0);
        $pdf->setCellHeightRatio(1.25);
        $pdf->SetTitle(str_replace("\n", ' ', $title));
        $pdf->setDocCreationTimestamp($receipt->created_at->getTimestamp());
        $pdf->setDocModificationTimestamp($receipt->created_at->getTimestamp());

        $pdf->AddPage();
        $this->drawHeader($pdf, $title, $protocol);
        $this->drawStatement($pdf, $receipt->physically_received);

        $this->drawSection($pdf, $protocol, 'Registro do encerramento', [
            [
                'Data efetiva' => ($snapshot['date_only'] ?? false)
                    ? $receipt->effective_at->format('d/m/Y')
                    : $this->formatDate($receipt->effective_at),
                'Data de emissão' => $this->formatDate($receipt->created_at),
            ],
            [
                'Baixa registrada por' => $snapshot['operator'] ?? null,
                'Motivo da baixa' => $snapshot['reason_label'] ?? null,
            ],
        ]);
        $this->drawSection($pdf, $protocol, 'Pessoa e empresa', [
            [
                'Colaborador' => $snapshot['employee'] ?? null,
                'Matrícula' => $snapshot['employee_number'] ?? null,
            ],
            [
                'Empresa' => $snapshot['company'] ?? null,
                'Sistema de origem' => $snapshot['site_name'] ?? null,
            ],
        ]);
        $this->drawSection($pdf, $protocol, 'Identificação do ativo', [
            [
                'Ativo' => $snapshot['asset_name'] ?? null,
                'Patrimônio' => $snapshot['asset_tag'] ?? null,
            ],
            [
                'Modelo' => $snapshot['model'] ?? null,
                'Fabricante' => $snapshot['manufacturer'] ?? null,
                'Número de série' => $snapshot['serial'] ?? null,
            ],
        ]);

        $this->drawVerification($pdf, $protocol, $snapshot['verification_url']);
        $this->drawFooters($pdf, $protocol);

        return $pdf->Output('', 'S');
    }

    private function drawHeader(TCPDF $pdf, string $title, string $protocol): void
    {
        $pdf->SetFillColorArray(self::NAVY);
        $pdf->Rect(0, 0, $pdf->getPageWidth(), 64, 'F');
        $pdf->SetFillColorArray([83, 155, 226]);
        $pdf->Rect(0, 0, $pdf->getPageWidth(), 2, 'F');

        $pdf->SetXY(self::MARGIN, 12);
        $this->font($pdf, 8.5, 'B', [181, 210, 242]);
        $pdf->Cell(self::WIDTH, 5, 'GESTÃO DE ATIVOS DE TI');

        $pdf->SetXY(self::MARGIN, 20);
        $this->font($pdf, 22, 'B', self::WHITE);
        $pdf->MultiCell(self::WIDTH, 0, $title, 0, 'L');

        $pdf->SetXY(self::MARGIN, 46);
        $this->font($pdf, 8, 'B', [181, 210, 242]);
        $pdf->Cell(25, 6, 'PROTOCOLO');
        $this->font($pdf, 11, 'B', self::WHITE);
        $pdf->Cell(self::WIDTH - 25, 6, $protocol);
        $pdf->SetY(72);
    }

    private function drawStatement(TCPDF $pdf, bool $received): void
    {
        $this->font($pdf, 12, 'B', self::BLUE);
        $pdf->MultiCell(self::WIDTH, 0, $received
            ? 'Recebimento físico do ativo confirmado'
            : 'Recebimento físico do ativo não confirmado', 0, 'L');
        $pdf->Ln(2);

        $this->font($pdf, 10, '', self::NAVY);
        $pdf->MultiCell(self::WIDTH, 0,
            'O vínculo de responsabilidade entre o colaborador e o ativo identificados abaixo foi encerrado no sistema. Este registro não constitui quitação.',
            0, 'L');
        $pdf->Ln(6);
    }

    private function drawSection(TCPDF $pdf, string $protocol, string $title, array $rows): void
    {
        $layout = [];
        $this->font($pdf, 10, '', self::NAVY);
        foreach ($rows as $row) {
            $width = (self::WIDTH - (count($row) - 1) * self::COLUMN_GAP) / count($row);
            $values = array_map(fn ($value) => $this->displayValue($value), $row);
            $valueHeight = max(array_map(fn ($value) => $pdf->getStringHeight($width, $value), $values));
            $layout[] = ['width' => $width, 'height' => 6 + $valueHeight, 'values' => $values];
        }

        $this->keepOnPage($pdf, $protocol, 13 + array_sum(array_column($layout, 'height')));
        $this->font($pdf, 11, 'B', self::BLUE);
        $pdf->Cell(self::WIDTH, 5, $title, 0, 1);
        $pdf->SetDrawColorArray(self::LINE);
        $pdf->Line(self::MARGIN, $pdf->GetY() + 1, self::MARGIN + self::WIDTH, $pdf->GetY() + 1);
        $pdf->Ln(3);

        foreach ($layout as $row) {
            $y = $pdf->GetY();
            $x = self::MARGIN;
            foreach ($row['values'] as $label => $value) {
                $pdf->SetXY($x, $y);
                $this->font($pdf, 8, 'B', self::MUTED);
                $pdf->Cell($row['width'], 4, $label);
                $pdf->SetXY($x, $y + 4);
                $this->font($pdf, 10, '', self::NAVY);
                $pdf->MultiCell($row['width'], 0, $value, 0, 'L');
                $x += $row['width'] + self::COLUMN_GAP;
            }
            $pdf->SetY($y + $row['height']);
        }

        $pdf->Ln(5);
    }

    private function drawVerification(TCPDF $pdf, string $protocol, string $url): void
    {
        $this->keepOnPage($pdf, $protocol, 40);
        $y = $pdf->GetY();
        $pdf->SetFillColorArray(self::PALE);
        $pdf->RoundedRect(self::MARGIN, $y, self::WIDTH, 40, 2, '1111', 'F');

        $pdf->write2DBarcode($url, 'QRCODE,M', self::MARGIN + 5, $y + 5, 30, 30, [
            'padding' => 'auto',
            'bgcolor' => self::WHITE,
        ]);

        $pdf->SetXY(self::MARGIN + 43, $y + 10);
        $this->font($pdf, 11, 'B', self::BLUE);
        $pdf->Cell(self::WIDTH - 48, 5, 'Conferência do documento');

        $pdf->SetXY(self::MARGIN + 43, $y + 19);
        $this->font($pdf, 9.5, '', self::NAVY);
        $pdf->MultiCell(self::WIDTH - 48, 0, 'Escaneie o QR Code ou clique neste quadro para abrir a página de conferência.', 0, 'L');
        $pdf->Link(self::MARGIN, $y, self::WIDTH, 40, $url);
    }

    private function keepOnPage(TCPDF $pdf, string $protocol, float $height): void
    {
        if ($pdf->GetY() + $height <= self::PAGE_BOTTOM) {
            return;
        }

        $pdf->AddPage();
        $pdf->SetFillColorArray(self::BLUE);
        $pdf->Rect(0, 0, $pdf->getPageWidth(), 2, 'F');
        $this->font($pdf, 9, 'B', self::BLUE);
        $pdf->Cell(self::WIDTH - 61, 6, 'Desvinculação de ativo');
        $pdf->Cell(61, 6, $protocol, 0, 1, 'R');
        $pdf->Ln(5);
    }

    private function drawFooters(TCPDF $pdf, string $protocol): void
    {
        $pages = $pdf->getNumPages();
        for ($page = 1; $page <= $pages; $page++) {
            $pdf->setPage($page);
            $pdf->SetAutoPageBreak(false);
            $pdf->SetDrawColorArray(self::LINE);
            $pdf->Line(self::MARGIN, 282, self::MARGIN + self::WIDTH, 282);
            $pdf->SetXY(self::MARGIN, 284);
            $this->font($pdf, 8, '', self::MUTED);
            $pdf->Cell(self::WIDTH - 35, 5, $protocol);
            $pdf->Cell(35, 5, "$page / $pages", 0, 0, 'R');
        }
    }

    private function font(TCPDF $pdf, float $size, string $style, array $color): void
    {
        $pdf->SetFont('dejavusans', $style, $size);
        $pdf->SetTextColorArray($color);
    }

    private function displayValue(string|int|null $value): string
    {
        $value = trim((string) $value);

        return $value === '' ? '—' : $value;
    }

    private function formatDate(DateTimeInterface $date): string
    {
        return $date->format('d/m/Y H:i') . ' (UTC' . $date->format('P') . ')';
    }
}
