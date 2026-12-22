<?php

namespace Tests\Feature\Licenses\Ui;

use App\Enums\ActionType;
use App\Models\Company;
use App\Models\License;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LicenseHistoryEntryTest extends TestCase
{
    public static function historyEntryTypes(): array
    {
        return [
            'comment' => ['licenses.comments.store', 'comment', ActionType::NoteAdded],
            'audit' => ['licenses.audit.store', 'audit', ActionType::Audit],
        ];
    }

    #[DataProvider('historyEntryTypes')]
    public function test_records_entry_and_returns_to_history_without_editing_license_or_seats(string $route, string $form, ActionType $action): void
    {
        $company = Company::factory()->create();
        $license = License::factory()->create(['company_id' => $company->id, 'seats' => 1]);
        $actor = User::factory()->create([
            'company_id' => $company->id,
            'permissions' => json_encode(['licenses.view' => '1', 'licenses.edit' => '1']),
        ]);
        $seat = $license->licenseseats()->sole();
        $seat->update(['assigned_to' => $actor->id]);
        $licenseBefore = $license->refresh()->getRawOriginal();
        $seatBefore = $seat->refresh()->getRawOriginal();
        $this->settings->enableMultipleFullCompanySupport();
        $this->travel(1)->minute();

        $this->actingAs($actor)
            ->post(route($route, $license), ['note' => 'Conferido com o responsável.'])
            ->assertRedirect(route('licenses.show', $license).'#history')
            ->assertSessionHas('success', trans("admin/licenses/message.history.{$form}_saved"));

        $event = $license->log()->where('action_type', $action->value)->sole();
        $this->assertSame($actor->id, $event->created_by);
        $this->assertSame($company->id, $event->company_id);
        $this->assertSame('Conferido com o responsável.', $event->note);
        $this->assertNotNull($event->created_at);
        $this->assertNotNull($event->action_date);
        $this->assertNull($event->target_id);
        $this->assertSame($licenseBefore, $license->fresh()->getRawOriginal());
        $this->assertSame($seatBefore, $license->licenseseats()->sole()->getRawOriginal());
    }

    #[DataProvider('historyEntryTypes')]
    public function test_rejects_invalid_notes_and_returns_to_history(string $route, string $form, ActionType $action): void
    {
        $license = License::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        $this->post(route($route, $license), ['note' => '   '])
            ->assertRedirect(route('licenses.show', $license).'#history')
            ->assertSessionHasErrorsIn($form, ['note' => trans('validation.required', ['attribute' => mb_strtolower(trans('general.notes'))])]);

        foreach ([['item'], str_repeat('a', 10001)] as $note) {
            $this->post(route($route, $license), ['note' => $note])
                ->assertRedirect(route('licenses.show', $license).'#history')
                ->assertSessionHasErrorsIn($form, ['note']);
        }

        $this->assertDatabaseMissing('action_logs', ['item_type' => License::class, 'item_id' => $license->id, 'action_type' => $action->value]);
    }

    #[DataProvider('historyEntryTypes')]
    public function test_requires_view_and_edit_permissions_in_the_license_company(string $route, string $form, ActionType $action): void
    {
        $company = Company::factory()->create();
        $license = License::factory()->create(['company_id' => $company->id]);
        $this->settings->enableMultipleFullCompanySupport();
        $url = route($route, $license);

        $this->post($url, ['note' => 'Conferido.'])->assertRedirect(route('login'));

        foreach ([['licenses.view' => '1'], ['licenses.edit' => '1'], ['activity.view' => '1']] as $permissions) {
            $actor = User::factory()->create(['company_id' => $company->id, 'permissions' => json_encode($permissions)]);
            $this->actingAs($actor)->post($url, ['note' => 'Conferido.'])->assertForbidden();
        }

        $otherCompany = Company::factory()->create();
        $actor = User::factory()->admin()->create(['company_id' => $otherCompany->id]);
        $this->actingAs($actor)->post($url, ['note' => 'Conferido.'])
            ->assertRedirect(route('licenses.index'))->assertSessionHas('error');

        $this->assertDatabaseMissing('action_logs', ['item_type' => License::class, 'item_id' => $license->id, 'action_type' => $action->value]);
    }

    public function test_empty_history_is_visible_and_controls_require_edit_permission(): void
    {
        $license = License::factory()->create();
        $license->log()->delete();
        $page = route('licenses.show', $license);

        $this->actingAs(User::factory()->viewLicenseHistory()->create())
            ->get($page)->assertOk()->assertSee('id="tab-history"', false)
            ->assertDontSee('data-target="#license-comment"', false)->assertDontSee('data-target="#license-audit"', false)
            ->assertDontSee('id="license-comment"', false)->assertDontSee('id="license-audit"', false);

        $this->actingAs(User::factory()->admin()->create())
            ->get($page)->assertOk()->assertSee('id="tab-history"', false)
            ->assertSeeInOrder([
                'href="'.route('licenses.edit', $license).'"',
                'href="'.route('clone/license', $license->id).'"',
                'data-target="#license-comment"',
                'data-target="#license-audit"',
                'href="'.route('licenses.checkout', $license).'"',
            ], false)
            ->assertSee(route('licenses.comments.store', $license))->assertSee(route('licenses.audit.store', $license));
    }
}
