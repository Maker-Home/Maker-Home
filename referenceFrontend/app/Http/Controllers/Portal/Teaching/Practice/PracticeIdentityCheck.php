<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching\Practice;

use App\Services\Events\RosterActions;
use App\Services\Events\RosterIdentityCheck;
use App\Services\Portal\PracticeClass;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Check ID on the practice class's roster (docs/design.md POR-21, CERT-15): the real form's page
 * (`events.identityCheck`), which asks the document's type and no photo, and the press that records the
 * check in the session and comes back to the card, where the row then says "ID checked". Nothing is read
 * from the API and nothing is sent to it.
 */
final readonly class PracticeIdentityCheck
{
    /**
     * @param  PracticeClass  $practice  The practice class.
     * @param  UrlGenerator  $urls  The form's address and the card's.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private PracticeClass $practice,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The form's page.
     *
     * @param  string  $person  The person.
     *
     * @throws NotFoundHttpException For a person not on the roster, or one whose ID check is on record.
     */
    public function show(string $person): Response
    {
        $name = $this->needed($person);

        return new Response($this->views->make('events.identityCheck', [
            'layout' => 'layouts.portal',
            'title' => RosterIdentityCheck::CHECK_TITLE,
            'photoAlone' => false,
            'offersPhoto' => false,
            'name' => $name,
            'readRefused' => null,
            'key' => '',
            'types' => RosterIdentityCheck::documentTypes(),
            'typeField' => RosterActions::DOCUMENT_TYPE,
            'photoField' => RosterActions::PHOTO,
            'action' => $this->urls->route('portal.teaching.practice.identityCheck', ['person' => $person]),
            'back' => $this->urls->route('portal.teaching.practice.card'),
            'refusal' => null,
        ])->render());
    }

    /**
     * Save: the check is recorded where the form names a document type of the choice, and the form is
     * drawn again where it does not.
     *
     * @param  Request  $request  The form.
     * @param  string  $person  The person.
     *
     * @throws NotFoundHttpException For a person not on the roster, or one whose ID check is on record.
     */
    public function check(Request $request, string $person): RedirectResponse
    {
        $this->needed($person);
        if (! array_key_exists(FormInput::text($request, RosterActions::DOCUMENT_TYPE), RosterIdentityCheck::documentTypes())) {
            return new RedirectResponse($this->urls->route('portal.teaching.practice.identityCheck.show', ['person' => $person]), 303);
        }
        $this->practice->checkIdentity($person);

        return new RedirectResponse($this->urls->route('portal.teaching.practice.card'), 303);
    }

    /**
     * The person's name, where their ID check is needed.
     *
     * @param  string  $person  The person.
     *
     * @throws NotFoundHttpException For a person not on the roster, or one whose ID check is on record.
     */
    private function needed(string $person): string
    {
        $this->practice->ensureOffered();
        foreach ($this->practice->lines() as $line) {
            if ($line->registrationId === $person && $line->identityChecked === false) {
                return $line->name;
            }
        }

        throw new NotFoundHttpException('The practice class has no such person whose ID check is needed.');
    }
}
