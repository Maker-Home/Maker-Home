<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\PersonActivity;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Contracts\PooledReader;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Reauthentications;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The read of the Activity card of a person's page ({@see ShowPerson}): a page of the person's
 * activity, narrowed by the type and paged by the cursor the address carries, asked once the person is read
 * ({@see PersonPageRecord}) and only where the caller may read a person's activity.
 *
 * It is bound for the request, and opening it forgets what an earlier opening asked.
 */
final class PersonActivityReader implements PooledReader
{
    /** The query's name of the list's cursor. */
    public const string CURSOR = 'activityCursor';

    /** The query's name of the type the list is narrowed to. */
    public const string TYPES = 'types';

    /** The part of the Activity card, which its types' links and Older redraw. */
    public const string PART = 'personActivity';

    /** How many lines a page shows. */
    public const int PAGE = 50;

    /** The query's name of the ask to confirm it is you, which Confirm it's you opens the page with. */
    public const string CONFIRM = 'confirmActivity';

    /**
     * The operation whose recent reauthentication the dialog asks: the person's scans at doors and
     * machines, the lines the activity holds back. The server shows every held line once the caller has
     * given any recent reauthentication, and the activity's own read declares none to ask.
     */
    public const string CONFIRMED_BY = 'listAccessRecords';

    /** The type the address narrows the activity to; null for every type. */
    private ?string $types = null;

    /** The cursor of the page the address asks for; null for the first. */
    private ?string $cursor = null;

    /** Whether the read was asked since the page opened. */
    private bool $asked = false;

    /** @var ?PendingCall<PersonActivity> The activity; null where it was not asked. */
    private ?PendingCall $activity = null;

    /**
     * @param  PersonPageRecord  $record  The person, read in the page's first round.
     * @param  CurrentPerson  $access  What the caller may do.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  Makes the card's refusal fit to show.
     * @param  Reauthentications  $reauthentications  The one dialog that asks the caller to confirm it is them.
     */
    public function __construct(
        private readonly PersonPageRecord $record,
        private readonly CurrentPerson $access,
        private readonly ApiPool $pool,
        private readonly RefusalsForPeople $refusals,
        private readonly Reauthentications $reauthentications,
    ) {}

    /**
     * Take the type and the cursor the page's address carries, forgetting what was asked before.
     *
     * @param  Request  $request  The page's request.
     */
    public function open(Request $request): void
    {
        $this->types = FormInput::query($request, self::TYPES);
        $this->cursor = FormInput::query($request, self::CURSOR);
        $this->asked = false;
        $this->activity = null;
    }

    /**
     * The type the address narrows the activity to; null for every type.
     */
    public function types(): ?string
    {
        return $this->types;
    }

    /**
     * Ask, once, for the page of activity, where the person was read and the caller may read it.
     */
    #[\Override]
    public function ask(): void
    {
        $person = $this->record->person();
        if ($this->asked || ! $person instanceof Person) {
            return;
        }
        $this->asked = true;
        if ($this->access->mayCall('listPersonActivity')) {
            $this->activity = $this->pool->listPersonActivity($person->id, $this->types, $this->cursor, self::PAGE, returnTotalSize: true);
        }
    }

    /**
     * The page of activity, or its refusal fit to show; null where the caller may not read it.
     */
    public function activity(): PersonActivity|ShownRefusal|null
    {
        $this->ask();
        $read = $this->activity?->answer();

        return $read instanceof Refusal ? $this->refusals->forPerson($read, 'listPersonActivity') : $read;
    }

    /**
     * Ask the caller to confirm it is them, where the page was opened with {@see self::CONFIRM} and the
     * activity holds lines back until they do: the page is then drawn under the one dialog
     * (App\Services\Admin\Reauthentications), and opened again once it is answered. Opened without it, the
     * page never waits behind the dialog. Asked again after a dialog, it asks nothing.
     *
     * @param  Request  $request  The page's request.
     * @return RedirectResponse|ShownRefusal|null The way to sign in again, where the server no longer knows
     *                                            the browser's sign-in; the API's refusal to begin the dialog,
     *                                            drawn in the card; or null where the dialog is drawn or
     *                                            nothing was asked.
     */
    public function confirm(Request $request): RedirectResponse|ShownRefusal|null
    {
        $activity = $this->activity();
        if (FormInput::query($request, self::CONFIRM) === null || ! $activity instanceof PersonActivity || $activity->waitingOnReauthentication === []) {
            return null;
        }
        $asked = new ShownRefusal(RefusalCode::ReauthenticationNeeded->value, 'Confirm it is you to see every line.');
        $answer = $this->reauthentications->roundTrip($asked, self::CONFIRMED_BY, [], $request);

        return $answer === $asked ? null : $answer;
    }
}
