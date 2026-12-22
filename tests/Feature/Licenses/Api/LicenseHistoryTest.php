<?php

namespace Tests\Feature\Licenses\Api;

use App\Enums\ActionType;
use App\Models\Actionlog;
use App\Models\Asset;
use App\Models\Company;
use App\Models\License;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LicenseHistoryTest extends TestCase
{
    public function test_lists_edits_comments_and_audits_in_chronological_order_with_a_total_for_pagination(): void
    {
        $license = License::factory()->create(['name' => 'Editor original', 'serial' => 'sample-original-key']);
        $actor = User::factory()->admin()->create();
        $this->actingAs($actor);
        $this->travelTo(now()->addMinute());
        $license->update(['name' => 'Editor atualizado', 'serial' => 'sample-replacement-key']);
        $this->post(route('licenses.comments.store', $license), ['note' => 'Revisão da licença <edição>'])->assertRedirect();
        $this->post(route('licenses.audit.store', $license), ['note' => 'Assentos conferidos.'])->assertRedirect();
        $total = $license->log()->count();
        $viewer = User::factory()->viewLicenseHistory()->create();

        $this->actingAsForApi($viewer)
            ->getJson(route('api.licenses.history', ['license' => $license, 'limit' => 2, 'sort' => 'created_at', 'order' => 'desc']))
            ->assertOk()->assertJsonPath('total', $total)->assertJsonCount(2, 'rows')
            ->assertJsonPath('rows.0.action_type', mb_strtolower(trans('general.audit')))
            ->assertJsonPath('rows.0.created_by.id', $actor->id)
            ->assertJsonPath('rows.0.note', 'Assentos conferidos.')
            ->assertJsonPath('rows.1.action_type', mb_strtolower(trans('admin/licenses/general.history.comment_added')))
            ->assertJsonPath('rows.1.created_by.id', $actor->id)
            ->assertJsonPath('rows.1.note', 'Revisão da licença &lt;edição&gt;')
            ->assertJsonPath('rows.1.item.serial', null);

        $this->app->forgetInstance('api_offset_value');
        $this->getJson(route('api.licenses.history', ['license' => $license, 'limit' => 2, 'offset' => 2, 'sort' => 'created_at', 'order' => 'desc']))
            ->assertOk()->assertJsonPath('total', $total)->assertJsonCount(2, 'rows')
            ->assertJsonPath('rows.0.action_type', mb_strtolower(trans('general.update')))
            ->assertJsonPath('rows.0.log_meta.name.old', 'Editor original')
            ->assertJsonPath('rows.0.log_meta.name.new', 'Editor atualizado')
            ->assertJsonMissingPath('rows.0.log_meta.serial')->assertJsonPath('rows.0.item.serial', null);

        $edit = $license->log()->where('action_type', ActionType::Update->value)->sole();
        $this->assertArrayNotHasKey('serial', json_decode($edit->log_meta, true));
    }

    public function test_existing_filters_and_author_sort_apply_to_license_history(): void
    {
        $license = License::factory()->create();
        $otherLicense = License::factory()->create();
        $actor = User::factory()->admin()->create();
        $this->actingAs($actor);
        $this->post(route('licenses.comments.store', $license), ['note' => 'Revisão A & B'])->assertRedirect();
        $this->post(route('licenses.comments.store', $otherLicense), ['note' => 'Revisão A & B'])->assertRedirect();
        $this->post(route('licenses.audit.store', $license), ['note' => 'Revisão A & B'])->assertRedirect();

        $this->actingAsForApi(User::factory()->viewLicenseHistory()->create())
            ->getJson(route('api.licenses.history', [
                'license' => $license, 'search' => 'A & B', 'action_type' => ActionType::NoteAdded->value,
                'created_by' => $actor->id, 'sort' => 'created_by',
            ]))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.item.id', $license->id)
            ->assertJsonPath('rows.0.created_by.id', $actor->id)
            ->assertJsonPath('rows.0.note', 'Revisão A &amp; B')
            ->assertJsonPath('rows.0.action_type', mb_strtolower(trans('admin/licenses/general.history.comment_added')));
    }

    public function test_long_notes_remain_complete_on_the_license_and_have_valid_utf8_in_history(): void
    {
        $original = 'A'.str_repeat('🌱', 5500);
        $updated = 'B'.str_repeat('🌿', 5500);
        $license = License::factory()->create(['notes' => $original]);
        $this->actingAs(User::factory()->editLicenses()->create());

        $this->assertTrue($license->update(['notes' => $updated]));
        $this->assertSame($updated, $license->fresh()->notes);

        $event = $license->log()->where('action_type', ActionType::Update->value)->sole();
        $this->assertLessThan(65535, strlen($event->log_meta));
        $diff = json_decode($event->log_meta, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('A'.str_repeat('🌱', 999).'…', $diff['notes']['old']);
        $this->assertSame('B'.str_repeat('🌿', 999).'…', $diff['notes']['new']);
    }

    public static function assignmentTargets(): array
    {
        return [
            'user' => ['user', false],
            'asset' => ['asset', false],
            'asset assigned to a user' => ['asset', true],
        ];
    }

    #[DataProvider('assignmentTargets')]
    public function test_displays_checkout_and_checkin_for_user_and_asset_seats(string $type, bool $assetHasUser): void
    {
        $user = User::factory()->create();
        $asset = $assetHasUser ? Asset::factory()->assignedToUser($user)->create() : Asset::factory()->create();
        $target = $type === 'asset' ? $asset : $user;
        $field = $type === 'asset' ? 'asset_id' : 'assigned_to';
        $license = License::factory()->create(['seats' => 1, 'reassignable' => true]);
        $seat = $license->licenseseats()->sole();
        $actor = User::factory()->admin()->create();
        $this->actingAs($actor)
            ->post(route('licenses.checkout', $license), [
                'checkout_to_type' => $type, $field => $target->id, 'notes' => 'Vínculo efetuado.', 'redirect_option' => 'item',
            ])->assertSessionHas('success');
        $this->post(route('licenses.checkin.save', $seat), [
            'notes' => 'Assento devolvido.', 'redirect_option' => 'item',
        ])->assertSessionHas('success');

        $this->actingAsForApi(User::factory()->viewLicenseHistory()->create())
            ->getJson(route('api.licenses.history', $license))
            ->assertOk()
            ->assertJsonPath('rows.0.action_type', mb_strtolower(trans('general.checkin_from')))
            ->assertJsonPath('rows.0.target.id', $target->id)
            ->assertJsonPath('rows.0.target.type', $type)
            ->assertJsonPath('rows.0.note', 'Assento devolvido.')
            ->assertJsonPath('rows.1.action_type', mb_strtolower(trans('general.checkout')))
            ->assertJsonPath('rows.1.target.id', $target->id)
            ->assertJsonPath('rows.1.target.type', $type)
            ->assertJsonPath('rows.1.note', 'Vínculo efetuado.');
    }

    public function test_history_read_enforces_company_scope(): void
    {
        $companies = Company::factory()->count(2)->create();
        $local = License::factory()->create(['company_id' => $companies[0]->id]);
        $remote = License::factory()->create(['company_id' => $companies[1]->id]);
        $this->settings->enableMultipleFullCompanySupport();

        $actor = User::factory()->admin()->create(['company_id' => $companies[0]->id]);
        $this->actingAs($actor)
            ->post(route('licenses.comments.store', $local), ['note' => 'Histórico da empresa local.'])->assertSessionHas('success');
        $this->actingAsForApi($actor)
            ->getJson(route('api.licenses.history', $local))
            ->assertOk()->assertJsonPath('rows.0.note', 'Histórico da empresa local.');
        $this->getJson(route('api.licenses.history', $remote))
            ->assertStatusMessageIs('error')->assertJsonMissingPath('rows');
    }

    public function test_bulk_checkin_of_a_seat_for_an_assigned_asset_records_one_asset_event(): void
    {
        $user = User::factory()->create();
        $asset = Asset::factory()->assignedToUser($user)->create();
        $license = License::factory()->create(['seats' => 1, 'reassignable' => true]);
        $seat = $license->licenseseats()->sole();
        $seat->update(['assigned_to' => $user->id, 'asset_id' => $asset->id]);
        $actor = User::factory()->admin()->create();

        $this->actingAs($actor)->post(route('licenses.bulkcheckin', $license))->assertSessionHas('success');
        $this->assertNull($seat->fresh()->assigned_to);
        $this->assertNull($seat->fresh()->asset_id);

        $this->actingAsForApi(User::factory()->viewLicenseHistory()->create())
            ->getJson(route('api.licenses.history', ['license' => $license, 'action_type' => ActionType::CheckinFrom->value]))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.target.type', 'asset')->assertJsonPath('rows.0.target.id', $asset->id);
    }

    public function test_activity_preserves_asset_serials_and_asset_audits_filter_out_license_audits(): void
    {
        $asset = Asset::factory()->create(['serial' => 'hardware-serial-example']);
        $license = License::factory()->create(['serial' => 'license-key-example']);
        $actor = User::factory()->admin()->create();
        $this->actingAs($actor);

        $assetAudit = new Actionlog(['created_by' => $actor->id, 'note' => 'Ativo conferido.']);
        $assetAudit->item()->associate($asset);
        $assetAudit->logaction(ActionType::Audit);
        $this->post(route('licenses.audit.store', $license), ['note' => 'Licença conferida.'])->assertSessionHas('success');

        $this->actingAsForApi($actor)
            ->getJson(route('api.activity.index', ['action_type' => 'audit']))
            ->assertOk()->assertJsonCount(2, 'rows')
            ->assertJsonFragment(['serial' => 'hardware-serial-example'])
            ->assertJsonMissing(['serial' => 'license-key-example']);
        $this->getJson(route('api.activity.index', ['action_type' => 'audit', 'item_type' => 'asset']))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.item.serial', 'hardware-serial-example');
    }
}
