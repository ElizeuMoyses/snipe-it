<?php

namespace App\Policies;

use App\Models\Asset;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class AssetReturnReceiptPolicy
{
    public function manage(User $user): bool
    {
        return $user->can('checkin', Asset::class);
    }

    public function forManagement(User $user, Builder $query): Builder
    {
        if (Setting::getSettings()?->full_multiple_companies_support == 1 && ! $user->isSuperUser()) {
            $query->where('company_id', $user->company_id)
                ->where('user_company_id', $user->company_id);
        }

        return $query;
    }
}
