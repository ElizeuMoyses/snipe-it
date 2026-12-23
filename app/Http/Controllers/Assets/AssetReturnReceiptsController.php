<?php

namespace App\Http\Controllers\Assets;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetReturnReceipt;
use App\Models\User;
use App\Policies\AssetReturnReceiptPolicy;
use App\Services\AssetReturnService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;

class AssetReturnReceiptsController extends Controller
{
    public function __construct(
        private readonly AssetReturnReceiptPolicy $policy,
        private readonly AssetReturnService $service,
    ) {
        parent::__construct();
    }

    public function forAsset(Request $request, Asset $asset): View
    {
        $receipts = $this->managementQuery($request);
        $this->authorize('view', $asset);

        return $this->listing(
            $receipts->where('asset_id', $asset->id),
            $asset->asset_tag,
            route('hardware.show', $asset),
            showEmployee: true,
        );
    }

    public function forUser(Request $request, User $user): View
    {
        $receipts = $this->managementQuery($request);
        $this->authorize('view', $user);

        return $this->listing(
            $receipts->where('user_id', $user->id),
            $user->display_name,
            route('users.show', $user),
        );
    }

    public function mine(Request $request): View
    {
        return $this->listing(
            AssetReturnReceipt::query()->where('user_id', $request->user()->id),
            portal: true,
        );
    }

    public function show(Request $request, string $receipt): Response
    {
        return $this->pdf($this->findReceipt($this->managementQuery($request), $receipt), 'inline');
    }

    public function download(Request $request, string $receipt): Response
    {
        return $this->pdf($this->findReceipt($this->managementQuery($request), $receipt), 'attachment');
    }

    public function showMine(Request $request, string $receipt): Response
    {
        return $this->pdf($this->ownedReceipt($request, $receipt), 'inline');
    }

    public function downloadMine(Request $request, string $receipt): Response
    {
        return $this->pdf($this->ownedReceipt($request, $receipt), 'attachment');
    }

    public function retry(Request $request, string $receipt): RedirectResponse
    {
        $record = $this->findReceipt($this->managementQuery($request), $receipt);

        if ($this->service->generate($record)) {
            return back()->with('success', trans('asset_returns.generated'));
        }

        $record->refresh();
        $message = $record->status === 'ready' || $record->pdf_sha256 !== null
            ? 'asset_returns.backup_required'
            : 'asset_returns.generation_failed';

        return back()->with('error', trans($message));
    }

    public function verify(string $token): Response
    {
        $this->disableDebugbar();

        $receipt = AssetReturnReceipt::query()->where('verification_token', $token)
            ->first(['id', 'protocol', 'status', 'pdf_sha256']);
        abort_if($receipt === null, 404);
        $status = $this->service->documentStatuses(collect([$receipt]))[$receipt->id];

        return response()->view('asset-returns.verify', [
            'protocol' => $receipt->protocol,
            'status' => $status,
            'hash' => $status === 'ready' ? $receipt->pdf_sha256 : null,
        ])->header('Cache-Control', 'no-store');
    }

    private function managementQuery(Request $request): Builder
    {
        $this->authorize('manage', AssetReturnReceipt::class);

        return $this->policy->forManagement($request->user(), AssetReturnReceipt::query());
    }

    private function ownedReceipt(Request $request, string $id): AssetReturnReceipt
    {
        return $this->findReceipt(AssetReturnReceipt::query()->where('user_id', $request->user()->id), $id);
    }

    private function findReceipt(Builder $query, string $id): AssetReturnReceipt
    {
        $receipt = $query->find($id);
        abort_if($receipt === null, 404);

        return $receipt;
    }

    private function listing(
        Builder $query,
        ?string $context = null,
        ?string $backUrl = null,
        bool $showEmployee = false,
        bool $portal = false,
    ): View {
        $receipts = $query->orderByDesc('effective_at')->orderByDesc('id')->simplePaginate(25);

        return view('asset-returns.index', [
            'receipts' => $receipts,
            'documentStatuses' => $this->service->documentStatuses($receipts->getCollection()),
            'context' => $context,
            'backUrl' => $backUrl,
            'showEmployee' => $showEmployee,
            'portal' => $portal,
        ]);
    }

    private function pdf(AssetReturnReceipt $receipt, string $disposition): Response
    {
        try {
            $bytes = $this->service->bytes($receipt);
        } catch (RuntimeException) {
            abort(404, trans('asset_returns.pdf_unavailable'));
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $disposition,
                'comprovante-'.$receipt->protocol.'.pdf',
            ),
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
