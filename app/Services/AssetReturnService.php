<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\AssetReturnReceipt;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class AssetReturnService
{
    public function version(Asset $asset): string
    {
        // A new checkout can have the same owner and date as the previous one.
        // Database counters default to zero and may be missing on a freshly inserted model.
        return hash('sha256', json_encode([
            (int) $asset->getRawOriginal('id'),
            (string) $asset->getRawOriginal('assigned_type'),
            (int) $asset->getRawOriginal('assigned_to'),
            (int) $asset->getRawOriginal('checkout_counter'),
            (int) $asset->getRawOriginal('checkin_counter'),
            (string) $asset->getRawOriginal('last_checkout'),
            (string) $asset->getRawOriginal('last_checkin'),
            (string) $asset->getRawOriginal('updated_at'),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Called inside the movement transaction with the locked pre-change asset.
     * Neither logs (which can be imported) nor a check-in event prove that it was saved.
     */
    public function record(Asset $before, ?User $actor, string $reason, bool $received = false, ?string $effectiveAt = null): ?AssetReturnReceipt
    {
        if ($before->assigned_type !== User::class || ! $before->assigned_to) {
            return null;
        }

        $version = $this->version($before);
        $existing = AssetReturnReceipt::where('assignment_version', $version)->first();
        if ($existing) {
            return $existing;
        }

        $person = $before->assignedTo;
        $token = bin2hex(random_bytes(32));
        $now = now();
        $reason = array_key_exists($reason, AssetReturnReceipt::REASONS) ? $reason : 'unlink';
        $receipt = AssetReturnReceipt::create([
            'asset_id' => $before->getKey(),
            'user_id' => $before->assigned_to,
            'created_by' => $actor?->getKey(),
            'company_id' => $before->company_id,
            'user_company_id' => $person?->company_id,
            'assignment_version' => $version,
            'protocol' => 'TD-'.$now->year.'-'.strtoupper(bin2hex(random_bytes(6))),
            'verification_token' => $token,
            'reason' => $reason,
            'physically_received' => $received,
            'effective_at' => $effectiveAt ? Carbon::parse($effectiveAt)->setTimezone(config('app.timezone')) : $now,
            'created_at' => $now,
            'status' => 'pending',
            'snapshot' => [
                'date_only' => $effectiveAt !== null && strlen($effectiveAt) === 10,
                'site_name' => Setting::getSettings()->site_name,
                'company' => $person?->company?->name ?? $before->company?->name,
                'employee' => $person?->full_name ?? 'Cadastro #'.$before->assigned_to,
                'employee_number' => $person?->employee_num,
                'asset_tag' => $before->asset_tag,
                'asset_name' => $before->name,
                'model' => $before->model?->name,
                'manufacturer' => $before->model?->manufacturer?->name,
                'serial' => $before->serial,
                'operator' => $actor?->full_name ?? 'Sistema',
                'reason_label' => AssetReturnReceipt::REASONS[$reason],
                // Use the configured origin, never the Host header from a request.
                'verification_url' => rtrim(config('app.url'), '/').route('asset-returns.verify', ['token' => $token], false),
            ],
        ]);

        DB::afterCommit(fn () => $this->generate($receipt));

        return $receipt;
    }

    public function generate(AssetReturnReceipt $receipt): bool
    {
        try {
            return DB::transaction(function () use ($receipt) {
                $locked = AssetReturnReceipt::lockForUpdate()->findOrFail($receipt->getKey());
                if ($locked->status === 'ready' || $locked->pdf_sha256 !== null) {
                    return $this->verifiedBytes($locked, $this->encodedDocument($locked)) !== null;
                }

                $pdf = app(AssetReturnPdf::class)->render($locked);
                if (! $this->isPdf($pdf)) {
                    throw new RuntimeException('Invalid document');
                }

                DB::table('asset_return_documents')->insert([
                    'receipt_id' => $locked->id,
                    'pdf_base64' => base64_encode($pdf),
                ]);
                if (! $locked->update(['status' => 'ready', 'pdf_sha256' => hash('sha256', $pdf)])) {
                    throw new RuntimeException('Cannot mark the return receipt as ready');
                }

                return true;
            });
        } catch (Throwable $e) {
            // The movement is already committed. Never ask the operator to check it in again.
            Log::error('Asset return PDF generation failed', [
                'receipt_id' => $receipt->getKey(), 'exception' => get_class($e),
            ]);
            try {
                AssetReturnReceipt::whereKey($receipt->getKey())->where('status', 'pending')->update(['status' => 'failed']);
            } catch (Throwable $failure) {
                // Pending receipts can also be retried after a storage outage.
                Log::error('Cannot mark asset return PDF as failed', ['receipt_id' => $receipt->getKey()]);
            }

            return false;
        }
    }

    public function bytes(AssetReturnReceipt $receipt): string
    {
        $pdf = $this->verifiedBytes($receipt, $this->encodedDocument($receipt));
        if ($pdf === null) {
            throw new RuntimeException('Comprovante indisponível.');
        }

        return $pdf;
    }

    public function documentStatuses(Collection $receipts): array
    {
        $readyIds = $receipts->where('status', 'ready')->pluck('id');
        $documents = $readyIds->isEmpty() ? collect() : DB::table('asset_return_documents')
            ->whereIn('receipt_id', $readyIds)->pluck('pdf_base64', 'receipt_id');

        return $receipts->mapWithKeys(function (AssetReturnReceipt $receipt) use ($documents) {
            $status = $receipt->status;
            if ($status === 'ready' && $this->verifiedBytes($receipt, $documents->get($receipt->id)) === null) {
                $status = 'unavailable';
            }

            return [$receipt->id => $status];
        })->all();
    }

    public function restoreOriginal(string $protocol, string $pdf): bool
    {
        return DB::transaction(function () use ($protocol, $pdf) {
            $receipt = AssetReturnReceipt::where('protocol', $protocol)->lockForUpdate()->first();
            if (! $receipt || ! $this->matchesOriginal($receipt, $pdf)) {
                return false;
            }

            $document = DB::table('asset_return_documents')->where('receipt_id', $receipt->id);
            if ($this->verifiedBytes($receipt, $document->lockForUpdate()->value('pdf_base64')) === null) {
                DB::table('asset_return_documents')->upsert([
                    'receipt_id' => $receipt->id,
                    'pdf_base64' => base64_encode($pdf),
                ], ['receipt_id'], ['pdf_base64']);
            }

            return true;
        });
    }

    private function encodedDocument(AssetReturnReceipt $receipt): ?string
    {
        return DB::table('asset_return_documents')->where('receipt_id', $receipt->id)->value('pdf_base64');
    }

    private function verifiedBytes(AssetReturnReceipt $receipt, ?string $encoded): ?string
    {
        $pdf = $encoded === null ? false : base64_decode($encoded, true);

        return $pdf !== false && $this->matchesOriginal($receipt, $pdf) ? $pdf : null;
    }

    private function matchesOriginal(AssetReturnReceipt $receipt, string $pdf): bool
    {
        return $receipt->status === 'ready'
            && $receipt->pdf_sha256 !== null
            && $this->isPdf($pdf)
            && hash_equals($receipt->pdf_sha256, hash('sha256', $pdf));
    }

    private function isPdf(string $pdf): bool
    {
        return str_starts_with($pdf, '%PDF-') && str_ends_with(rtrim($pdf), '%%EOF');
    }
}
