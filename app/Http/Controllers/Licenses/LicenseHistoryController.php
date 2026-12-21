<?php

namespace App\Http\Controllers\Licenses;

use App\Enums\ActionType;
use App\Http\Controllers\Controller;
use App\Models\Actionlog;
use App\Models\License;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class LicenseHistoryController extends Controller
{
    public function storeComment(Request $request, License $license): RedirectResponse
    {
        return $this->store($request, $license, ActionType::NoteAdded, 'comment');
    }

    public function storeAudit(Request $request, License $license): RedirectResponse
    {
        return $this->store($request, $license, ActionType::Audit, 'audit');
    }

    private function store(Request $request, License $license, ActionType $action, string $form): RedirectResponse
    {
        $this->authorize('view', $license);
        $this->authorize('update', $license);

        $redirect = redirect()->route('licenses.show', $license)->withFragment('history');
        $validator = validator($request->only('note'), ['note' => 'required|string|max:10000'], [], [
            'note' => mb_strtolower(trans('general.notes')),
        ]);

        if ($validator->fails()) {
            return $redirect->withErrors($validator, $form)->withInput([
                'note' => is_string($request->input('note')) ? $request->input('note') : '',
            ]);
        }

        $event = new Actionlog([
            'created_by' => $request->user()->id,
            'note' => $validator->validated()['note'],
        ]);
        $event->item()->associate($license);

        if (! $event->logaction($action)) {
            return $redirect->with('error', trans('admin/licenses/message.history.failed'));
        }

        return $redirect->with('success', trans("admin/licenses/message.history.{$form}_saved"));
    }
}
