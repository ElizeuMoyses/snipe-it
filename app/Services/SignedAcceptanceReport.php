<?php

namespace App\Services;

use App\Models\CheckoutAcceptance;
use App\Models\Company;
use Illuminate\Support\Facades\Storage;
use TCPDF;

/** Read-only export for authorized IT reports, including former employees and retired assets. */
class SignedAcceptanceReport
{
    public function find(int $id): CheckoutAcceptance
    {
        $record = CheckoutAcceptance::completed()
            ->where('signature_filename', '<>', '')
            ->with([
                'assignedTo' => fn ($query) => $query->withTrashed(),
                'checkoutable' => fn ($query) => $query->withTrashed(),
            ])->findOrFail($id);

        if (! Company::isCurrentUserAuthorized()) {
            $company = auth()->user()->company_id;
            abort_unless($record->assignedTo && $record->checkoutable
                && $record->assignedTo->company_id == $company
                && $record->checkoutable->company_id == $company, 403);
        }

        return $record;
    }

    /** @return array{0:string,1:string} File name and exact contents. Never replace a missing original. */
    public function pdf(int $id): array
    {
        $record = $this->find($id);
        $name = $record->signature_filename;
        $this->validateName($name);
        $receipt = 'private_uploads/eula-receipts/'.basename($name, '.png').'.pdf';

        if ($record->stored_eula_file) {
            $this->validateName($record->stored_eula_file);
            $path = 'private_uploads/eula-pdfs/'.$record->stored_eula_file;
        } elseif (preg_match('/^signature_\d+_[a-f0-9-]{36}\.png$/iD', $name) || Storage::exists($receipt)) {
            $path = $receipt;
        } else {
            // Older checkouts stored the text and signature separately, without a frozen PDF.
            return ["termo-reconstituido-{$id}.pdf", $this->legacyCopy($record)];
        }

        $pdf = Storage::get($path);
        abort_unless(is_string($pdf) && str_starts_with($pdf, '%PDF-') && str_ends_with(rtrim($pdf), '%%EOF'),
            409, 'PDF original indisponível. Verifique a cópia de segurança.');

        return ["termo-assinado-{$id}.pdf", $pdf];
    }

    private function validateName(string $name): void
    {
        abort_unless(preg_match('/^[a-z0-9_-][a-z0-9_.-]*$/iD', $name), 409);
    }

    private function legacyCopy(CheckoutAcceptance $signature): string
    {
        $png = Storage::get('private_uploads/signatures/'.$signature->signature_filename);
        $size = $png ? @getimagesizefromstring($png) : false;
        abort_unless($size && in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)
            && $size[0] <= 4096 && $size[1] <= 4096 && @imagecreatefromstring($png)
            && filled($signature->stored_eula), 409, 'Texto ou assinatura indisponível. Verifique a cópia de segurança.');

        $parser = new \Parsedown();
        $parser->setSafeMode(true);
        $eulaText = preg_replace('/<img\b[^>]*>/i', '', $parser->text($signature->stored_eula));
        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetTitle('Cópia reconstituída do aceite #'.$signature->id);
        $pdf->SetMargins(15, 20, 15);
        $pdf->SetAutoPageBreak(true, 18);
        $pdf->AddPage();
        $pdf->SetFont('dejavusans', '', 9);
        $pdf->MultiCell(0, 0, "Cópia reconstituída do aceite #{$signature->id} com texto e assinatura arquivados.\n"
            ."Dados cadastrais consultados na emissão desta cópia. Titular #{$signature->assigned_to_id}, item #{$signature->checkoutable_id}.");
        $pdf->writeHTML(view('reports.pdf.eula-signature', compact('signature', 'eulaText'))->render());
        $height = min(35, 90 * $size[1] / $size[0]);
        if ($pdf->GetY() + $height + 14 > $pdf->getPageHeight() - $pdf->getBreakMargin()) {
            $pdf->AddPage();
        }
        $pdf->Ln(4);
        $pdf->Cell(0, 7, 'Assinatura arquivada', 0, 1, 'C');
        $pdf->Image('@'.$png, 60, $pdf->GetY(), 90, $height, '', '', '', false, 300, '', false, false, 0, true);

        return $pdf->Output('', 'S');
    }
}
