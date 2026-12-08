<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\ToolList;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\RecordChoices;
use Illuminate\Container\Attributes\Scoped;

/**
 * The tools not retired (docs/design.md ACC-29, listTools), up to the largest page the API gives, asked only
 * of a person who may see tools: the choices of the Violations list's Tool filter and of the Where of a
 * violation's form.
 */
#[Scoped]
final class ToolChoices implements RecordChoices
{
    /** The most tools offered: the largest page the API gives. */
    private const int TOOLS = 200;

    /** Whether the read has been asked in this request. */
    private bool $askedOnce = false;

    /** @var ?PendingCall<ToolList> The read asked; null until it is, or where the person may not make it. */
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
        if ($this->access->mayCall('listTools')) {
            $this->asked = $this->pool->listTools(limit: self::TOOLS);
        }
    }

    /**
     * The tools, each name by its id.
     *
     * @return ?array<string, string> Null where the person may not see tools, or the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        $this->ask();
        $tools = $this->asked?->answer();
        if (! $tools instanceof ToolList) {
            return null;
        }
        $choices = [];
        foreach ($tools->items as $tool) {
            $choices[$tool->id] = $tool->name;
        }

        return $choices;
    }
}
