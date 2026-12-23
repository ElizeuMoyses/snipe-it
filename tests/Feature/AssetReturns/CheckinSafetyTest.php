<?php

namespace Tests\Feature\AssetReturns;

use App\Events\CheckoutableCheckedIn;
use App\Listeners\CheckoutableListener;
use App\Mail\CheckinAssetMail;
use App\Models\Accessory;
use App\Models\Asset;
use App\Models\AssetReturnReceipt;
use App\Models\CheckoutAcceptance;
use App\Models\Company;
use App\Models\Setting;
use App\Models\Statuslabel;
use App\Models\User;
use App\Services\AssetReturnService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CheckinSafetyTest extends TestCase
{
    public function test_api_rejects_unversioned_and_stale_physical_receipts_after_reassignment(): void
    {
        $actor = User::factory()->superuser()->create();
        $firstHolder = User::factory()->create();
        $secondHolder = User::factory()->create();
        $asset = Asset::factory()->assignedToUser($firstHolder)->create();
        $byId = route('api.asset.checkin', $asset);
        $byTag = route('api.asset.checkinbytagPath', $asset->asset_tag);

        $this->actingAsForApi($actor);
        $version = $this->getJson(route('api.assets.show', $asset))->assertOk()->json('assignment_version');
        $this->assertSame($this->assignmentVersion($asset), $version);
        $this->postJson($byId, [
            'physically_received' => true,
            'assignment_version' => $version,
        ])->assertStatusMessageIs('success');

        $this->assertTrue($asset->refresh()->checkOut($secondHolder, $actor, now()->toDateTimeString()));

        $this->postJson($byId, ['physically_received' => true])
            ->assertStatusMessageIs('error')
            ->assertJsonStructure(['messages' => ['assignment_version']]);
        $this->postJson($byTag, [
            'physically_received' => true,
            'assignment_version' => $version,
        ])->assertStatusMessageIs('error')->assertJsonStructure(['messages' => ['assignment_version']]);
        $this->assertEquals($secondHolder->id, $asset->fresh()->assigned_to);
        $this->assertEquals($firstHolder->id, AssetReturnReceipt::sole()->user_id);

        $currentVersion = $this->getJson(route('api.assets.show.bytag', $asset->asset_tag))
            ->assertOk()->json('assignment_version');
        $this->assertSame($this->assignmentVersion($asset), $currentVersion);
        $this->postJson($byTag, [
            'physically_received' => true,
            'assignment_version' => $currentVersion,
        ])->assertStatusMessageIs('success');
        $this->assertDatabaseHas('asset_return_receipts', [
            'user_id' => $secondHolder->id,
            'physically_received' => true,
        ]);
    }

    public function test_web_form_for_a_location_cannot_clear_the_next_holders_assignment(): void
    {
        $asset = Asset::factory()->assignedToLocation()->create();
        $actor = User::factory()->superuser()->create();
        $holder = User::factory()->create();
        $oldVersion = $this->assignmentVersion($asset);

        $this->actingAs($actor)
            ->get(route('hardware.checkin.create', $asset))
            ->assertOk()
            ->assertSee('name="assignment_version" value="'.$oldVersion.'"', false);
        $this->assertTrue($asset->refresh()->checkOut($holder, $actor, now()->toDateTimeString()));

        $this->post(route('hardware.checkin.store', $asset))->assertSessionHasErrors('assignment_version');
        $this->post(route('hardware.checkin.store', $asset), ['assignment_version' => $oldVersion])
            ->assertSessionHasErrors('assignment_version');
        $this->assertEquals($holder->id, $asset->fresh()->assigned_to);
        $this->assertDatabaseCount('asset_return_receipts', 0);
    }

    public function test_web_and_api_reject_checkins_outside_the_current_assignment_period(): void
    {
        $actor = User::factory()->checkinAssets()->create();
        $asset = Asset::factory()->assignedToUser()->create(['last_checkout' => now()->subHours(2)]);
        $version = $this->assignmentVersion($asset);

        $this->actingAs($actor)->post(route('hardware.checkin.store', $asset), [
            'assignment_version' => $version,
            'physically_received' => '1',
            'checkin_at' => now()->addDay()->toDateString(),
        ])->assertSessionHasErrors('checkin_at');

        $this->actingAsForApi($actor)->postJson(route('api.asset.checkin', $asset), [
            'assignment_version' => $version,
            'checkin_at' => now()->subHours(3)->toDateTimeString(),
        ])->assertStatusMessageIs('error')->assertJsonStructure(['messages' => ['checkin_at']]);
        $this->assertNotNull($asset->fresh()->assigned_to);
        $this->assertDatabaseCount('asset_return_receipts', 0);
    }

    public function test_archiving_from_a_stale_edit_form_does_not_end_the_current_assignment(): void
    {
        $asset = Asset::factory()->assignedToLocation()->create();
        $actor = User::factory()->superuser()->create();
        $holder = User::factory()->create();
        $oldVersion = $this->assignmentVersion($asset);
        $edit = route('hardware.edit', $asset);
        $update = route('hardware.update', $asset);
        $archive = [
            'status_id' => Statuslabel::factory()->archived()->create()->id,
            'model_id' => $asset->model_id,
            'asset_tags' => $asset->asset_tag,
        ];

        $this->actingAs($actor)->get($edit)->assertOk()
            ->assertSee('name="assignment_version" value="'.$oldVersion.'"', false);
        $this->assertTrue($asset->refresh()->checkOut($holder, $actor, now()->toDateTimeString()));
        $this->from($edit)->put($update, $archive + ['assignment_version' => $oldVersion])
            ->assertSessionHasErrors('assignment_version');
        $this->actingAs(User::factory()->editAssets()->create())
            ->put($update, $archive + ['assignment_version' => $this->assignmentVersion($asset)])
            ->assertForbidden();
        $this->assertEquals($holder->id, $asset->fresh()->assigned_to);
        $this->assertDatabaseCount('asset_return_receipts', 0);
    }

    public static function checkinNotificationSources(): array
    {
        return ['category email only' => [true], 'admin copy only' => [false]];
    }

    #[DataProvider('checkinNotificationSources')]
    public function test_checkin_mail_does_not_cancel_other_items_or_completed_acceptances(bool $categoryEmail): void
    {
        Mail::fake();
        $holder = User::factory()->create();
        $asset = Asset::factory()->assignedToUser($holder)->create();
        $asset->model->category->update(['checkin_email' => $categoryEmail]);
        if ($categoryEmail) {
            $this->settings->disableAdminCC();
        } else {
            $this->settings->enableAdminCC('checkin@example.com')->enableAdminCCAlways();
        }

        $pending = CheckoutAcceptance::factory()->withoutActionLog()->for($asset, 'checkoutable')
            ->for($holder, 'assignedTo')->pending()->create();
        $complete = CheckoutAcceptance::factory()->withoutActionLog()->for($asset, 'checkoutable')
            ->for($holder, 'assignedTo')->accepted()->create();
        $differentHolder = CheckoutAcceptance::factory()->withoutActionLog()->for($asset, 'checkoutable')
            ->pending()->create();
        $accessory = Accessory::factory()->create(['id' => $asset->id]);
        $collidingId = CheckoutAcceptance::factory()->for($accessory, 'checkoutable')
            ->for($holder, 'assignedTo')->pending()->create();

        $this->actingAs(User::factory()->checkinAssets()->create())
            ->post(route('hardware.checkin.store', $asset), ['assignment_version' => $this->assignmentVersion($asset)])
            ->assertSessionHas('success');

        Mail::assertSent(CheckinAssetMail::class);
        $this->assertSoftDeleted($pending);
        $this->assertNotSoftDeleted($complete);
        $this->assertNotSoftDeleted($differentHolder);
        $this->assertNotSoftDeleted($collidingId);
    }

    #[DataProvider('checkinNotificationSources')]
    public function test_acceptance_committed_after_the_checkin_snapshot_survives_notification(bool $categoryEmail): void
    {
        $default = DB::getDefaultConnection();
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('This check-in race requires InnoDB transactions.');
        }

        Mail::fake();
        $holder = User::factory()->create();
        $actor = User::factory()->checkinAssets()->create();
        $asset = Asset::factory()->assignedToUser($holder)->create();
        $asset->model->category->update(['checkin_email' => $categoryEmail]);
        if ($categoryEmail) {
            $this->settings->disableAdminCC();
        } else {
            $this->settings->enableAdminCC('checkin@example.com')->enableAdminCCAlways();
        }

        // The settings fixture belongs to the test's main transaction.
        Setting::getSettings();
        $connection = config('database.connections.'.$default);
        $readerName = 'asset_checkin_reader';
        $signerName = 'asset_checkin_signer';
        config(['database.connections.'.$readerName => $connection, 'database.connections.'.$signerName => $connection]);
        $reader = DB::connection($readerName);
        $signer = DB::connection($signerName);
        $ids = [];

        try {
            $this->assertNotSame($reader->getPdo(), $signer->getPdo());
            $reader->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $reader->statement('SET SESSION innodb_lock_wait_timeout = 3');
            $signer->statement('SET SESSION innodb_lock_wait_timeout = 3');
            $fixture = [
                'checkoutable_type' => Asset::class,
                'checkoutable_id' => $asset->getKey(),
                'assigned_to_id' => $holder->getKey(),
            ];
            $ids[] = $completedId = $signer->table('checkout_acceptances')->insertGetId($fixture);
            $ids[] = $pendingId = $signer->table('checkout_acceptances')->insertGetId($fixture);

            $reader->beginTransaction();
            $this->assertNull($reader->table('checkout_acceptances')->find($completedId)->accepted_at);
            $signer->table('checkout_acceptances')->where('id', $completedId)->update(['accepted_at' => now()]);
            $this->assertNull($reader->table('checkout_acceptances')->find($completedId)->accepted_at);

            DB::setDefaultConnection($readerName);
            CheckoutAcceptance::cancelPendingFor($asset, $holder->getKey());
            app(CheckoutableListener::class)->onCheckedIn(new CheckoutableCheckedIn($asset, $holder, $actor, null));
            $reader->commit();

            Mail::assertSent(CheckinAssetMail::class);
            $signed = $signer->table('checkout_acceptances')->find($completedId);
            $this->assertNotNull($signed->accepted_at);
            $this->assertNull($signed->deleted_at);
            $this->assertNotNull($signer->table('checkout_acceptances')->find($pendingId)->deleted_at);
        } finally {
            DB::setDefaultConnection($default);
            if ($reader->transactionLevel() > 0) {
                $reader->rollBack();
            }
            $signer->table('checkout_acceptances')->whereIn('id', $ids)->delete();
            DB::purge($readerName);
            DB::purge($signerName);
        }
    }

    public function test_checkout_to_same_holder_replaces_only_the_previous_pending_acceptance(): void
    {
        Mail::fake();
        $actor = User::factory()->superuser()->create();
        $holder = User::factory()->create();
        $asset = Asset::factory()->assignedToUser($holder)->create();
        $asset->model->category->update(['require_acceptance' => true]);
        $pending = CheckoutAcceptance::factory()->withoutActionLog()->for($asset, 'checkoutable')
            ->for($holder, 'assignedTo')->pending()->create();
        $signed = CheckoutAcceptance::factory()->withoutActionLog()->for($asset, 'checkoutable')
            ->for($holder, 'assignedTo')->accepted()->create();

        $this->actingAs($actor);
        $this->assertTrue($asset->refresh()->checkOut($holder, $actor, now()->toDateTimeString()));
        $this->assertSoftDeleted($pending);
        $this->assertNotSoftDeleted($signed);
        $this->assertDatabaseHas('checkout_acceptances', [
            'checkoutable_type' => Asset::class,
            'checkoutable_id' => $asset->id,
            'assigned_to_id' => $holder->id,
            'accepted_at' => null,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseCount('asset_return_receipts', 0);
    }

    public static function newAssignmentPaths(): array
    {
        return ['checkout endpoint' => [true], 'direct assignment patch' => [false]];
    }

    #[DataProvider('newAssignmentPaths')]
    public function test_new_assignment_cancels_stale_acceptance_for_the_recipient_of_a_free_asset(bool $checkout): void
    {
        Mail::fake();
        $holder = User::factory()->create();
        $otherHolder = User::factory()->create();
        $asset = Asset::factory()->create(['status_id' => Statuslabel::factory()->rtd()->create()->id]);
        $asset->model->category->update(['require_acceptance' => true]);
        $stale = CheckoutAcceptance::factory()->withoutActionLog()->for($asset, 'checkoutable')
            ->for($holder, 'assignedTo')->pending()->create();
        $signed = CheckoutAcceptance::factory()->withoutActionLog()->for($asset, 'checkoutable')
            ->for($holder, 'assignedTo')->accepted()->create();
        $otherPending = CheckoutAcceptance::factory()->withoutActionLog()->for($asset, 'checkoutable')
            ->for($otherHolder, 'assignedTo')->pending()->create();
        $this->assertNull($asset->fresh()->assigned_to);

        $this->actingAsForApi(User::factory()->superuser()->create());
        if ($checkout) {
            $this->postJson(route('api.asset.checkout', $asset), [
                'checkout_to_type' => 'user',
                'assigned_user' => $holder->id,
            ])->assertStatusMessageIs('success');
        } else {
            $this->patchJson(route('api.assets.update', $asset), [
                'assigned_type' => User::class,
                'assigned_to' => $holder->id,
            ])->assertStatusMessageIs('success');
        }

        $this->assertEquals($holder->id, $asset->fresh()->assigned_to);
        $this->assertSoftDeleted($stale);
        $this->assertNotSoftDeleted($signed);
        $this->assertNotSoftDeleted($otherPending);
        $this->assertSame($checkout ? 1 : 0, CheckoutAcceptance::pending()
            ->where('checkoutable_type', Asset::class)
            ->where('checkoutable_id', $asset->id)
            ->where('assigned_to_id', $holder->id)
            ->count());
        $this->assertDatabaseCount('asset_return_receipts', 0);
    }

    public function test_api_rejects_missing_deleted_and_cross_company_assignment_targets(): void
    {
        $this->settings->enableMultipleFullCompanySupport();
        $company = Company::factory()->create();
        $holder = User::factory()->for($company)->create();
        $deleted = User::factory()->for($company)->deleted()->create();
        $foreignUser = User::factory()->for(Company::factory())->create();
        $asset = Asset::factory()->for($company)->assignedToUser($holder)->create();

        $this->actingAsForApi(User::factory()->superuser()->create());
        foreach ([2147483647, $deleted->id, $foreignUser->id] as $invalidId) {
            $this->patchJson(route('api.assets.update', $asset), [
                'assigned_to' => $invalidId,
                'assigned_type' => User::class,
            ])->assertStatusMessageIs('error')->assertJsonStructure(['messages' => ['assigned_to']]);
            $this->assertEquals($holder->id, $asset->fresh()->assigned_to);
        }

        $this->assertDatabaseCount('asset_return_receipts', 0);
    }

    public function test_direct_api_edit_requires_permissions_for_both_sides_of_a_transfer(): void
    {
        $holder = User::factory()->create();
        $newHolder = User::factory()->create();
        $asset = Asset::factory()->assignedToUser($holder)->create();
        $url = route('api.assets.update', $asset);
        $move = ['assigned_to' => $newHolder->id, 'assigned_type' => User::class];

        $this->actingAsForApi(User::factory()->editAssets()->checkoutAssets()->create())
            ->patchJson($url, $move)->assertForbidden();
        $this->actingAsForApi(User::factory()->editAssets()->checkinAssets()->create())
            ->patchJson($url, $move)->assertForbidden();
        $this->assertEquals($holder->id, $asset->fresh()->assigned_to);

        $this->actingAsForApi(User::factory()->editAssets()->checkinAssets()->checkoutAssets()->create())
            ->patchJson($url, $move)->assertStatusMessageIs('success');
        $this->assertEquals($newHolder->id, $asset->fresh()->assigned_to);
        $this->assertEquals($holder->id, AssetReturnReceipt::sole()->user_id);
    }

    private function assignmentVersion(Asset $asset): string
    {
        return app(AssetReturnService::class)->version($asset->fresh());
    }
}
