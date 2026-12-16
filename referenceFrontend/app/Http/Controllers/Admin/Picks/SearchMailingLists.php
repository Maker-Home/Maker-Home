<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Picks;

use App\ApiClient\MailingListCharge;
use App\ApiClient\MailingListView;
use App\Enums\PageReason;
use App\Http\Controllers\Admin\Broadcasts\BroadcastFormChoices;
use App\Support\Admin\RespondsWith;
use App\Support\Admin\SystemWords;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET|POST /admin/picks/mailing-lists`: the mailing lists whose name holds the words searched for, for the
 * line of pills of a broadcast's Mailing lists (docs/design.md MSG-4, MSG-5): those in use that a broadcast's
 * form offers, read as it reads them ({@see BroadcastFormChoices}), each with its recipients, searched by
 * name here, since the list takes no words ({@see PickSearch}). A list the import keeps is left out: the
 * form never adds one, and keeps one a broadcast already goes to.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class SearchMailingLists
{
    /**
     * @param  BroadcastFormChoices  $choices  The mailing lists a broadcast's form offers.
     * @param  PickSearch  $search  The page.
     */
    public function __construct(
        private BroadcastFormChoices $choices,
        private PickSearch $search,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words in its query.
     */
    public function __invoke(Request $request): Response
    {
        return $this->search->page($request, 'Add a mailing list', ['listMailingLists', 'readMailingList'], function (string $words): array {
            $offered = array_values(array_filter($this->choices->lists() ?? [], static fn (MailingListView $list): bool => $list->inCharge !== MailingListCharge::Source));

            return PickSearch::matching(array_map(static fn (MailingListView $list): array => ['id' => $list->id, 'name' => $list->name, 'type' => self::recipients($list)], $offered), $words);
        }, 'listMailingLists');
    }

    /**
     * A list's recipients, in words ("12 recipients"), as the broadcast's form shows them beside its name.
     *
     * @param  MailingListView  $list  The list.
     */
    public static function recipients(MailingListView $list): string
    {
        return SystemWords::count($list->size ?? 0, 'recipient', 'recipients');
    }
}
