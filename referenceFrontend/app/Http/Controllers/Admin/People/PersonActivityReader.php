<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\PersonActivity;
use App\ApiClient\Refusal;
use App\Contracts\PooledReader;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The read of the Activity card of a person's page ({@see ShowPersonActivity}): a page of the person's
 * activity, narrowed by the type and paged by the cursor the address carries, asked once the person is read
 * ({@see PersonPageRecord}) and only where the caller may read a person's activity.
 *
 * It is bound for the request, and opening it forgets what an earlier opening asked.
 */
final class PersonActivityReader implements PooledReader
{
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
     */
    public function __construct(
        private readonly PersonPageRecord $record,
        private readonly CurrentPerson $access,
        private readonly ApiPool $pool,
        private readonly RefusalsForPeople $refusals,
    ) {}

    /**
     * Take the type and the cursor the page's address carries, forgetting what was asked before.
     *
     * @param  Request  $request  The page's request.
     */
    public function open(Request $request): void
    {
        $this->types = FormInput::query($request, ShowPersonActivity::TYPES);
        $this->cursor = FormInput::query($request, ShowPersonActivity::CURSOR);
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
            $this->activity = $this->pool->listPersonActivity($person->id, $this->types, $this->cursor, ShowPersonActivity::PAGE, returnTotalSize: true);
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
}
