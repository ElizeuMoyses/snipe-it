<?php

namespace Tests\Feature\CheckoutAcceptances;

use App\Models\CheckoutAcceptance;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class SignedAcceptanceReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->actingAs(User::factory()->superuser()->create());
    }

    private function legacy(): CheckoutAcceptance
    {
        $name = 'signature_'.Str::random(16).'.png';
        $image = imagecreatetruecolor(100, 40);
        imagefill($image, 1, 1, 0xffffff);
        imageline($image, 10, 10, 90, 23, 0);
        ob_start();
        imagepng($image);
        Storage::put('private_uploads/signatures/'.$name, ob_get_clean());

        return CheckoutAcceptance::factory()->accepted()->create([
            'signature_filename' => $name,
            'stored_eula' => 'Termo preservado',
        ]);
    }

    public function test_original_is_identical_for_it_after_offboarding_and_asset_deletion(): void
    {
        $record = $this->legacy();
        $record->update(['signature_filename' => 'signature_'.$record->id.'_'.Str::uuid().'.png']);
        $original = "%PDF-1.7\nOriginal arquivado\n%%EOF\n";
        $path = 'private_uploads/eula-receipts/'.basename($record->signature_filename, '.png').'.pdf';
        Storage::put($path, $original);
        $record->assignedTo->delete();
        $record->checkoutable->delete();
        $url = route('reports.eula-signatures.pdf', $record->id);
        $this->get($url)->assertOk()->assertContent($original);
        $this->get(route('reports.eula-signatures.detail', $record->id))->assertOk()
            ->assertViewHas('signature', fn ($s) => $s->assignedTo->trashed() && $s->checkoutable->trashed());

        Storage::delete($path);
        $this->get($url)->assertStatus(409);
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
    }

    public function test_legacy_and_authenticated_copies_are_distinguishable_and_batch_preserves_originals(): void
    {
        $legacy = $this->legacy();
        $legacy->assignedTo->delete();
        $legacy->checkoutable->delete();
        $portal = $this->legacy();
        $portal->update(['stored_eula_file' => 'accepted-eula-test.pdf']);
        $original = "%PDF-1.7\nOriginal do portal\n%%EOF\n";
        Storage::put('private_uploads/eula-pdfs/accepted-eula-test.pdf', $original);
        $response = $this->get(route('reports.eula-signatures.pdf', $legacy->id))
            ->assertOk()->assertDownload("termo-reconstituido-{$legacy->id}.pdf");
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->get(route('reports.eula-signatures.pdf', $portal->id))->assertOk()->assertContent($original);

        $batch = $this->post(route('reports.eula-signatures.export-batch'), ['ids' => [$legacy->id, $portal->id]])
            ->assertOk()->assertDownload('termos-assinados.zip');
        $path = $batch->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path));
        try {
            $this->assertSame(2, $zip->numFiles);
            $this->assertSame($original, $zip->getFromName("termo-assinado-{$portal->id}.pdf"));
            $this->assertStringStartsWith('%PDF-', $zip->getFromName("termo-reconstituido-{$legacy->id}.pdf"));
        } finally {
            $zip->close();
            unlink($path);
        }

        Storage::delete('private_uploads/signatures/'.$legacy->signature_filename);
        $this->post(route('reports.eula-signatures.export-batch'), ['ids' => [$portal->id, $legacy->id]])
            ->assertStatus(409);
        $this->assertSame($original, Storage::get('private_uploads/eula-pdfs/accepted-eula-test.pdf'));
    }

    public function test_full_export_is_not_limited_to_one_selection_and_preserves_every_original(): void
    {
        $term = $this->legacy();
        $expected = [];
        for ($i = 0; $i < 101; $i++) {
            $copy = $term->replicate();
            $copy->signature_filename = "siglog-{$i}.png";
            $copy->stored_eula_file = "accepted-eula-{$i}.pdf";
            $copy->save();
            $bytes = "%PDF-1.7\nArquivo de teste {$i}\n%%EOF\n";
            Storage::put('private_uploads/eula-pdfs/'.$copy->stored_eula_file, $bytes);
            $expected[$copy->id] = $bytes;
        }

        $this->post(route('reports.eula-signatures.export-batch'), ['ids' => array_keys($expected)])
            ->assertSessionHasErrors('ids');
        $response = $this->get(route('reports.eula-signatures.export'))->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path));
        try {
            foreach ($expected as $id => $bytes) {
                $this->assertSame($bytes, $zip->getFromName("termo-assinado-{$id}.pdf"));
            }
            $this->assertSame(102, $zip->numFiles);
        } finally {
            $zip->close();
            unlink($path);
        }
    }
}
