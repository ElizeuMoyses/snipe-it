<?php

namespace App\Services;

use App\Events\CheckoutableCheckedIn;
use App\Exceptions\AssetMovementRejected;
use App\Models\Asset;
use App\Models\AssetReturnReceipt;
use App\Models\CheckoutAcceptance;
use App\Models\User;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AssetAssignmentMovement
{
    public static function transaction(Closure $operation): mixed
    {
        try {
            return DB::transaction($operation);
        } catch (AssetMovementRejected $exception) {
            return $exception->result;
        }
    }

    public static function requestRules(): array
    {
        return [
            'checkin_at' => ['nullable', 'date_format:Y-m-d,Y-m-d H:i:s'],
            'return_reason' => ['sometimes', 'required', Rule::in(array_keys(AssetReturnReceipt::MANUAL_REASONS))],
            'physically_received' => ['sometimes', 'required', 'boolean'],
            'assignment_version' => ['sometimes', 'required', 'string', 'size:64'],
        ];
    }

    public static function effectiveDate(Request $request, Asset $asset): string
    {
        $now = now();
        $date = $request->input('checkin_at');
        if (! $date || $date === $now->toDateString()) {
            $date = $now->toDateTimeString();
        }

        self::assertEffectiveDate($date, $asset, 'checkin_at');

        return $date;
    }

    public static function assertEffectiveDate(string $date, Asset $asset, string $field): void
    {
        $effectiveAt = Carbon::parse($date);
        if ($effectiveAt->isFuture()) {
            throw ValidationException::withMessages([$field => trans('asset_returns.future_checkin')]);
        }

        if ($asset->last_checkout) {
            $checkoutAt = Carbon::parse($asset->last_checkout);
            if (strlen($date) === 10) {
                $checkoutAt->startOfDay();
            }
            if ($effectiveAt->isBefore($checkoutAt)) {
                throw ValidationException::withMessages([$field => trans('asset_returns.checkin_before_checkout')]);
            }
        }
    }

    public static function assertCheckinAssignment(Request $request, Asset $lockedAsset, bool $versionRequired = false): void
    {
        $received = $request->boolean('physically_received');
        self::assertCurrentVersion($request, $lockedAsset, $versionRequired || $received);

        if ($received && $lockedAsset->assigned_type !== User::class) {
            throw ValidationException::withMessages(['physically_received' => trans('asset_returns.receipt_requires_user')]);
        }
    }

    public static function assertCurrentVersion(Request $request, Asset $lockedAsset, bool $required = false): void
    {
        $version = $request->input('assignment_version');
        if ($required && $version === null) {
            throw ValidationException::withMessages(['assignment_version' => trans('asset_returns.assignment_version_required')]);
        }
        if ($version !== null && (! is_string($version) || ! hash_equals(app(AssetReturnService::class)->version($lockedAsset), $version))) {
            throw ValidationException::withMessages(['assignment_version' => trans('asset_returns.assignment_changed')]);
        }
    }

    public static function sameAssignment(Asset $before, Asset $after): bool
    {
        return $before->assigned_type === $after->assigned_type
            && (string) $before->assigned_to === (string) $after->assigned_to;
    }

    public static function recordExit(
        Asset $before,
        Asset $after,
        ?User $actor,
        string $reason,
        bool $received = false,
        ?string $effectiveAt = null
    ): void {
        if ($before->assigned_type === User::class && $before->assigned_to && ! self::sameAssignment($before, $after)) {
            CheckoutAcceptance::cancelPendingFor($before, (int) $before->assigned_to);
            if ($before->assignedTo instanceof User) {
                app(AssetReturnService::class)->record($before, $actor, $reason, $received, $effectiveAt);
            }
        }
    }

    public static function unlink(Asset $asset): void
    {
        $asset->assignedTo()->disassociate();
        $asset->unsetRelation('assignedTo');
    }

    public static function deleteAsset(Asset $asset, User $actor): bool
    {
        $before = clone $asset;
        $target = $asset->assignedTo;
        $checkinAt = now()->toDateTimeString();

        if ($asset->assigned_to || $asset->assigned_type) {
            $updated = DB::table('assets')->where('id', $asset->getKey())->update([
                'assigned_to' => null,
                'assigned_type' => null,
            ]);
            if ($updated !== 1) {
                return false;
            }

            self::unlink($asset);
        }

        if ($target) {
            // The existing check-in log updates the counter on the active asset.
            event(new CheckoutableCheckedIn($asset, $target, $actor, 'Checkin on delete', $checkinAt, $before->getRawOriginal()));
        }

        if (! $asset->delete()) {
            return false;
        }

        self::recordExit($before, $asset, $actor, 'deletion', effectiveAt: $checkinAt);

        return true;
    }

    public static function releaseLicenseSeats(Asset $asset): void
    {
        foreach ($asset->licenseseats as $seat) {
            if (! $seat->update(['assigned_to' => null])) {
                throw new RuntimeException('The asset license assignment could not be released.');
            }
        }
    }
}
