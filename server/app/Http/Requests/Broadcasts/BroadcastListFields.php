<?php

declare(strict_types=1);

namespace App\Http\Requests\Broadcasts;

use App\Enums\Broadcasts\BroadcastState;
use Illuminate\Validation\Rule;

/**
 * The field that says which broadcasts the list keeps (MSG-4, ADM-1): only those of one status,
 * if wanted.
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
            'state' => ['sometimes', Rule::enum(BroadcastState::class)],
        ];
    }

    /**
     * Only broadcasts that stand so; null for all.
     */
    public function state(): ?BroadcastState
    {
        $status = $this->validated('state');

        return is_string($status) ? BroadcastState::from($status) : null;
    }
}
