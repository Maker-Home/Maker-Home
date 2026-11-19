<?php

declare(strict_types=1);

namespace App\Http\Requests\System;

use App\Enums\MigrationState;
use App\Enums\MigrationStepsState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing the database's migrations (docs/design.md ADM-17): those in one state, or whose
 * deferred steps stand one way, a page at a time.
 */
#[Describes('Only migrations in this state.', field: 'state')]
#[Describes('Only migrations whose deferred steps stand so.', field: 'stepsState')]
#[Filter('state')]
#[Filter('stepsState')]
final class ListMigrationsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The fields.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'state' => ['sometimes', Rule::enum(MigrationState::class)],
            'stepsState' => ['sometimes', Rule::enum(MigrationStepsState::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only migrations in this state; null for every one.
     */
    public function state(): ?MigrationState
    {
        $state = $this->validated('state');

        return is_string($state) ? MigrationState::from($state) : null;
    }

    /**
     * Only migrations whose deferred steps stand so; null for every one.
     */
    public function stepsState(): ?MigrationStepsState
    {
        $state = $this->validated('stepsState');

        return is_string($state) ? MigrationStepsState::from($state) : null;
    }
}
