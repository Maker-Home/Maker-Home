<?php

declare(strict_types=1);

namespace App\Http\Requests\Broadcasts;

use App\Enums\Broadcasts\BroadcastStatus;
use Illuminate\Validation\Rule;

/**
 * The field that says which broadcasts the list keeps (docs/design.md MSG-4, ADM-1): only those of one status,
 * if wanted, as the list and a broadcast's place in it both read it.
 */
trait BroadcastListFields
{
    /**
     * The rule of the filter.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'status' => ['sometimes', Rule::enum(BroadcastStatus::class)],
        ];
    }

    /**
     * Only broadcasts that stand so; null for all.
     */
    public function status(): ?BroadcastStatus
    {
        $status = $this->validated('status');

        return is_string($status) ? BroadcastStatus::from($status) : null;
    }
}
