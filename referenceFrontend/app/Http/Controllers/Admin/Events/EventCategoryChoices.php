<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\EventCategoryHeadingList;
use App\ApiClient\PendingCall;
use App\Support\Admin\Lists\RecordChoices;
use Illuminate\Container\Attributes\Scoped;

/**
 * The categories the list of events is filtered by (docs/design.md ADM-1, listEventCategories): the
 * API's, which anyone may read, up to the largest page it gives.
 */
#[Scoped]
final class EventCategoryChoices implements RecordChoices
{
    /** The most categories offered: the largest page the API gives. */
    private const int CATEGORIES = 200;

    /** Whether the read has been asked in this request. */
    private bool $askedOnce = false;

    /** @var ?PendingCall<EventCategoryHeadingList> The read asked; null until it is. */
    private ?PendingCall $asked = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private readonly ApiPool $pool,
    ) {}

    /**
     * Ask for the read the choices are made of, in the request's pool, once.
     */
    #[\Override]
    public function ask(): void
    {
        if ($this->askedOnce) {
            return;
        }
        $this->askedOnce = true;
        $this->asked = $this->pool->listEventCategories(limit: self::CATEGORIES);
    }

    /**
     * The categories, each name by its id.
     *
     * @return ?array<string, string> Null where the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        $this->ask();
        $categories = $this->asked?->answer();
        if (! $categories instanceof EventCategoryHeadingList) {
            return null;
        }
        $choices = [];
        foreach ($categories->items as $category) {
            $choices[$category->id] = $category->name;
        }

        return $choices;
    }
}
