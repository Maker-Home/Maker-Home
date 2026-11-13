<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Providers;

use App\Http\Requests\Providers\ListProvidersRequest;
use App\Http\Resources\Providers\ProviderAnswers;
use App\Http\Resources\Providers\ProviderList;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Api\CursorPager;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;

/**
 * List the installed providers (docs/design.md INT-2, ADM-4): every provider whose folder is in place, as
 * its manifest describes it, in name order, one capability's or one state's when asked. The list is the
 * folders, so it is paged by the name it stopped at, sealed as every cursor is.
 */
final readonly class ListProviders
{
    /**
     * @param  ProviderRegistry  $registry  The installed providers.
     * @param  ProviderAnswers  $answers  Makes each answer.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     */
    public function __construct(
        private ProviderRegistry $registry,
        private ProviderAnswers $answers,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the providers.
     *
     * @param  ListProvidersRequest  $request  The filters and the page.
     * @return ProviderList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListProvidersRequest $request): ProviderList|Refusal
    {
        $page = $request->page();
        $after = null;
        if ($page->cursor !== null) {
            $after = $this->pager->open($page->cursor)?->parameter('name');
            if (! is_string($after)) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave.']);
            }
        }
        $capability = $request->capability()?->capability();
        $state = $request->state();
        $matching = array_values(array_filter(
            $this->registry->installed(),
            static fn (InstalledProvider $provider): bool => ProviderAnswers::isListed($provider)
                && ($capability === null || $provider->manifest->capability === $capability)
                && ($state === null || $provider->state === $state)
                && ($after === null || strcmp($provider->name(), $after) > 0),
        ));
        $items = array_slice($matching, 0, $page->limit);
        $last = end($items);
        $nextCursor = count($matching) > $page->limit && $last instanceof InstalledProvider
            ? $this->pager->seal(new Cursor(['name' => $last->name()]))
            : null;

        return new ProviderList($this->answers->many($items), $nextCursor);
    }
}
