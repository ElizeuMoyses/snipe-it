<?php

namespace Tests\Feature\AssetReturns;

use App\Models\Asset;
use App\Models\AssetReturnReceipt;
use App\Models\CheckoutAcceptance;
use App\Models\Import;
use App\Models\LicenseSeat;
use App\Models\Location;
use App\Models\Statuslabel;
use App\Models\User;
use App\Services\AssetReturnService;
use Illuminate\Validation\ValidationException;
use Tests\Support\Importing\AssetsImportFileBuilder;
use Tests\Support\Importing\CleansUpImportFiles;
use Tests\TestCase;

class MovementTest extends TestCase
{
    use CleansUpImportFiles;

    public function test_ui_checkin_records_the_previous_holder_and_explicit_receipt_once(): void
    {
        $actor = User::factory()->checkinAssets()->create();
        $holder = User::factory()->create();
        $asset = Asset::factory()->assignedToUser($holder)->create([
            'name' => 'Original name',
            'last_checkout' => '2026-12-14 09:00:00',
        ])->refresh();
        $completed = CheckoutAcceptance::factory()->withoutActionLog()->for($asset, 'checkoutable')->accepted()->create();
        $pending = CheckoutAcceptance::factory()->withoutActionLog()->for($asset, 'checkoutable')
            ->for($holder, 'assignedTo')->pending()->create();
        $payload = [
            'return_reason' => 'replacement',
            'physically_received' => '1',
            'assignment_version' => app(AssetReturnService::class)->version($asset),
            'name' => 'Updated name',
            'checkin_at' => '2026-12-15',
        ];

        $url = route('hardware.checkin.store', $asset);
        $this->actingAs($actor)->post($url, $payload)->assertSessionHas('success');

        $receipt = AssetReturnReceipt::sole();
        $this->assertEquals($asset->id, $receipt->asset_id);
        $this->assertEquals($holder->id, $receipt->user_id);
        $this->assertEquals($actor->id, $receipt->created_by);
        $this->assertSame('replacement', $receipt->reason);
        $this->assertTrue($receipt->physically_received);
        $this->assertSame('Original name', $receipt->snapshot['asset_name']);
        $this->assertSame('2026-12-15', $receipt->effective_at->toDateString());
        $this->assertNull($asset->refresh()->assigned_to);
        $this->assertEquals(1, $asset->checkin_counter);
        $this->assertSoftDeleted($pending);
        $this->assertNotSoftDeleted($completed);

        $this->post($url, $payload)->assertSessionHasErrors('assignment_version');
        $this->assertDatabaseCount('asset_return_receipts', 1);
    }

    public function test_api_id_and_tag_checkins_preserve_legacy_defaults_and_accept_explicit_confirmation(): void
    {
        $actor = User::factory()->checkinAssets()->create();
        $assetById = Asset::factory()->assignedToUser()->create();
        $assetByTag = Asset::factory()->assignedToUser()->create();
        $assetByTagFromBody = Asset::factory()->assignedToUser()->create();

        $this->actingAsForApi($actor)
            ->postJson(route('api.asset.checkin', $assetById))
            ->assertStatusMessageIs('success');

        $this->postJson(route('api.asset.checkinbytagPath', $assetByTag->asset_tag), [
            'return_reason' => 'return',
            'physically_received' => true,
            'assignment_version' => app(AssetReturnService::class)->version($assetByTag->fresh()),
        ])->assertStatusMessageIs('success');

        $this->postJson(route('api.asset.checkinbytag'), ['asset_tag' => $assetByTagFromBody->asset_tag])
            ->assertStatusMessageIs('success');

        $this->assertDatabaseHas('asset_return_receipts', [
            'asset_id' => $assetById->id,
            'reason' => 'unlink',
            'physically_received' => false,
        ]);
        $this->assertDatabaseHas('asset_return_receipts', [
            'asset_id' => $assetByTag->id,
            'user_id' => $assetByTag->assigned_to,
            'created_by' => $actor->id,
            'reason' => 'return',
            'physically_received' => true,
        ]);
        $this->assertDatabaseHas('asset_return_receipts', ['asset_id' => $assetByTagFromBody->id, 'physically_received' => false]);
    }

    public function test_checkin_of_a_location_or_asset_does_not_create_a_receipt(): void
    {
        $locationAsset = Asset::factory()->assignedToLocation()->create();
        $childAsset = Asset::factory()->create([
            'assigned_to' => Asset::factory()->create()->id,
            'assigned_type' => Asset::class,
        ]);

        $this->actingAsForApi(User::factory()->checkinAssets()->create());
        $this->postJson(route('api.asset.checkin', $locationAsset))->assertStatusMessageIs('success');
        $this->postJson(route('api.asset.checkin', $childAsset))->assertStatusMessageIs('success');

        $this->assertDatabaseCount('asset_return_receipts', 0);
    }

    public function test_recheckout_to_the_same_holder_rejects_the_stale_form_and_creates_a_new_receipt(): void
    {
        $this->freezeTime();
        $actor = User::factory()->superuser()->create();
        $holder = User::factory()->create();
        $asset = Asset::factory()->assignedToUser($holder)->create()->refresh();
        $versions = app(AssetReturnService::class);
        $firstVersion = $versions->version($asset);
        $url = route('api.asset.checkin', $asset);

        $this->actingAsForApi($actor);
        $this->postJson($url, ['assignment_version' => $firstVersion])->assertStatusMessageIs('success');
        $this->assertTrue($asset->refresh()->checkOut($holder, $actor, now()->toDateTimeString()));

        $this->postJson($url, [
            'assignment_version' => $firstVersion,
            'physically_received' => true,
        ])->assertStatusMessageIs('error');

        $asset = $asset->fresh();
        $this->assertEquals($holder->id, $asset->assigned_to);
        $this->assertDatabaseCount('asset_return_receipts', 1);

        $this->postJson($url, ['assignment_version' => $versions->version($asset)])->assertStatusMessageIs('success');
        $this->assertDatabaseCount('asset_return_receipts', 2);
        $this->assertCount(2, AssetReturnReceipt::pluck('protocol')->unique());
    }

    public function test_invalid_confirmation_or_rejected_asset_save_leaves_the_assignment_intact(): void
    {
        $holder = User::factory()->create();
        $asset = Asset::factory()->assignedToUser($holder)->create();
        $license = LicenseSeat::factory()->assignedToUser($holder)->for($asset)->create();
        $pending = CheckoutAcceptance::factory()->withoutActionLog()->for($asset, 'checkoutable')->pending()->create();
        $url = route('api.asset.checkin', $asset);

        $this->actingAsForApi(User::factory()->checkinAssets()->create());
        $this->postJson($url, ['physically_received' => 'definitely'])->assertStatusMessageIs('error');

        Asset::updating(static fn (Asset $candidate) => $candidate->getKey() === $asset->getKey() ? false : null);
        $this->postJson($url)->assertStatusMessageIs('error');

        $this->assertEquals($holder->id, $asset->refresh()->assigned_to);
        $this->assertEquals($holder->id, $license->refresh()->assigned_to);
        $this->assertNotSoftDeleted($pending);
        $this->assertDatabaseCount('asset_return_receipts', 0);
    }

    public function test_bulk_offboarding_only_records_selected_assets(): void
    {
        $actor = User::factory()->superuser()->create();
        $holder = User::factory()->create();
        $selected = Asset::factory()->assignedToUser($holder)->count(2)->create();
        $other = Asset::factory()->assignedToUser()->create();

        $this->actingAs($actor)->post(route('users/bulksave'), [
            'ids' => [$holder->id],
            'delete_user' => '1',
            'status_id' => Statuslabel::factory()->rtd()->create()->id,
        ])->assertSessionHas('success');

        $this->assertSoftDeleted($holder);
        $this->assertEquals($selected->modelKeys(), AssetReturnReceipt::orderBy('asset_id')->pluck('asset_id')->all());
        foreach ($selected as $asset) {
            $this->assertNull($asset->refresh()->assigned_to);
            $this->assertDatabaseHas('asset_return_receipts', [
                'asset_id' => $asset->id,
                'user_id' => $holder->id,
                'created_by' => $actor->id,
                'reason' => 'termination',
                'physically_received' => false,
            ]);
        }
        $this->assertNotNull($other->refresh()->assigned_to);
    }

    public function test_bulk_checkin_requires_asset_checkin_permission(): void
    {
        $holder = User::factory()->create();
        $asset = Asset::factory()->assignedToUser($holder)->create();
        $this->actingAs(User::factory()->editUsers()->create())->post(route('users/bulksave'), [
            'ids' => [$holder->id],
            'status_id' => $asset->status_id,
        ])->assertForbidden();

        $this->assertEquals($holder->id, $asset->refresh()->assigned_to);
        $this->assertDatabaseCount('asset_return_receipts', 0);
    }

    public function test_rejected_user_deletion_rolls_back_bulk_checkin_and_its_receipt(): void
    {
        $holder = User::factory()->create();
        $asset = Asset::factory()->assignedToUser($holder)->create();
        User::deleting(static fn (User $candidate) => $candidate->getKey() === $holder->getKey() ? false : null);

        $this->actingAs(User::factory()->superuser()->create())->post(route('users/bulksave'), [
            'ids' => [$holder->id],
            'delete_user' => '1',
            'status_id' => Statuslabel::factory()->rtd()->create()->id,
        ])->assertSessionHas('error');

        $this->assertNotSoftDeleted($holder);
        $this->assertEquals($holder->id, $asset->refresh()->assigned_to);
        $this->assertDatabaseCount('asset_return_receipts', 0);
    }

    public function test_status_and_deletion_record_administrative_unlinking(): void
    {
        $actor = User::factory()->superuser()->create();
        $archived = Asset::factory()->assignedToUser()->create();
        $removed = Asset::factory()->assignedToUser()->create();

        $this->actingAs($actor)->put(route('hardware.update', $archived), [
            'status_id' => Statuslabel::factory()->archived()->create()->id,
            'model_id' => $archived->model_id,
            'asset_tags' => $archived->asset_tag,
            'assignment_version' => app(AssetReturnService::class)->version($archived->fresh()),
        ])->assertSessionHas('success');

        $this->actingAsForApi($actor)->deleteJson(route('api.assets.destroy', $removed))->assertStatusMessageIs('success');

        $this->assertNull($archived->refresh()->assigned_to);
        $this->assertSoftDeleted($removed);
        $this->assertNull($removed->refresh()->assigned_type);
        $this->assertDatabaseHas('asset_return_receipts', [
            'asset_id' => $archived->id,
            'reason' => 'status',
            'physically_received' => false,
        ]);
        $this->assertDatabaseHas('asset_return_receipts', [
            'asset_id' => $removed->id,
            'reason' => 'deletion',
            'physically_received' => false,
        ]);
    }

    public function test_api_reassignment_compares_both_id_and_type_and_keeps_original_snapshot(): void
    {
        $actor = User::factory()->editAssets()->checkinAssets()->checkoutAssets()->create();
        $holder = User::factory()->create(['id' => 40901]);
        $location = Location::factory()->create(['id' => $holder->id]);
        $asset = Asset::factory()->assignedToUser($holder)->create(['name' => 'Asset in use']);

        $this->actingAsForApi($actor)->patchJson(route('api.assets.update', $asset), [
            'assigned_location' => $location->id,
            'name' => 'Asset in storage',
        ])->assertStatusMessageIs('success');

        $this->assertSame(Location::class, $asset->refresh()->assigned_type);
        $this->assertEquals($location->id, $asset->assigned_to);
        $receipt = AssetReturnReceipt::sole();
        $this->assertEquals($holder->id, $receipt->user_id);
        $this->assertSame('transfer', $receipt->reason);
        $this->assertFalse($receipt->physically_received);
        $this->assertSame('Asset in use', $receipt->snapshot['asset_name']);
    }

    public function test_bulk_return_and_direct_reassignments_have_distinct_cycles_within_one_second(): void
    {
        $this->freezeTime();
        $actor = User::factory()->superuser()->create();
        $holder = User::factory()->create();
        $replacementHolder = User::factory()->create();
        $asset = Asset::factory()->assignedToUser($holder)->create()->refresh();
        $initialToken = app(AssetReturnService::class)->version($asset);

        $this->actingAs($actor)->post(route('users/bulksave'), [
            'ids' => [$holder->id],
            'status_id' => $asset->status_id,
        ])->assertSessionHas('success');
        $this->assertDatabaseHas('asset_return_receipts', ['asset_id' => $asset->id, 'reason' => 'bulk']);

        $this->actingAsForApi($actor);
        foreach ([$holder, $replacementHolder, $holder] as $recipient) {
            $this->patchJson(route('api.assets.update', $asset), [
                'assigned_to' => $recipient->id,
                'assigned_type' => User::class,
            ])->assertStatusMessageIs('success');
        }

        $url = route('api.asset.checkin', $asset);
        $this->postJson($url, ['assignment_version' => $initialToken])->assertStatusMessageIs('error');
        $this->postJson($url)->assertStatusMessageIs('success');

        $this->assertEquals(3, $asset->refresh()->checkout_counter);
        $this->assertDatabaseCount('asset_return_receipts', 4);
        $this->assertCount(4, AssetReturnReceipt::pluck('assignment_version')->unique());
    }

    public function test_operational_import_saves_the_previous_assignment_before_reassigning(): void
    {
        $actor = User::factory()->superuser()->create();
        $asset = Asset::factory()->assignedToUser()->create();
        $file = AssetsImportFileBuilder::times(1)->replace(['tag' => $asset->asset_tag]);
        $import = Import::factory()->asset()->create(['file_path' => $file->saveToImportsDirectory()]);
        $params = ['import' => $import->id, 'import-type' => 'asset', 'import-update' => true];

        $this->actingAsForApi($actor)->postJson(route('api.imports.importFile', $params), $params)
            ->assertStatusMessageIs('success');

        $this->assertDatabaseHas('asset_return_receipts', [
            'asset_id' => $asset->id,
            'user_id' => $asset->assigned_to,
            'created_by' => $actor->id,
            'reason' => 'import',
            'physically_received' => false,
        ]);
        $this->assertNotEquals(AssetReturnReceipt::sole()->user_id, $asset->refresh()->assigned_to);
    }

    public function test_operational_import_rejects_invalid_return_dates_and_continues_with_valid_rows(): void
    {
        $actor = User::factory()->superuser()->create();
        $newHolder = User::factory()->create();
        $checkoutAt = now()->subDay()->setTime(12, 0);
        $future = Asset::factory()->assignedToUser()->create([
            'name' => 'Future checkin asset',
            'last_checkout' => $checkoutAt,
        ]);
        $tooEarly = Asset::factory()->assignedToUser()->create([
            'name' => 'Early checkin asset',
            'last_checkout' => $checkoutAt,
        ]);
        $valid = Asset::factory()->assignedToUser()->create(['last_checkout' => $checkoutAt]);
        $pending = CheckoutAcceptance::factory()->withoutActionLog()->for($future, 'checkoutable')
            ->for($future->assignedTo, 'assignedTo')->pending()->create();

        $file = new AssetsImportFileBuilder;
        $file->push(array_replace($file->definition(), [
            'tag' => $future->asset_tag,
            'assigneeUsername' => 'rejected-future-checkin',
            'Last Checkin Date' => now()->addDay()->toDateString(),
        ]));
        $file->push(array_replace($file->definition(), [
            'tag' => $tooEarly->asset_tag,
            'assigneeUsername' => 'rejected-early-checkin',
            'Last Checkin Date' => $checkoutAt->copy()->subHour()->toDateTimeString(),
        ]));
        $file->push(array_replace($file->definition(), [
            'tag' => $valid->asset_tag,
            'assigneeUsername' => $newHolder->username,
            'Last Checkin Date' => $checkoutAt->toDateString(),
        ]));
        $import = Import::factory()->asset()->create(['file_path' => $file->saveToImportsDirectory()]);
        $params = [
            'import' => $import->id,
            'import-type' => 'asset',
            'import-update' => true,
            'column-mappings' => ['Last Checkin Date' => 'last_checkin'],
        ];

        $this->actingAsForApi($actor)->postJson(route('api.imports.importFile', $params), $params)
            ->assertStatus(500)
            ->assertStatusMessageIs('import-errors')
            ->assertJsonPath('messages.Future checkin asset.last_checkin.last_checkin.0', trans('asset_returns.future_checkin'))
            ->assertJsonPath('messages.Early checkin asset.last_checkin.last_checkin.0', trans('asset_returns.checkin_before_checkout'));

        $this->assertEquals($future->assigned_to, $future->fresh()->assigned_to);
        $this->assertEquals($tooEarly->assigned_to, $tooEarly->fresh()->assigned_to);
        $this->assertNotSoftDeleted($pending);
        $this->assertDatabaseMissing('users', ['username' => 'rejected-future-checkin']);
        $this->assertDatabaseMissing('users', ['username' => 'rejected-early-checkin']);
        $this->assertEquals($newHolder->id, $valid->fresh()->assigned_to);
        $receipt = AssetReturnReceipt::sole();
        $this->assertEquals($valid->id, $receipt->asset_id);
        $this->assertSame($checkoutAt->toDateString(), $receipt->effective_at->toDateString());
        $this->assertTrue($receipt->snapshot['date_only']);
    }

    public function test_decline_releases_the_current_holder_and_ignores_a_superseded_acceptance(): void
    {
        $holder = User::factory()->create();
        $newHolder = User::factory()->create();
        $asset = Asset::factory()->assignedToUser($holder)->create();
        $pending = CheckoutAcceptance::factory()->withoutActionLog()->for($asset, 'checkoutable')->for($holder, 'assignedTo')->pending()->create();

        $this->actingAs($holder);
        $pending->decline(null);

        $this->assertNull($asset->refresh()->assigned_to);
        $this->assertDatabaseHas('asset_return_receipts', [
            'asset_id' => $asset->id,
            'user_id' => $holder->id,
            'reason' => 'declined',
            'physically_received' => false,
        ]);

        $this->assertTrue($asset->checkOut($newHolder, $holder, now()->toDateTimeString()));
        try {
            $pending->decline(null);
            $this->fail('The completed acceptance was allowed to affect the next assignment.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('asset_acceptance', $exception->errors());
        }

        $this->assertEquals($newHolder->id, $asset->fresh()->assigned_to);
        $this->assertDatabaseCount('asset_return_receipts', 1);
    }

    public function test_user_merge_is_maintenance_and_does_not_record_a_return(): void
    {
        $source = User::factory()->create();
        $destination = User::factory()->create();
        $asset = Asset::factory()->assignedToUser($source)->create();

        $this->actingAs(User::factory()->editUsers()->viewUsers()->create())
            ->post(route('users.merge.save'), [
                'ids_to_merge' => [$source->id],
                'merge_into_id' => $destination->id,
            ])->assertRedirect(route('users.index'));

        $this->assertEquals($destination->id, $asset->refresh()->assigned_to);
        $this->assertDatabaseCount('asset_return_receipts', 0);
    }
}
