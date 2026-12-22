<?php

namespace App\Observers;

use App\Models\Actionlog;
use App\Models\License;

class LicenseObserver
{
    /**
     * Listen to the User created event.
     *
     * @return void
     */
    public function updated(License $license)
    {
        $changes = [];
        foreach (array_diff_key($license->getChanges(), array_flip(['serial', 'updated_at'])) as $field => $value) {
            $original = $license->getRawOriginal($field);
            $changes[$field] = $field === 'notes'
                ? ['old' => $this->notePreview($original), 'new' => $this->notePreview($value)]
                : ['old' => $original, 'new' => $value];
        }

        $logAction = new Actionlog;
        $logAction->item_type = License::class;
        $logAction->item_id = $license->id;
        $logAction->created_at = date('Y-m-d H:i:s');
        $logAction->created_by = auth()->id();
        $logAction->log_meta = $changes ? json_encode($changes) : null;
        $logAction->logaction('update');
    }

    private function notePreview(?string $note): ?string
    {
        // Leave room for both values and JSON escaping in action_logs.log_meta (TEXT).
        return $note !== null && strlen($note) > 4000 ? mb_strcut($note, 0, 4000, 'UTF-8').'…' : $note;
    }

    /**
     * Listen to the License created event when
     * a new license is created.
     *
     * @return void
     */
    public function created(License $license)
    {
        $logAction = new Actionlog;
        $logAction->item_type = License::class;
        $logAction->item_id = $license->id;
        $logAction->created_at = date('Y-m-d H:i:s');
        $logAction->created_by = auth()->id();
        if ($license->imported) {
            $logAction->setActionSource('importer');
        }
        $logAction->logaction('create');
    }

    /**
     * Listen to the License deleting event.
     *
     * @return void
     */
    public function deleting(License $license)
    {
        $logAction = new Actionlog;
        $logAction->item_type = License::class;
        $logAction->item_id = $license->id;
        $logAction->created_at = date('Y-m-d H:i:s');
        $logAction->created_by = auth()->id();
        $logAction->logaction('delete');
    }
}
