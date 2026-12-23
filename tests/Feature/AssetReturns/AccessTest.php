<?php

namespace Tests\Feature\AssetReturns;

use App\Models\Asset;
use App\Models\AssetReturnReceipt;
use App\Models\Company;
use App\Models\User;
use App\Services\AssetReturnPdf;
use App\Services\AssetReturnService;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class AccessTest extends TestCase
{
    private const PDF = "%PDF-1.4\n%%EOF\n";

    public function test_technician_can_find_open_and_download_the_same_receipt(): void
    {
        $tech = User::factory()->viewAssets()->viewUsers()->checkinAssets()->create();
        $asset = Asset::factory()->create();
        $employee = User::factory()->create();
        $receipt = $this->receipt($asset, $employee);
        $assetList = route('hardware.return-receipts.index', $asset);
        $userList = route('users.return-receipts.index', $employee);

        $this->actingAs($tech);
        $response = $this->get(route('hardware.show', $asset))->assertOk();
        $response->assertSeeInOrder([
            'side-box',
            $assetList,
            'btn btn-sm',
            'title="'.e(trans('asset_returns.asset_action')).'"',
            'aria-label="'.e(trans('asset_returns.asset_action')).'"',
            'box-profile',
        ], false);
        $this->assertSame(1, substr_count($response->getContent(), $assetList));
        $this->get(route('users.show', $employee))->assertOk()->assertSee($userList);
        $this->get($assetList)->assertOk()->assertSee($receipt->protocol)->assertSee($receipt->snapshot['employee']);
        $this->get($userList)->assertOk()->assertSee($receipt->protocol)->assertSee(route('asset-returns.show', $receipt));

        $this->get(route('asset-returns.show', $receipt))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename=comprovante-'.$receipt->protocol.'.pdf')
            ->assertContent(self::PDF);
        $this->get(route('asset-returns.download', $receipt))
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename=comprovante-'.$receipt->protocol.'.pdf')
            ->assertContent(self::PDF);
        $this->get(route('asset-returns.show', 999999))->assertNotFound();
    }

    public function test_asset_view_permission_alone_does_not_grant_receipt_access(): void
    {
        $viewer = User::factory()->viewAssets()->viewUsers()->create();
        $asset = Asset::factory()->create();
        $employee = User::factory()->create();
        $receipt = $this->receipt($asset, $employee, ['status' => 'failed']);
        $assetList = route('hardware.return-receipts.index', $asset);
        $userList = route('users.return-receipts.index', $employee);

        $this->actingAs($viewer);
        $this->get(route('hardware.show', $asset))->assertOk()->assertDontSee($assetList);
        $this->get(route('users.show', $employee))->assertOk()->assertDontSee($userList);
        $this->get($assetList)->assertForbidden();
        $this->get($userList)->assertForbidden();
        $this->get(route('asset-returns.show', $receipt))->assertForbidden();
        $this->get(route('asset-returns.download', $receipt))->assertForbidden();
        $this->post(route('asset-returns.retry', $receipt))->assertForbidden();
    }

    public function test_company_isolation_uses_both_historical_companies_in_lists_and_direct_urls(): void
    {
        $this->settings->enableMultipleFullCompanySupport();
        [$current, $foreign] = Company::factory()->count(2)->create();
        $tech = User::factory()->viewAssets()->viewUsers()->checkinAssets()->for($current)->create();
        $asset = Asset::factory()->for($current)->create();
        $employee = User::factory()->for($current)->create();
        $visible = $this->receipt($asset, $employee);
        $foreignAsset = $this->receipt($asset, $employee, ['company_id' => $foreign->id]);
        $foreignEmployee = $this->receipt($asset, $employee, ['user_company_id' => $foreign->id]);

        $this->actingAs($tech);
        foreach ([route('hardware.return-receipts.index', $asset), route('users.return-receipts.index', $employee)] as $url) {
            $this->get($url)->assertOk()
                ->assertSee($visible->protocol)
                ->assertDontSee($foreignAsset->protocol)
                ->assertDontSee($foreignEmployee->protocol);
        }

        $this->get(route('asset-returns.show', $visible))->assertOk();
        foreach ([$foreignAsset, $foreignEmployee] as $foreignReceipt) {
            $this->get(route('asset-returns.show', $foreignReceipt))->assertNotFound();
            $this->get(route('asset-returns.download', $foreignReceipt))->assertNotFound();
            $this->post(route('asset-returns.retry', $foreignReceipt))->assertNotFound();
        }
    }

    public function test_portal_checks_the_historical_holder_even_after_reassignment_and_company_change(): void
    {
        $this->settings->enableMultipleFullCompanySupport();
        [$current, $former] = Company::factory()->count(2)->create();
        $newHolder = User::factory()->superuser()->for($current)->create();
        $holder = User::factory()->for($former)->create();
        $asset = Asset::factory()->for($current)->assignedToUser($newHolder)->create();
        $receipt = $this->receipt($asset, $holder, ['company_id' => $former->id]);
        $holder->update(['company_id' => $current->id]);

        $mine = route('account.return-receipts.index');
        $open = route('account.return-receipts.show', $receipt);
        $download = route('account.return-receipts.download', $receipt);

        $this->actingAs($holder);
        $this->get($mine.'?user_id='.$newHolder->id)->assertOk()->assertSee($receipt->protocol)->assertSee($open);
        $this->get($open)->assertOk()->assertContent(self::PDF);
        $this->get($download)->assertOk()->assertContent(self::PDF);
        $this->post(route('asset-returns.retry', $receipt))->assertForbidden();

        $this->actingAs($newHolder);
        $this->get($mine.'?user_id='.$holder->id)->assertOk()->assertDontSee($receipt->protocol);
        $this->get($open)->assertNotFound();
        $this->get($download)->assertNotFound();
    }

    public function test_failed_receipt_is_visible_and_technician_can_retry_with_post(): void
    {
        $tech = User::factory()->viewAssets()->checkinAssets()->create();
        $asset = Asset::factory()->create();
        $receipt = $this->receipt($asset, User::factory()->create(), ['status' => 'failed']);
        $list = route('hardware.return-receipts.index', $asset);
        $retry = route('asset-returns.retry', $receipt);

        $this->actingAs($tech);
        $this->mock(AssetReturnPdf::class, function (MockInterface $mock) {
            $mock->shouldReceive('render')->once()->andThrow(new RuntimeException('synthetic failure'));
            $mock->shouldReceive('render')->once()->andReturn(self::PDF);
        });

        $this->get($list)->assertOk()->assertSee($receipt->protocol)
            ->assertSee(trans('asset_returns.status.failed'))->assertSee($retry)
            ->assertDontSee(route('asset-returns.show', $receipt));
        $this->get($retry)->assertStatus(405);

        $this->from($list)->post($retry)->assertRedirect($list)->assertSessionHas('error');
        $this->assertSame('failed', $receipt->refresh()->status);
        $this->from($list)->post($retry)->assertRedirect($list)->assertSessionHas('success');
        $this->assertSame('ready', $receipt->refresh()->status);
        $this->get(route('asset-returns.download', $receipt))->assertOk()->assertContent(self::PDF);
    }

    public function test_public_verification_returns_only_protocol_state_and_hash_and_is_throttled(): void
    {
        $receipt = $this->receipt(Asset::factory()->create(), User::factory()->create());
        $verify = route('asset-returns.verify', $receipt->verification_token);

        $this->get(route('asset-returns.download', $receipt))->assertRedirect(route('login'));
        $this->get($verify)->assertOk()
            ->assertSee($receipt->protocol)
            ->assertSee(trans('asset_returns.status.ready'))
            ->assertSee($receipt->pdf_sha256)
            ->assertDontSee($receipt->snapshot['employee'])
            ->assertDontSee($receipt->snapshot['asset_tag'])
            ->assertDontSee($receipt->snapshot['serial'])
            ->assertDontSee($receipt->verification_token)
            ->assertDontSee(route('asset-returns.download', $receipt));
        $this->get(route('asset-returns.verify', str_repeat('0', 64)))->assertNotFound();

        for ($i = 0; $i < 28; $i++) {
            $this->get($verify)->assertOk();
        }

        $this->get($verify)->assertStatus(429);
    }

    public function test_location_checkin_explains_why_there_is_no_receipt_without_showing_employee_fields(): void
    {
        $asset = Asset::factory()->assignedToLocation()->create();
        $this->actingAs(User::factory()->checkinAssets()->create())
            ->get(route('hardware.checkin.create', $asset))
            ->assertOk()
            ->assertSeeText(trans('asset_returns.no_receipt'))
            ->assertSeeText(trans('asset_returns.location_notice', ['location' => $asset->assignedTo->name]))
            ->assertDontSee('name="return_reason"', false)
            ->assertDontSee('name="physically_received"', false);
    }

    public function test_checkin_from_another_asset_does_not_show_the_location_notice(): void
    {
        $parent = Asset::factory()->create();
        $asset = Asset::factory()->create(['assigned_type' => Asset::class, 'assigned_to' => $parent->id]);
        $this->actingAs(User::factory()->checkinAssets()->create())
            ->get(route('hardware.checkin.create', $asset))
            ->assertOk()
            ->assertDontSeeText(trans('asset_returns.no_receipt'))
            ->assertDontSee('name="return_reason"', false);
    }

    public function test_checkin_confirmation_is_unchecked_and_stale_choices_are_cleared(): void
    {
        $employee = User::factory()->create();
        $asset = Asset::factory()->assignedToUser($employee)->create();
        $url = route('hardware.checkin.create', $asset);

        $this->actingAs(User::factory()->checkinAssets()->create());
        $response = $this->withSession(['_old_input' => [
            'assignment_version' => str_repeat('0', 64),
            'return_reason' => 'return',
            'physically_received' => '1',
        ]])->get($url)->assertOk()
            ->assertDontSeeText(trans('asset_returns.no_receipt'))
            ->assertSee('name="assignment_version" value="'.app(AssetReturnService::class)->version($asset).'"', false)
            ->assertSee('name="return_reason"', false)
            ->assertSee('name="physically_received"', false);

        $this->assertDoesNotMatchRegularExpression('/name="physically_received"[^>]*\bchecked\b/', $response->getContent());
        $this->assertDoesNotMatchRegularExpression('/<option value="return"[^>]*\bselected\b/', $response->getContent());
    }

    private function receipt(Asset $asset, User $user, array $overrides = []): AssetReturnReceipt
    {
        $receipt = AssetReturnReceipt::create(array_replace([
            'asset_id' => $asset->id,
            'user_id' => $user->id,
            'company_id' => $asset->company_id,
            'user_company_id' => $user->company_id,
            'protocol' => 'TD-TEST-'.strtoupper(bin2hex(random_bytes(6))),
            'verification_token' => bin2hex(random_bytes(32)),
            'assignment_version' => bin2hex(random_bytes(32)),
            'reason' => 'return',
            'physically_received' => false,
            'effective_at' => now(),
            'status' => 'ready',
            'snapshot' => [
                'employee' => 'SYNTHETIC EMPLOYEE',
                'asset_tag' => 'SYNTHETIC ASSET',
                'serial' => 'SYNTHETIC SERIAL',
                'reason_label' => AssetReturnReceipt::MANUAL_REASONS['return'],
            ],
        ], $overrides));

        if ($receipt->status === 'ready') {
            DB::table('asset_return_documents')->insert([
                'receipt_id' => $receipt->id,
                'pdf_base64' => base64_encode(self::PDF),
            ]);
            $receipt->update(['pdf_sha256' => hash('sha256', self::PDF)]);
        }

        return $receipt;
    }
}
