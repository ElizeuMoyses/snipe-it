<?php

namespace Tests\Feature\CheckoutAcceptances\Ui;

use App\Events\CheckoutAccepted;
use App\Events\CheckoutDeclined;
use App\Models\CheckoutAcceptance;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Tests\TestCase;

class CheckoutAcceptanceResponseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        Mail::fake();
        Notification::fake();
        Setting::getSettings()->require_accept_signature = 1;
    }

    public function test_portal_acceptances_in_the_same_second_store_separate_originals(): void
    {
        $this->freezeTime();
        $first = CheckoutAcceptance::factory()->pending()->create();
        $second = CheckoutAcceptance::factory()->pending()->create();

        $this->respond($first, 'accepted')->assertSessionHas('success');
        $first->refresh();
        $firstPdf = 'private_uploads/eula-pdfs/'.$first->stored_eula_file;
        $firstPng = 'private_uploads/signatures/'.$first->signature_filename;
        $pdf = Storage::get($firstPdf);
        $png = Storage::get($firstPng);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString('/Subtype /Image', $pdf);
        $this->assertStringStartsWith("\x89PNG", $png);

        $this->respond($second, 'accepted')->assertSessionHas('success');
        $second->refresh();
        $this->assertNotSame($first->stored_eula_file, $second->stored_eula_file);
        $this->assertNotSame($first->signature_filename, $second->signature_filename);
        Storage::assertExists('private_uploads/eula-pdfs/'.$second->stored_eula_file);
        Storage::assertExists('private_uploads/signatures/'.$second->signature_filename);
        $this->assertSame($pdf, Storage::get($firstPdf));
        $this->assertSame($png, Storage::get($firstPng));
    }

    public function test_preserves_existing_pdf_and_discards_new_png_if_a_filename_already_exists(): void
    {
        $record = CheckoutAcceptance::factory()->pending()->create();
        $uuid = Uuid::uuid4();
        $pdf = 'private_uploads/eula-pdfs/accepted-eula-'.$record->id.'-'.$uuid.'.pdf';
        $png = 'private_uploads/signatures/siglog-'.$record->id.'-'.$uuid.'.png';
        Storage::put($pdf, 'existing original');

        Str::createUuidsUsing(fn () => $uuid);
        try {
            $this->respond($record, 'accepted')->assertSessionHas('error')->assertSessionMissing('success');
        } finally {
            Str::createUuidsNormally();
        }

        $this->assertTrue($record->refresh()->isPending());
        $this->assertSame('existing original', Storage::get($pdf));
        Storage::assertMissing($png);
    }

    public function test_failed_acceptance_save_discards_its_files_and_leaves_the_attempt_retryable(): void
    {
        $record = CheckoutAcceptance::factory()->pending()->create();
        $reject = true;
        CheckoutAcceptance::saving(function (CheckoutAcceptance $attempt) use ($record, &$reject) {
            if ($reject && $attempt->is($record) && $attempt->accepted_at) {
                return false;
            }
        });

        $this->respond($record, 'accepted')->assertSessionHas('error')->assertSessionMissing('success');
        $this->assertTrue($record->refresh()->isPending());
        $this->assertSame([], Storage::allFiles('private_uploads'));

        $reject = false;
        $this->respond($record, 'accepted')->assertSessionHas('success');
        $this->assertNotNull($record->refresh()->accepted_at);
        $this->assertCount(2, Storage::allFiles('private_uploads'));
    }

    #[DataProvider('responses')]
    public function test_portal_reloads_acceptance_when_checkin_cancels_it_after_the_initial_read(string $response): void
    {
        $record = CheckoutAcceptance::factory()->pending()->create();
        $observed = false;
        CheckoutAcceptance::retrieved(function (CheckoutAcceptance $found) use ($record, &$observed) {
            if ($observed || ! $found->is($record)) {
                return;
            }

            $observed = true;
            DB::table('assets')->where('id', $record->checkoutable_id)->update([
                'assigned_type' => null, 'assigned_to' => null,
            ]);
            CheckoutAcceptance::whereKey($record->id)->update(['deleted_at' => now()]);
        });
        Event::fake([CheckoutAccepted::class, CheckoutDeclined::class]);

        $this->respond($record, $response)->assertSessionHas('error')->assertSessionMissing('success');

        $stored = CheckoutAcceptance::withTrashed()->findOrFail($record->id);
        $this->assertTrue($observed);
        $this->assertTrue($stored->trashed());
        $this->assertNull($stored->accepted_at);
        $this->assertNull($stored->declined_at);
        $this->assertSame([], Storage::allFiles('private_uploads'));
        Event::assertNotDispatched(CheckoutAccepted::class);
        Event::assertNotDispatched(CheckoutDeclined::class);
    }

    #[DataProvider('responses')]
    public function test_portal_rejects_a_pending_term_for_a_previous_holder(string $response): void
    {
        $record = CheckoutAcceptance::factory()->pending()->create();
        $holder = User::factory()->create();
        $record->checkoutable->update(['assigned_type' => User::class, 'assigned_to' => $holder->id]);

        $this->respond($record, $response)->assertSessionHas('error')->assertSessionMissing('success');

        $this->assertTrue($record->refresh()->isPending());
        $this->assertSame($holder->id, $record->checkoutable->assigned_to);
        $this->assertSame([], Storage::allFiles('private_uploads'));
    }

    public static function responses(): array
    {
        return [['accepted'], ['declined']];
    }

    private function respond(CheckoutAcceptance $record, string $response)
    {
        $image = imagecreatetruecolor(160, 80);
        imageline($image, 10, 10, 135, 65, 0xffffff);
        ob_start();
        imagepng($image);
        $signature = 'data:image/png;base64,'.base64_encode(ob_get_clean());

        return $this->actingAs($record->assignedTo)->post(route('account.store-acceptance', $record), [
            'asset_acceptance' => $response,
            'signature_output' => $signature,
        ]);
    }
}
