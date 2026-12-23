<?php

namespace Tests\Feature\Reporting;

use App\Models\CheckoutAcceptance;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use League\Csv\Reader;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

class UnacceptedAssetReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestResponse::macro(
            'assertSeeTextInStreamedResponse',
            function (string $needle) {
                Assert::assertTrue(
                    collect(Reader::createFromString($this->streamedContent())->getRecords())
                        ->pluck(0)
                        ->contains($needle)
                );

                return $this;
            }
        );

        TestResponse::macro(
            'assertDontSeeTextInStreamedResponse',
            function (string $needle) {
                Assert::assertFalse(
                    collect(Reader::createFromString($this->streamedContent())->getRecords())
                        ->pluck(0)
                        ->contains($needle)
                );

                return $this;
            }
        );
    }

    public function test_permission_required_to_view_unaccepted_asset_report()
    {
        $this->actingAs(User::factory()->create())
            ->get(route('reports/unaccepted_assets'))
            ->assertForbidden();
    }

    public function test_user_can_list_unaccepted_assets()
    {
        $this->actingAs(User::factory()->superuser()->create())
            ->get(route('reports/unaccepted_assets'))
            ->assertOk();
    }

    public function test_report_can_remove_an_acceptance_that_is_still_pending(): void
    {
        $acceptance = CheckoutAcceptance::factory()->pending()->create();

        $this->actingAs(User::factory()->canViewReports()->create())
            ->delete(route('reports/unaccepted_assets_delete', $acceptance))
            ->assertRedirect(route('reports/unaccepted_assets'))
            ->assertSessionHas('success', trans('admin/reports/general.acceptance_deleted'));

        $this->assertSoftDeleted($acceptance);
    }

    public function test_report_cannot_remove_an_acceptance_completed_before_the_delete_executes(): void
    {
        $acceptance = CheckoutAcceptance::factory()->pending()->create();
        $this->changeAcceptanceBeforeUpdate($acceptance, 'deleted_at', [
            'accepted_at' => now(),
            'signature_filename' => 'original.png',
            'stored_eula_file' => 'original.pdf',
        ]);

        $this->actingAs(User::factory()->canViewReports()->create())
            ->delete(route('reports/unaccepted_assets_delete', $acceptance))
            ->assertRedirect(route('reports/unaccepted_assets'))
            ->assertSessionHas('error', trans('general.bad_data'))
            ->assertSessionMissing('success');

        $stored = CheckoutAcceptance::findOrFail($acceptance->id);
        $this->assertNotNull($stored->accepted_at);
        $this->assertSame('original.png', $stored->signature_filename);
        $this->assertSame('original.pdf', $stored->stored_eula_file);
    }

    public function test_report_cannot_replace_the_receipt_token_when_signing_completes_before_renewal(): void
    {
        $token = Str::random(64);
        $acceptance = CheckoutAcceptance::factory()->pending()->create(['token' => $token]);
        $completedToken = hash('sha256', $token);
        $this->changeAcceptanceBeforeUpdate($acceptance, 'token_expires_at', [
            'accepted_at' => now(),
            'signature_filename' => 'original.png',
            'token' => $completedToken,
            'token_expires_at' => null,
        ]);

        $this->actingAs(User::factory()->canViewReports()->create())
            ->get(route('reports/unaccepted_assets'))
            ->assertOk()
            ->assertViewHas('itemsForReport', fn ($items) => $items->isEmpty());

        $this->assertSame($completedToken, $acceptance->refresh()->token);
        $this->assertNull($acceptance->token_expires_at);
        $this->assertNotNull($acceptance->accepted_at);
    }

    public function test_two_token_renewals_from_the_same_snapshot_share_the_committed_token(): void
    {
        $acceptance = CheckoutAcceptance::factory()->pending()->create();
        $snapshot = $acceptance->fresh();
        $token = $acceptance->generateToken();

        $this->assertNotEmpty($token);
        $this->assertSame($token, $snapshot->generateToken());
        $this->assertSame($token, $acceptance->refresh()->token);
    }

    private function changeAcceptanceBeforeUpdate(CheckoutAcceptance $acceptance, string $column, array $changes): void
    {
        $changed = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($acceptance, $column, $changes, &$changed) {
            if ($changed || ! str_starts_with(strtolower($sql), 'update ')
                || ! str_contains($sql, $acceptance->getTable()) || ! str_contains($sql, $column)) {
                return;
            }

            $changed = true;
            DB::table($acceptance->getTable())->where('id', $acceptance->id)->update($changes);
        });
    }
}
