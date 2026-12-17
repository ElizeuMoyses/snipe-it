<?php

namespace Tests\Feature\CheckoutAcceptances;

use App\Models\CheckoutAcceptance;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicEulaSigningTest extends TestCase
{
    private const IDENTITY = ['cpf' => '52998224725', 'full_name' => 'Teste Assinatura'];

    private function pending(): CheckoutAcceptance
    {
        Storage::fake();
        return CheckoutAcceptance::factory()->pending()->create([
            'assigned_to_id' => User::factory()->create([
                'first_name' => 'Teste', 'last_name' => 'Assinatura', 'employee_num' => self::IDENTITY['cpf'],
            ])->id,
            'token' => Str::random(64),
            'token_expires_at' => now()->addDay(),
        ]);
    }

    private function signature(): array
    {
        $image = imagecreatetruecolor(160, 80);
        imagefill($image, 0, 0, 0xffffff);
        imageline($image, 10, 10, 135, 65, 0);
        ob_start();
        imagepng($image);

        return ['signature_data' => 'data:image/png;base64,'.base64_encode(ob_get_clean())];
    }

    public function test_step_two_identifies_the_asset_and_allows_only_explicit_consent(): void
    {
        $record = $this->pending();
        $url = '/eula/sign/'.$record->token;
        $asset = $record->checkoutable;
        $this->post("$url/validate", self::IDENTITY)->assertRedirect("$url/eula");
        $this->get("$url/eula")->assertOk()->assertSee($asset->model->name)
            ->assertSee($asset->model->category->name)->assertSee($asset->asset_tag)
            ->assertDontSee('declineBtn')->assertDontSee('Não Concordo');
        $this->post("$url/accept", ['action' => 'decline', 'agree' => 1])->assertSessionHasErrors('action');
        $this->post("$url/accept", ['action' => 'accept'])->assertSessionHasErrors('agree');
        $this->get("$url/signature")->assertRedirect("$url/eula");
        $this->assertTrue($record->refresh()->isPending());
    }

    public function test_the_original_link_returns_the_same_private_pdf_after_expiry_without_resigning(): void
    {
        $record = $this->pending();
        $token = $record->token;
        $url = '/eula/sign/'.$token;
        $this->get($url)->assertViewIs('public.eula.step1');
        $this->post("$url/validate", self::IDENTITY)->assertRedirect("$url/eula");
        $this->get("$url/eula")->assertOk();
        $this->post("$url/accept", ['action' => 'accept', 'agree' => '1'])->assertRedirect("$url/signature");
        $this->get("$url/signature")->assertViewIs('public.eula.step3');
        $this->postJson("$url/finalize", $this->signature())->assertOk()->assertJsonPath('redirect_url', url($url));
        $time = $record->refresh()->accepted_at;
        $this->assertNotNull($time);
        $this->assertNotEmpty($record->stored_eula);
        $this->get($url)->assertSee('Termo já assinado')->assertSee("$url/pdf");
        $pdf = $this->get("$url/pdf")->assertOk()->assertDownload()->streamedContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString('/Subtype /Image', $pdf);

        $this->travel(90)->days();
        $this->flushSession();
        $this->get($url)->assertSee('Termo já assinado')->assertDontSee(self::IDENTITY['cpf']);
        $this->get("/eula/success/$token")->assertSee('Termo já assinado');
        $this->get("$url/pdf")->assertForbidden();
        $this->post("$url/validate", ['full_name' => 'Outra Pessoa', 'cpf' => self::IDENTITY['cpf']]);
        $this->get("$url/pdf")->assertForbidden();
        $this->post("$url/validate", self::IDENTITY)->assertRedirect($url);
        $this->assertSame($pdf, $this->get("$url/pdf")->assertOk()->streamedContent());
        $this->postJson("$url/finalize", $this->signature())->assertStatus(400);
        $this->assertTrue($record->refresh()->accepted_at->equalTo($time));
        $this->get('/eula/sign/'.Str::random(64).'/pdf')->assertNotFound();
    }

    public function test_cannot_skip_identity_or_consent_or_sign_expired_requests(): void
    {
        $record = $this->pending();
        $url = '/eula/sign/'.$record->token;
        $this->get("$url/eula")->assertRedirect($url);
        $this->post("$url/accept", ['action' => 'accept', 'agree' => 1])->assertRedirect($url);
        $this->post("$url/validate", self::IDENTITY)->assertRedirect("$url/eula");
        $this->postJson("$url/finalize", $this->signature())->assertForbidden();
        $this->get("$url/pdf")->assertNotFound();
        $this->get('/eula/success/'.$record->token)->assertNotFound();
        $this->travel(2)->days();
        $this->get($url)->assertViewIs('public.eula.error');
        $this->postJson("$url/finalize", $this->signature())->assertStatus(400);
        $this->assertTrue($record->refresh()->isPending());
    }
}
