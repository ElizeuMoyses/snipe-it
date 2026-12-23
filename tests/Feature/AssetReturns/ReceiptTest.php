<?php

namespace Tests\Feature\AssetReturns;

use App\Models\Asset;
use App\Models\AssetReturnReceipt;
use App\Models\User;
use App\Services\AssetReturnPdf;
use App\Services\AssetReturnService;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class ReceiptTest extends TestCase
{
    public function test_document_retains_original_actor_and_content_after_changes_and_repeat_requests(): void
    {
        $employee = User::factory()->create(['employee_num' => '00057']);
        $actor = User::factory()->viewAssets()->checkinAssets()->create();
        $asset = Asset::factory()->assignedToUser($employee)->create()->fresh();
        $service = app(AssetReturnService::class);
        $before = clone $asset;

        $this->actingAs($actor)->post(route('hardware.checkin.store', $asset), [
            'return_reason' => 'return',
            'physically_received' => 1,
            'assignment_version' => $service->version($asset),
            'redirect_option' => 'item',
        ])->assertSessionHasNoErrors()->assertSessionHas('asset_return_id', $asset->id);
        $this->get(route('hardware.show', $asset))->assertOk()
            ->assertSee(route('hardware.return-receipts.index', $asset));

        $receipt = AssetReturnReceipt::sole();
        $this->assertSame('ready', $receipt->status);
        $this->assertSame('00057', $receipt->snapshot['employee_number']);
        $this->assertSame($actor->full_name, $receipt->snapshot['operator']);
        $this->assertSame($actor->id, $receipt->created_by);
        $this->assertTrue($receipt->physically_received);
        $this->assertSame($asset->asset_tag, $receipt->snapshot['asset_tag']);
        $this->assertSame(route('asset-returns.verify', $receipt->verification_token), $receipt->snapshot['verification_url']);
        $bytes = $service->bytes($receipt);
        $this->assertStringStartsWith('%PDF-', $bytes);

        $this->assertTrue($asset->refresh()->checkOut(User::factory()->create(), $actor));
        $employee->update(['first_name' => 'Novo nome']);
        $this->assertTrue($service->generate($receipt));
        $this->assertTrue($service->record($before, null, 'other')->is($receipt));
        $this->assertSame($bytes, $service->bytes($receipt->refresh()));
        $this->assertSame($actor->id, $receipt->created_by);
        $this->assertDatabaseCount('asset_return_receipts', 1);
        $this->assertDatabaseCount('asset_return_documents', 1);
    }

    public function test_api_retains_the_effective_day_without_inventing_a_time_of_receipt(): void
    {
        $this->actingAsForApi(User::factory()->checkinAssets()->create());
        $asset = Asset::factory()->assignedToUser()->create(['last_checkout' => '2024-02-29 13:00:00']);
        $url = route('api.asset.checkin', $asset);
        $this->postJson($url, ['checkin_at' => '2026-02-30'])->assertStatusMessageIs('error');
        $this->assertDatabaseCount('asset_return_receipts', 0);
        $this->postJson($url, ['checkin_at' => '2024-02-29'])->assertStatusMessageIs('success');
        $receipt = AssetReturnReceipt::sole();
        $this->assertSame('2024-02-29', $receipt->effective_at->toDateString());
        $this->assertSame('2024-02-29 00:00:00', $asset->fresh()->last_checkin);
        $this->assertTrue($receipt->snapshot['date_only']);
        $this->assertSame('ready', $receipt->status);
    }

    public function test_failed_render_can_be_retried_without_a_second_checkin_or_changed_snapshot(): void
    {
        $this->mock(AssetReturnPdf::class)->shouldReceive('render')->once()->andThrow(new RuntimeException());
        $asset = Asset::factory()->assignedToUser()->create();
        $this->actingAs(User::factory()->checkinAssets()->create())
            ->post(route('hardware.checkin.store', $asset), [
                'return_reason' => 'correction',
                'assignment_version' => app(AssetReturnService::class)->version($asset->fresh()),
            ])
            ->assertSessionHasNoErrors();

        $this->assertNull($asset->refresh()->assigned_to);
        $receipt = AssetReturnReceipt::sole();
        $snapshot = $receipt->snapshot;
        $this->assertSame('failed', $receipt->status);
        $this->assertFalse($receipt->physically_received);
        $this->assertDatabaseCount('asset_return_documents', 0);
        $this->app->forgetInstance(AssetReturnPdf::class);
        $this->post(route('asset-returns.retry', $receipt))->assertSessionHas('success');
        $this->assertSame('ready', $receipt->refresh()->status);
        $this->assertSame($snapshot, $receipt->snapshot);
        $this->assertDatabaseCount('asset_return_documents', 1);
        $this->assertDatabaseCount('asset_return_receipts', 1);

        DB::table('asset_return_documents')->update(['pdf_base64' => base64_encode('invalid')]);
        $this->get(route('asset-returns.download', $receipt))->assertNotFound();
    }

    public function test_rolled_back_movements_never_render_or_leave_artifacts(): void
    {
        $this->mock(AssetReturnPdf::class)->shouldNotReceive('render');
        $asset = Asset::factory()->assignedToUser()->create();
        DB::beginTransaction();
        try {
            app(AssetReturnService::class)->record($asset, User::factory()->create(), 'transfer');
            $this->assertSame('pending', AssetReturnReceipt::sole()->status);
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseCount('asset_return_receipts', 0);
        $this->assertDatabaseCount('asset_return_documents', 0);
    }
}
