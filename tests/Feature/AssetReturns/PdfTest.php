<?php

namespace Tests\Feature\AssetReturns;

use App\Models\AssetReturnReceipt;
use App\Services\AssetReturnPdf;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PdfTest extends TestCase
{
    private const VERIFY_URL = 'https://ativos.example.test/conferencia/abc123';

    #[DataProvider('receiptVariants')]
    public function test_receipt_displays_the_recorded_outcome_and_snapshot(bool $received, string $title, string $status): void
    {
        $pdf = (new AssetReturnPdf())->render($this->receipt($received));

        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString("\xFE\xFF" . $this->pdfText($title), $pdf);
        $this->assertStringContainsString('/URI (' . self::VERIFY_URL . ')', $pdf);
        $this->assertStringNotContainsString('/AcroForm', $pdf);

        $pages = $this->pageContents($pdf);
        $this->assertCount(1, $pages);
        $expectedText = [
            $status,
            'TD-2026-ABCDEF123456',
            'Este registro não constitui quitação.',
            'Baixa registrada por',
            '22/12/2026 14:30',
            '23/12/2026 09:45',
            'Ana Exemplo',
            'João Exemplo',
            '000104',
            'Empresa Exemplo Ltda.',
            'Gestão Corporativa de Ativos',
            'TI-000023',
            'Notebook administrativo',
            'Latitude Exemplo 14',
            'Fabricante Exemplo',
            'ABC1DEF2GHI',
            'Devolução do equipamento',
        ];
        foreach ($expectedText as $value) {
            $this->assertStringContainsString($this->pdfText($value), $pages[0]);
        }
    }

    public function test_long_snapshot_fields_continue_without_truncating_values(): void
    {
        $receipt = $this->receipt(false, [
            'operator' => str_repeat('Atendimento da equipe de TI ', 13) . ' FIM-REGISTRO',
            'employee' => str_repeat('Nome completo do colaborador ', 16) . ' FIM-NOME',
            'company' => str_repeat('Razão social da empresa ', 11) . ' FIM-EMPRESA',
            'asset_name' => str_repeat('Descrição detalhada do ativo ', 11) . ' FIM-ATIVO',
            'serial' => str_repeat('X', 235) . ' FIM-SERIE',
        ]);

        $pdf = (new AssetReturnPdf())->render($receipt);
        $pages = $this->pageContents($pdf);

        $this->assertCount(2, $pages);
        $this->assertStringContainsString($this->pdfText('1 / 2'), $pages[0]);
        $this->assertStringContainsString($this->pdfText('2 / 2'), $pages[1]);
        foreach (['FIM-REGISTRO', 'FIM-NOME', 'FIM-EMPRESA', 'FIM-ATIVO', 'FIM-SERIE'] as $value) {
            $this->assertStringContainsString($this->pdfText($value), implode('', $pages));
        }
        $this->assertStringContainsString('/URI (' . self::VERIFY_URL . ')', $pdf);
    }

    public static function receiptVariants(): array
    {
        return [
            'received' => [true, 'Termo de Devolução e Desvinculação de Ativo', 'Recebimento físico do ativo confirmado'],
            'unconfirmed' => [false, 'Comprovante de Desvinculação de Ativo', 'Recebimento físico do ativo não confirmado'],
        ];
    }

    private function receipt(bool $received, array $overrides = []): AssetReturnReceipt
    {
        $receipt = new AssetReturnReceipt();
        $receipt->setRawAttributes([
            'protocol' => 'TD-2026-ABCDEF123456',
            'effective_at' => Carbon::parse('2026-12-22 14:30:00', 'America/Sao_Paulo'),
            'created_at' => Carbon::parse('2026-12-23 09:45:00', 'America/Sao_Paulo'),
            'reason' => 'return',
            'physically_received' => $received,
            'snapshot' => json_encode($overrides + [
                'site_name' => 'Gestão Corporativa de Ativos',
                'company' => 'Empresa Exemplo Ltda.',
                'employee' => 'João Exemplo',
                'employee_number' => '000104',
                'asset_tag' => 'TI-000023',
                'asset_name' => 'Notebook administrativo',
                'model' => 'Latitude Exemplo 14',
                'manufacturer' => 'Fabricante Exemplo',
                'serial' => 'ABC1DEF2GHI',
                'operator' => 'Ana Exemplo',
                'verification_url' => self::VERIFY_URL,
                'reason_label' => 'Devolução do equipamento',
            ], JSON_THROW_ON_ERROR),
        ]);

        return $receipt;
    }

    private function pdfText(string $text): string
    {
        return mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
    }

    private function pageContents(string $pdf): array
    {
        preg_match_all('~/Contents\s+(\d+) 0 R~', $pdf, $pages);

        return array_map(function (string $object) use ($pdf): string {
            $this->assertSame(1, preg_match(
                "~\n{$object} 0 obj\s+([^\r\n]*?)stream\r?\n(.*?)\r?\nendstream~s",
                $pdf,
                $stream,
            ));

            return str_contains($stream[1], '/FlateDecode') ? gzuncompress($stream[2]) : $stream[2];
        }, $pages[1]);
    }
}
