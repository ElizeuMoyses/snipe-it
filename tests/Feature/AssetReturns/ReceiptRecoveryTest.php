<?php

namespace Tests\Feature\AssetReturns;

use App\Models\Asset;
use App\Models\AssetReturnReceipt;
use App\Models\User;
use App\Services\AssetReturnPdf;
use App\Services\AssetReturnService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReceiptRecoveryTest extends TestCase
{
    private const ORIGINAL = "%PDF-1.4\n% original\n%%EOF\n";

    private const DIFFERENT = "%PDF-1.4\n% different\n%%EOF\n";

    public static function unavailableDocuments(): array
    {
        return [
            'missing' => [null],
            'valid PDF with a different hash' => [base64_encode(self::DIFFERENT)],
            'invalid Base64' => ['!'],
        ];
    }

    #[DataProvider('unavailableDocuments')]
    public function test_issued_receipt_requires_the_exact_original_from_backup(?string $replacement): void
    {
        $employee = User::factory()->create();
        $operator = User::factory()->viewAssets()->checkinAssets()->create();
        $asset = Asset::factory()->assignedToUser($employee)->create()->fresh();
        $this->mock(AssetReturnPdf::class)->shouldReceive('render')->once()->andReturn(self::ORIGINAL);
        $this->actingAs($operator)
            ->post(route('hardware.checkin.store', $asset), [
                'redirect_option' => 'item',
                'assignment_version' => app(AssetReturnService::class)->version($asset),
            ])
            ->assertSessionHas('success');

        $receipt = AssetReturnReceipt::sole();
        $metadata = $receipt->getRawOriginal();
        $documents = DB::table('asset_return_documents')->where('receipt_id', $receipt->id);
        $list = route('hardware.return-receipts.index', $asset);
        $download = route('asset-returns.download', $receipt);
        $verify = route('asset-returns.verify', $receipt->verification_token);
        $retry = route('asset-returns.retry', $receipt);
        $this->get($download)->assertOk()->assertContent(self::ORIGINAL);

        if ($replacement === null) {
            $documents->delete();
        } else {
            $documents->update(['pdf_base64' => $replacement]);
        }

        $this->get($download)->assertNotFound();
        $this->get($verify)->assertOk()
            ->assertSee($receipt->protocol)
            ->assertSee(trans('asset_returns.status.unavailable'))
            ->assertDontSee($receipt->pdf_sha256);
        $this->get($list)->assertOk()
            ->assertSee(trans('asset_returns.status.unavailable'))
            ->assertSee(trans('asset_returns.backup_required'))
            ->assertDontSee($download)
            ->assertDontSee($retry);

        $this->actingAs($employee)->get(route('account.return-receipts.index'))->assertOk()
            ->assertSee(trans('asset_returns.status.unavailable'))
            ->assertDontSee(route('account.return-receipts.download', $receipt));
        $this->get(route('account.return-receipts.download', $receipt))->assertNotFound();

        $this->actingAs($operator)->from($list)->post($retry)->assertRedirect($list)
            ->assertSessionHas('error', trans('asset_returns.backup_required'))
            ->assertSessionMissing('success');
        $this->get($download)->assertNotFound();

        $wrong = UploadedFile::fake()->createWithContent('different.pdf', self::DIFFERENT);
        $original = UploadedFile::fake()->createWithContent('original.pdf', self::ORIGINAL);
        $this->artisan('snipeit:restore-asset-return-receipt', [
            'protocol' => $receipt->protocol, 'pdf' => $wrong->getPathname(),
        ])->assertExitCode(1);
        $this->assertSame($replacement, $documents->value('pdf_base64'));
        $this->assertSame($metadata, $receipt->refresh()->getRawOriginal());

        $this->artisan('snipeit:restore-asset-return-receipt', [
            'protocol' => $receipt->protocol, 'pdf' => $original->getPathname(),
        ])->assertExitCode(0);
        $this->assertSame($metadata, $receipt->refresh()->getRawOriginal());
        $this->assertDatabaseCount('asset_return_documents', 1);
        $this->get($download)->assertOk()->assertContent(self::ORIGINAL);
        $this->get($verify)->assertOk()
            ->assertSee(trans('asset_returns.status.ready'))
            ->assertSee($receipt->pdf_sha256);
        $this->from($list)->post($retry)->assertRedirect($list)
            ->assertSessionHas('success', trans('asset_returns.generated'));
        $this->get($download)->assertOk()->assertContent(self::ORIGINAL);
    }
}
