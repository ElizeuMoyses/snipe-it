<?php

namespace Tests\Feature\AssetReturns;

use App\Models\Asset;
use App\Models\CheckoutAcceptance;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class HistoryImportTest extends TestCase
{
    public function test_open_history_cannot_replace_a_current_holder_or_change_their_pending_acceptance(): void
    {
        $holder = User::factory()->create();
        $other = User::factory()->create();
        $asset = Asset::factory()->assignedToUser($holder)->create();
        $pending = CheckoutAcceptance::factory()->pending()->withoutActionLog()->create([
            'checkoutable_id' => $asset->id,
            'assigned_to_id' => $holder->id,
        ]);
        $originalAsset = $asset->refresh()->getRawOriginal();
        $originalAcceptance = $pending->refresh()->getRawOriginal();
        $logCount = $asset->assetlog()->count();
        $this->actingAs(User::factory()->superuser()->create());

        $this->importHistory($asset, $other)
            ->assertOk()->assertSee(trans('admin/hardware/general.history_assignment_conflict'));
        $this->importHistory($asset, $other, now()->addDay()->toDateString())
            ->assertOk()->assertSee(trans('admin/hardware/general.history_assignment_conflict'));

        $this->assertSame($originalAsset, $asset->refresh()->getRawOriginal());
        $this->assertSame($originalAcceptance, $pending->refresh()->getRawOriginal());
        $this->assertSame($logCount, $asset->assetlog()->count());
        $this->assertDatabaseCount('asset_return_receipts', 0);
    }

    public function test_open_history_cannot_replace_a_non_person_assignment(): void
    {
        $asset = Asset::factory()->assignedToLocation()->create()->fresh();
        $original = $asset->getRawOriginal();
        $this->actingAs(User::factory()->superuser()->create());

        $this->importHistory($asset, User::factory()->create())
            ->assertOk()->assertSee(trans('admin/hardware/general.history_assignment_conflict'));

        $this->assertSame($original, $asset->refresh()->getRawOriginal());
        $this->assertDatabaseCount('asset_return_receipts', 0);
    }

    public function test_open_history_cannot_reactivate_a_pending_acceptance_on_an_unassigned_asset(): void
    {
        $asset = Asset::factory()->create();
        $user = User::factory()->create();
        $pending = CheckoutAcceptance::factory()->pending()->withoutActionLog()->create([
            'checkoutable_id' => $asset->id,
            'assigned_to_id' => $user->id,
        ]);
        $logCount = $asset->assetlog()->count();
        $this->actingAs(User::factory()->superuser()->create());

        $this->importHistory($asset, $user)
            ->assertOk()->assertSee(trans('admin/hardware/general.history_acceptance_conflict'));

        $this->assertNull($asset->refresh()->assigned_to);
        $this->assertSame($logCount, $asset->assetlog()->count());
        $this->assertNull($pending->refresh()->accepted_at);
        $this->assertNull($pending->deleted_at);
    }

    public function test_closed_history_records_logs_without_changing_the_current_assignment(): void
    {
        $asset = Asset::factory()->assignedToUser()->create()->fresh();
        $priorHolder = User::factory()->create();
        $original = $asset->getRawOriginal();
        $this->actingAs(User::factory()->superuser()->create());

        $this->importHistory($asset, $priorHolder, '2024-01-02')->assertOk()
            ->assertViewHas('status', fn (array $status) => count($status['success']) === 1);

        $this->assertSame($original, $asset->refresh()->getRawOriginal());
        $this->assertDatabaseHas('action_logs', [
            'item_id' => $asset->id,
            'item_type' => Asset::class,
            'target_id' => $priorHolder->id,
            'action_type' => 'checkout',
            'created_at' => '2024-01-01 00:00:00',
        ]);
        $this->assertDatabaseHas('action_logs', [
            'item_id' => $asset->id,
            'item_type' => Asset::class,
            'action_type' => 'checkin',
            'created_at' => '2024-01-02 00:00:00',
        ]);
        $this->assertDatabaseCount('asset_return_receipts', 0);
    }

    public function test_admin_can_import_an_open_assignment_onto_an_unassigned_asset(): void
    {
        $asset = Asset::factory()->create();
        $user = User::factory()->create();

        $this->actingAs(User::factory()->editAssets()->create());
        $this->importHistory($asset, $user)->assertForbidden();
        $this->assertNull($asset->refresh()->assigned_to);

        $this->actingAs(User::factory()->superuser()->create());
        $this->importHistory($asset, $user)->assertOk()
            ->assertViewHas('status', fn (array $status) => count($status['success']) === 1);

        $this->assertTrue($asset->refresh()->assignedTo->is($user));
        $this->assertDatabaseCount('asset_return_receipts', 0);
    }

    private function importHistory(Asset $asset, User $user, string $checkinDate = ''): TestResponse
    {
        $csv = "Asset Tag,Name,Checkout Date,Checkin Date\n{$asset->asset_tag},{$user->username},2024-01-01,{$checkinDate}\n";

        return $this->post(route('asset.process-import-history'), [
            'user_import_csv' => UploadedFile::fake()->createWithContent('history.csv', $csv),
            'match_username' => '1',
        ]);
    }
}
