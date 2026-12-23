<?php

namespace App\Services;

use App\Events\CheckoutableCheckedIn;
use App\Exceptions\AssetMovementRejected;
use App\Models\Asset;
use App\Models\AssetReturnReceipt;
use App\Models\CheckoutAcceptance;
use App\Models\User;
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
            'assignment_version' => ['sometimes', 'required', 'string', 'max:255'],
        ];
    }

    public static function effectiveDate(Request $request): string
    {
        $now = now();
        $date = $request->input('checkin_at');

        return ! $date || $date === $now->toDateString() ? $now->toDateTimeString() : $date;
    }

    public static function assertCurrentVersion(Request $request, Asset $lockedAsset): void
    {
        if ($request->filled('assignment_version')
            && ! hash_equals(app(AssetReturnService::class)->version($lockedAsset), $request->input('assignment_version'))) {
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
            app(AssetReturnService::class)->record($before, $actor, $reason, $received, $effectiveAt);
            self::releasePendingAcceptances($before, (int) $before->assigned_to);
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

    public static function releaseCheckoutReferences(Asset $asset): void
    {
        foreach ($asset->licenseseats as $seat) {
            if (! $seat->update(['assigned_to' => null])) {
                throw new RuntimeException('The asset license assignment could not be released.');
            }
        }

        self::releasePendingAcceptances($asset);
    }

    private static function releasePendingAcceptances(Asset $asset, ?int $holderId = null): void
    {
        // Completed acceptance terms remain available in the asset history.
        $pending = CheckoutAcceptance::pending()
            ->where('checkoutable_type', $asset->getMorphClass())
            ->where('checkoutable_id', $asset->getKey())
            ->when($holderId, fn ($query) => $query->where('assigned_to_id', $holderId))
            ->lockForUpdate()
            ->get();

        foreach ($pending as $acceptance) {
            if (! $acceptance->delete()) {
                throw new RuntimeException('The pending asset acceptance could not be removed.');
            }
        }
    }
}
