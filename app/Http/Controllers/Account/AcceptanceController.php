<?php

namespace App\Http\Controllers\Account;

use App\Events\CheckoutAccepted;
use App\Events\CheckoutDeclined;
use App\Http\Controllers\Controller;
use App\Http\Controllers\SettingsController;
use App\Mail\CheckoutAcceptanceResponseMail;
use App\Models\Accessory;
use App\Models\Asset;
use App\Models\CheckoutAcceptance;
use App\Models\Company;
use App\Models\Component;
use App\Models\Consumable;
use App\Models\LicenseSeat;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\AcceptanceAssetAcceptedNotification;
use App\Notifications\AcceptanceAssetAcceptedToUserNotification;
use App\Notifications\AcceptanceAssetDeclinedNotification;
use App\Notifications\AcceptanceItemAcceptedNotification;
use App\Notifications\AcceptanceItemDeclinedNotification;
use App\Services\CheckoutAcceptanceFiles;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use TCPDF;
use Throwable;

class AcceptanceController extends Controller
{
    public function index(): View
    {
        $acceptances = CheckoutAcceptance::forUser(auth()->user())->pending()->get();

        return view('account/accept.index', compact('acceptances'));
    }

    public function create($id): View|RedirectResponse
    {
        $acceptance = CheckoutAcceptance::find($id);

        if ($error = $this->responseError($acceptance, auth()->user(), 'general.error_user_company')) {
            return redirect()->route('account.accept')->with('error', $error);
        }

        return view('account/accept.create', compact('acceptance'));
    }

    public function store(Request $request, $id): RedirectResponse
    {
        $initial = CheckoutAcceptance::find($id);
        $user = $request->user();
        $files = new CheckoutAcceptanceFiles();

        try {
            $result = DB::transaction(function () use ($initial, $user, $request, $files) {
                $acceptance = $initial?->lockForResponse();
                if ($error = $this->responseError($acceptance, $user, 'general.insufficient_permissions')) {
                    return redirect()->route('account.accept')->with('error', $error);
                }

                $response = $request->input('asset_acceptance');
                if (! in_array($response, ['accepted', 'declined'], true)) {
                    return redirect()->back()->with('error', trans('admin/users/message.error.accept_or_decline'));
                }

                $image = null;
                if (Setting::getSettings()->require_accept_signature == '1') {
                    $image = CheckoutAcceptanceFiles::signatureImage($request->input('signature_output'));
                    if ($image === null) {
                        return redirect()->back()->with('error', trans('general.shitty_browser'));
                    }
                }

                $item = $acceptance->checkoutable;
                $view = match (true) {
                    $item instanceof Asset => 'account.accept.accept-asset-eula',
                    $item instanceof Accessory => 'account.accept.accept-accessory-eula',
                    $item instanceof LicenseSeat => 'account.accept.accept-license-eula',
                    $item instanceof Component => 'account.accept.accept-component-eula',
                    $item instanceof Consumable => 'account.accept.accept-consumable-eula',
                    default => null,
                };
                $model = match (true) {
                    $item instanceof Asset => $item->model,
                    $item instanceof LicenseSeat => $item->license,
                    default => $item,
                };
                if (! $model || ! $view) {
                    return redirect()->back()->with('error', trans('admin/models/message.does_not_exist'));
                }

                $fileId = $acceptance->id.'-'.Str::uuid();
                $signature = $image === null ? '' : 'siglog-'.$fileId.'.png';
                $branding = SettingsController::getPDFBranding();
                $date = now()->toDateString();
                $data = [
                    'item_tag' => $item->asset_tag,
                    'item_model' => $model->name,
                    'item_serial' => $item->serial,
                    'item_status' => $item->assetstatus?->name,
                    'note' => $request->input('note'),
                    'assigned_to' => $acceptance->assignedTo->present()->fullName,
                    'company_name' => $branding->site_name,
                    'date_settings' => $branding->date_display_format,
                ];

                if ($signature !== '') {
                    $files->write('private_uploads/signatures/'.$signature, $image);
                }

                if ($response === 'accepted') {
                    $logo = $branding->acceptance_pdf_logo ?? $branding->logo;
                    $data += [
                        'eula' => $item->getEula(),
                        'check_out_date' => $acceptance->created_at?->toDateString(),
                        'accepted_date' => $date,
                        'signature' => $image === null ? null : 'data:image/png;base64,'.base64_encode($image),
                        'logo' => $logo === null ? '' : public_path('uploads/'.$logo),
                        'admin' => $user->present()->fullName,
                        'file' => 'accepted-eula-'.$fileId.'.pdf',
                    ];
                    $files->write('private_uploads/eula-pdfs/'.$data['file'], $this->renderAcceptancePdf($view, $data));
                    $acceptance->accept($signature, $data['eula'], $data['file'], $data['note']);
                    event(new CheckoutAccepted($acceptance));
                } else {
                    $data['declined_date'] = $date;
                    $acceptance->decline($signature, $data['note']);
                    event(new CheckoutDeclined($acceptance));
                }

                return [$acceptance, $data, $response];
            });
        } catch (Throwable $error) {
            $files->discard();
            report($error);

            return redirect()->back()->with('error', trans('general.something_went_wrong'));
        }

        if ($result instanceof RedirectResponse) {
            return $result;
        }

        [$acceptance, $data, $response] = $result;
        $this->notifyResponse($acceptance, $data, $response === 'accepted', $request->boolean('send_copy'));

        return redirect()->route('account.accept')->with('success', trans('admin/users/message.'.$response));
    }

    private function responseError(?CheckoutAcceptance $acceptance, User $user, string $companyError): ?string
    {
        if (! $acceptance) {
            return trans('admin/hardware/message.does_not_exist');
        }

        if (! $acceptance->isPending()) {
            return trans('admin/users/message.error.asset_already_accepted');
        }

        if (! $acceptance->isCheckedOutTo($user) || ! $acceptance->hasCurrentCheckout()) {
            return trans('admin/users/message.error.incorrect_user_accepted');
        }

        if (! Company::isCurrentUserHasAccess($acceptance->checkoutable)) {
            return trans($companyError);
        }

        return null;
    }

    private function notifyResponse(CheckoutAcceptance $acceptance, array $data, bool $accepted, bool $sendCopy): void
    {
        $item = $acceptance->checkoutable;
        $assignee = $acceptance->assignedTo;
        $itemData = $data + ['item_name' => $item->name, 'qty' => $acceptance->qty];

        if ($accepted && $sendCopy && $assignee->email) {
            try {
                $assignee->notify((new AcceptanceAssetAcceptedToUserNotification($data))->locale($assignee->locale));
            } catch (Throwable $error) {
                Log::warning($error);
            }
        }

        try {
            if ($accepted) {
                $notification = $item instanceof Asset
                    ? new AcceptanceAssetAcceptedNotification($data)
                    : new AcceptanceItemAcceptedNotification($itemData);
                $notification->locale(Setting::getSettings()->locale);
            } else {
                $notification = $item instanceof Asset
                    ? new AcceptanceAssetDeclinedNotification($data)
                    : new AcceptanceItemDeclinedNotification($itemData);
            }
            $acceptance->notify($notification);
        } catch (Throwable $error) {
            Log::warning($error);
        }

        if ($acceptance->alert_on_response_id) {
            try {
                $recipient = User::find($acceptance->alert_on_response_id);
                if ($recipient) {
                    Mail::to($recipient)->send(new CheckoutAcceptanceResponseMail($acceptance, $recipient, $accepted));
                }
            } catch (Throwable $error) {
                Log::warning($error);
            }
        }
    }

    private function renderAcceptancePdf(string $view, array $data): string
    {
        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetFont('dejavusans', '', 10);
        $pdf->AddPage();
        $pdf->writeHTML(view($view, $data)->render(), true, false, true, false, '');

        return $pdf->Output('', 'S');
    }
}
