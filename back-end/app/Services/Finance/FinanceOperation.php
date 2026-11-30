<?php

namespace App\Services\Finance;

use App\Models\Finance\FinanceModel;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class FinanceOperation
{
    public function __construct(private FinanceAccess $access, private FinanceAudit $audit) {}

    // Call inside the creation transaction. Locking the actor serializes retries even across branches.
    public function replay(FinanceModel $record, User $actor, array $data, ?UploadedFile $file = null): ?FinanceModel
    {
        $key = $data['creation_key'] ?? null;
        if ($key === null) {
            return null;
        }
        $payload = Arr::except($data, ['creation_key', 'confirm_similar', 'attachment']);
        ksort($payload);
        $hash = hash('sha256', json_encode([$payload, $file ? hash_file('sha256', $file->getPathname()) : null], JSON_THROW_ON_ERROR));
        User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
        $existing = $record->newQuery()->where('created_by', $actor->id)->where('creation_key', $key)->lockForUpdate()->first();
        if ($existing) {
            $this->access->scope($record->newQuery(), $actor)->whereKey($existing->id)->firstOrFail();
            abort_unless(hash_equals($existing->creation_hash, $hash), 409, 'مفتاح العملية مستخدم لبيانات مختلفة.');

            return $existing;
        }
        $record->creation_key = $key;
        $record->creation_hash = $hash;

        return null;
    }

    public function cancel(User $actor, string $model, string $kind, string $uuid, int $version, string $reason): FinanceModel
    {
        return DB::transaction(function () use ($actor, $model, $kind, $uuid, $version, $reason): FinanceModel {
            $record = $this->access->scope($model::query(), $actor)->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            if ($record->cancelled_at !== null) {
                return $record;
            }
            abort_unless($record->version === $version, 409, 'تغيّر السجل. أعد تحميله قبل الإلغاء.');
            $old = $this->audit->snapshot($record);
            $record->forceFill(['cancelled_at' => now(), 'version' => $version + 1])->save();
            $this->audit->record($actor, $kind.'.cancel', $record, $old, $reason);

            return $record;
        }, 3);
    }
}
