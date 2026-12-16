<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\AdminMessageSentAs;
use App\ApiClient\ApiPool;
use App\ApiClient\Organization;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/admin-messages/new`: Message (docs/design.md ADM-2), opened from the Messages card
 * of the Messages section of the person's page in a modal, and a page of its own with script off: what to say
 * to the person, sent on the channels they chose ({@see SendAdminMessage}), and whom it is sent as: under the
 * admin's own name, which the choice shows, or as the organization's general sender, in the words the
 * organization's read gives, the choice the organization set ticked first. The person is read for their name,
 * with the organization in the same round.
 * The form carries the idempotency key the page drew ({@see IdempotencyKeys}), so a second press sends once;
 * the operation makes a record and takes no version tag.
 */
final readonly class ShowSendAdminMessage
{
    /** The form's name, for its refusal. */
    public const string FORM = 'adminMessage';

    /** The page's title. */
    public const string TITLE = 'Message';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  OrganizationTime  $organization  The organization's general sender and which choice starts ticked.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private IdempotencyKeys $keys,
        private OrganizationTime $organization,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();
        $person = $this->pool->readPerson($personId)->answer();
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', self::TITLE);
        }
        $organization = $this->organization->organization();
        $sentAs = $request->old('sentAs');

        return new Response($this->views->make('admin.people.adminMessage', [
            'person' => $person,
            'senderWords' => $organization->adminMessageSender ?? 'The organization',
            'writerName' => $this->access->name() ?? '',
            'sentAs' => is_string($sentAs) ? $sentAs : self::startsOn($organization),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }

    /**
     * The choice the form starts on: the one the organization set; the organization where it was not read.
     *
     * @param  ?Organization  $organization  The organization's read.
     */
    private static function startsOn(?Organization $organization): string
    {
        $sentAs = $organization?->adminMessageSentAs;

        return $sentAs instanceof AdminMessageSentAs ? $sentAs->value : (is_string($sentAs) ? $sentAs : AdminMessageSentAs::Organization->value);
    }
}
