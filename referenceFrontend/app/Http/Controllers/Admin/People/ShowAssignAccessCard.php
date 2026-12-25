<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\AccessCard;
use App\ApiClient\AccessCardList;
use App\ApiClient\ApiPool;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/access-cards/new` and `GET /admin/people/{personId}/access-cards/{accessCardId}/replacement`:
 * the form that assigns a card to a person (ACC-18), or assigns one in place of one of their
 * current cards (ACC-6), opened in a modal from the Access cards card of the Access section of the person's page, and a
 * page of its own with script off ({@see AssignAccessCard}). It takes the card's number, scanned or typed,
 * and a name. The number is never drawn into the form, not even after a refusal. Assign reads nothing of
 * the person, since it draws nothing of them. Replace reads the person's cards (listAccessCards, to the
 * end of its pages) for the name of the one it replaces, and a card that is not among their current ones
 * is drawn as not found. The form carries an idempotency key, the one it last sent where that sending's
 * outcome is not known, so a second press assigns one card (API-4).
 */
final readonly class ShowAssignAccessCard
{
    /** The form's name, for its refusal. */
    public const string FORM = 'assignAccessCard';

    /** The page's title for a card assigned with none replaced. */
    public const string TITLE = 'Assign card';

    /** What Assign card and Replace say where the person may not assign cards. */
    public const string NO_PERMISSION = 'Your role doesn\'t assign cards.';

    /** How many cards one call of the list reads: the largest page the API gives. */
    private const int CARDS = 200;

    /**
     * @param  CurrentPerson  $whoIsCalling  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(
        private CurrentPerson $whoIsCalling,
        private ApiPool $pool,
        private AdminResponses $pages,
        private Factory $views,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     * @param  ?string  $accessCardId  The id of the card it replaces, from the path; null for none.
     */
    public function __invoke(Request $request, string $personId, ?string $accessCardId = null): Response
    {
        $this->whoIsCalling->token();
        $replaced = null;
        if ($accessCardId !== null) {
            $replaced = $this->current($personId, $accessCardId);
            if (! $replaced instanceof AccessCard) {
                return $replaced;
            }
        }

        return new Response($this->views->make('admin.people.assignAccessCard', [
            'personId' => $personId,
            'replaced' => $replaced,
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }

    /**
     * The person's current card of this id, read from their cards, or the page that says it is not one.
     */
    private function current(string $personId, string $accessCardId): AccessCard|Response
    {
        $cursor = null;
        do {
            $listed = $this->pool->listAccessCards($personId, $cursor, self::CARDS)->answer();
            if (! $listed instanceof AccessCardList) {
                return $this->pages->refusedPage($listed, 'listAccessCards', 'Replace a card');
            }
            foreach ($listed->items as $card) {
                if ($card->id === $accessCardId && $card->unassignedAt === null) {
                    return $card;
                }
            }
            $cursor = $listed->nextCursor;
        } while ($cursor !== null);

        return $this->pages->shownRefusedPage(new ShownRefusal(RefusalCode::NotFound->value, 'There is no such card among their current cards.'), 'Replace a card');
    }
}
