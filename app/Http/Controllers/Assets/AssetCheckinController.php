<?php

namespace App\Http\Controllers\Assets;

use App\Events\CheckoutableCheckedIn;
use App\Exceptions\AssetMovementRejected;
use App\Helpers\Helper;
use App\Http\Controllers\Controller;
use App\Http\Requests\AssetCheckinRequest;
use App\Http\Traits\MigratesLegacyAssetLocations;
use App\Models\Asset;
use App\Models\User;
use App\Services\AssetAssignmentMovement;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;

class AssetCheckinController extends Controller
{
    use MigratesLegacyAssetLocations;

    /**
     * Returns a view that presents a form to check an asset back into inventory.
     *
     * @author [A. Gianotto] [<snipe@snipe.net>]
     *
     * @param  int  $assetId
     * @param  string  $backto
     *
     * @since [v1.0]
     */
    public function create(Asset $asset, $backto = null): View|RedirectResponse
    {

        $this->authorize('checkin', $asset);

        // This asset is already checked in, redirect
        if (is_null($asset->assignedTo)) {
            return redirect()->route('hardware.index')->with('error', trans('admin/hardware/message.checkin.already_checked_in'));
        }

        if (! $asset->model) {
            return redirect()->route('hardware.show', $asset->id)->with('error', trans('admin/hardware/general.model_invalid_fix'));
        }

        // Invoke the validation to see if the audit will complete successfully
        $asset->setRules($asset->getRules() + $asset->customFieldValidationRules());

        if ($asset->isInvalid()) {
            return redirect()->route('hardware.edit', $asset)->withErrors($asset->getErrors());
        }

        $target_option = match ($asset->assigned_type) {
            'App\Models\Asset' => trans('admin/hardware/form.redirect_to_type', ['type' => trans('general.asset_previous')]),
            'App\Models\Location' => trans('admin/hardware/form.redirect_to_type', ['type' => trans('general.location')]),
            default => trans('admin/hardware/form.redirect_to_type', ['type' => trans('general.user')]),
        };

        return view('hardware/checkin', compact('asset', 'target_option'))
            ->with('item', $asset)
            ->with('statusLabel_list', Helper::statusLabelList())
            ->with('backto', $backto)
            ->with('table_name', 'Assets');
    }

    /**
     * Validate and process the form data to check an asset back into inventory.
     *
     * @author [A. Gianotto] [<snipe@snipe.net>]
     *
     * @param  int  $assetId
     * @param  null  $backto
     *
     * @since [v1.0]
     */
    public function store(AssetCheckinRequest $request, $assetId = null, $backto = null): RedirectResponse
    {
        return AssetAssignmentMovement::transaction(function () use ($request, $assetId) {
            return $this->checkInLocked($request, $assetId);
        });
    }

    private function checkInLocked(AssetCheckinRequest $request, $assetId): RedirectResponse
    {
        if (is_null($asset = Asset::lockForUpdate()->find($assetId))) {
            // Redirect to the asset management page with error
            return redirect()->route('hardware.index')->with('error', trans('admin/hardware/message.does_not_exist'));
        }

        $this->authorize('checkin', $asset);
        AssetAssignmentMovement::assertCheckinAssignment($request, $asset, versionRequired: $asset->assigned_to !== null);
        $before = clone $asset;

        if (is_null($target = $asset->assignedTo)) {
            return redirect()->route('hardware.index')->with('error', trans('admin/hardware/message.checkin.already_checked_in'));
        }

        if (! $asset->model) {
            return redirect()->route('hardware.show', $asset->id)->with('error', trans('admin/hardware/general.model_invalid_fix'));
        }

        $checkin_at = AssetAssignmentMovement::effectiveDate($request, $asset);

        session()->put('checkedInFrom', $target->id);
        session()->put('checkout_to_type', match ($asset->assigned_type) {
            'App\Models\User' => 'user',
            'App\Models\Location' => 'location',
            'App\Models\Asset' => 'asset',
        });

        $asset->expected_checkin = null;
        AssetAssignmentMovement::unlink($asset);
        $asset->accepted = null;
        $asset->name = $request->input('name');

        if ($request->filled('status_id')) {
            $asset->status_id = e($request->input('status_id'));
        }

        $this->migrateLegacyLocations($asset);

        $asset->location_id = $asset->rtd_location_id;

        if ($request->filled('location_id')) {
            Log::debug('NEW Location ID: '.$request->input('location_id'));
            $asset->location_id = $request->input('location_id');

            if ($request->input('update_default_location') == 0) {
                $asset->rtd_location_id = $request->input('location_id');
            }
        }

        $originalValues = $asset->getRawOriginal();

        // Handle last checkin date
        if (($request->filled('checkin_at')) && ($request->input('checkin_at') != date('Y-m-d'))) {
            $originalValues['action_date'] = now()->toDateTimeString();
        }
        $asset->last_checkin = $checkin_at;

        session()->put('redirect_option', $request->input('redirect_option'));

        // Add any custom fields that should be included in the checkout
        $asset->customFieldsForCheckinCheckout('display_checkin');

        if (! $asset->save()) {
            throw new AssetMovementRejected(redirect()->route('hardware.index')
                ->with('error', trans('admin/hardware/message.checkin.error').$asset->getErrors()));
        }

        AssetAssignmentMovement::releaseLicenseSeats($asset);
        AssetAssignmentMovement::recordExit(
            $before,
            $asset,
            $request->user(),
            $request->input('return_reason', 'unlink'),
            $request->boolean('physically_received'),
            $checkin_at
        );
        event(new CheckoutableCheckedIn($asset, $target, $request->user(), $request->input('note'), $checkin_at, $originalValues));

        $response = Helper::getRedirectOption($request, $asset->id, 'Assets')
            ->with('success', trans('admin/hardware/message.checkin.success'));

        if ($target instanceof User && $request->user()->can('view', $asset)) {
            $response->with('asset_return_id', $asset->id);
        }

        return $response;
    }
}
