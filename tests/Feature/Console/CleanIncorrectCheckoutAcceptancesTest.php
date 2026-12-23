<?php

namespace Tests\Feature\Console;

use App\Models\CheckoutAcceptance;
use App\Models\Location;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CleanIncorrectCheckoutAcceptancesTest extends TestCase
{
    public function test_cleanup_preserves_acceptances_already_completed_or_completed_during_deletion(): void
    {
        $pending = $this->incorrectAcceptance();
        $completed = $this->incorrectAcceptance(['accepted_at' => now()]);
        $completing = $this->incorrectAcceptance();

        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use ($completing) {
            if (str_starts_with(strtolower($sql), 'delete from ')
                && str_contains($sql, $completing->getTable())
                && (int) ($bindings[0] ?? 0) === $completing->id) {
                DB::table($completing->getTable())->where('id', $completing->id)->update(['accepted_at' => now()]);
            }
        });

        $this->artisan('snipeit:clean-checkout-acceptances')->assertExitCode(0);

        $this->assertDatabaseMissing($pending->getTable(), ['id' => $pending->id]);
        $this->assertNotNull($completed->refresh()->accepted_at);
        $this->assertNotNull($completing->refresh()->accepted_at);
    }

    private function incorrectAcceptance(array $attributes = []): CheckoutAcceptance
    {
        $acceptance = CheckoutAcceptance::factory()->pending()->create($attributes);
        $acceptance->checkoutable->assetlog()->create([
            'action_type' => 'checkout',
            'item_type' => $acceptance->checkoutable_type,
            'target_id' => $acceptance->assigned_to_id,
            'target_type' => Location::class,
            'created_at' => $acceptance->created_at,
        ]);

        return $acceptance;
    }
}
