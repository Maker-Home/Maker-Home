<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/details/edit`: Edit details, the one form that changes what a person's
 * Details card shows (docs/design.md ADM-2, MEM-1, MEM-13, AGE-1), opened from the card in a modal and a
 * page of its own with script off. It holds the name and the date of birth where the caller may correct
 * them, the date of birth only where they may also see it, and the contact details and the emergency
 * contact where they may change them and the read gave them. What the import source is in charge of (the
 * name, the date of birth, the email address and the phone) is drawn disabled and marked Imported, so it
 * is not sent (MIG-25). The person is read for the values the form starts from, which it also carries as
 * drawn, so a save sends only what was typed otherwise ({@see ChangePerson}).
 */
final readonly class ShowEditDetails
{
    /** The form's title. */
    public const string TITLE = 'Edit details';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the caller may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(string $personId): Response
    {
        $person = $this->api->readPerson($personId);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', self::TITLE);
        }
        $mayCorrect = $this->access->holds(PermissionKey::MembersPersonCorrect);

        return new Response($this->views->make('admin.people.editDetails', [
            'person' => $person,
            'mayCorrectName' => $mayCorrect,
            'mayCorrectBirth' => $mayCorrect && $this->access->holds(PermissionKey::MembersPersonViewAge),
            'mayChangeContact' => $person->contactPoints !== null && $this->access->holds(PermissionKey::MembersPersonUpdate),
        ])->render());
    }
}
