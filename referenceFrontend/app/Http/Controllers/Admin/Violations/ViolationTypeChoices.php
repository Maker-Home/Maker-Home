<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\ViolationType;
use App\ApiClient\ViolationTypeList;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\RecordChoices;
use Illuminate\Container\Attributes\Scoped;

/**
 * The violation types not retired (docs/design.md VIO-1, listViolationTypes), up to the largest page the API
 * gives, asked only of a person who may see the types: the choices of the Violations list's Type filter and of
 * Record violation's Type, which offers no retired type.
 */
#[Scoped]
final class ViolationTypeChoices implements RecordChoices
{
    /** The most types offered: the largest page the API gives. */
    private const int TYPES = 200;

    /** Whether the read has been asked in this request. */
    private bool $askedOnce = false;

    /** @var ?PendingCall<ViolationTypeList> The read asked; null until it is, or where the person may not make it. */
    private ?PendingCall $asked = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $access,
    ) {}

    /**
     * Ask for the read the choices are made of, in the request's pool, once, where the person may make it.
     */
    #[\Override]
    public function ask(): void
    {
        if ($this->askedOnce) {
            return;
        }
        $this->askedOnce = true;
        if ($this->access->mayCall('listViolationTypes')) {
            $this->asked = $this->pool->listViolationTypes(limit: self::TYPES);
        }
    }

    /**
     * The types, each name by its id.
     *
     * @return ?array<string, string> Null where the person may not see the types, or the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        $choices = [];
        foreach ($this->types() ?? [] as $type) {
            $choices[$type->id] = $type->name;
        }

        return $this->types() === null ? null : $choices;
    }

    /**
     * The types themselves, for a form that starts from a type's usual consequence.
     *
     * @return ?list<ViolationType> Null where the person may not see the types, or the API refused.
     */
    public function types(): ?array
    {
        $this->ask();
        $types = $this->asked?->answer();

        return $types instanceof ViolationTypeList ? $types->items : null;
    }
}
