<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangePersonDateOfBirthRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SetPersonLegalNameRequest;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/details`: save Edit details (docs/design.md ADM-2, MEM-1, MEM-13, AGE-1).
 * It sends up to three calls, in this order, each only where its fields were typed otherwise than the
 * form was drawn with: setPersonLegalName, with the reason where one was typed (asked where an ID check
 * accepted the legal name, MEM-13), changePersonDateOfBirth (a date left empty is sent as none on
 * record), and changePerson with the display name and the parts of the contact details that changed
 * ({@see PersonInput::detailsChange()}), so a save from a form drawn before someone else's change leaves
 * that change in place. A field the form did not send, one drawn disabled because the import source is in
 * charge of it (MIG-25) or one the caller may not change, is left out. The first refusal stops the rest:
 * the browser goes back to the form with the server's words and what was typed, and with a sentence that
 * says what was saved before it. Saved, it goes to the person's page.
 */
final readonly class ChangePerson
{
    /** The form's name on its page. */
    public const string FORM = 'details';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PersonPages  $pages  The person's page.
     * @param  UrlGenerator  $urls  The form's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  The sentence of what was saved before a refusal.
     */
    public function __construct(
        private ApiClient $api,
        private PersonPages $pages,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $form = $this->urls->route('admin.people.details.edit', ['personId' => $personId]);
        $input = new PersonInput($request);
        $saved = [];
        if ($input->changed('legalName')) {
            $reason = $input->text('reason');
            $named = $this->api->setPersonLegalName($personId, new SetPersonLegalNameRequest($input->text('legalName'), trim($reason) === '' ? Omitted::Field : $reason));
            if ($named instanceof Refusal) {
                return $this->outcome->refused($request, $named, 'setPersonLegalName', self::FORM, $form);
            }
            $saved[] = 'legal name';
        }
        if ($input->changed('dateOfBirth')) {
            $born = $this->api->changePersonDateOfBirth($personId, new ChangePersonDateOfBirthRequest($input->textOrNone('dateOfBirth')));
            if ($born instanceof Refusal) {
                $this->savedBefore($saved);

                return $this->outcome->refused($request, $born, 'changePersonDateOfBirth', self::FORM, $form);
            }
            $saved[] = 'date of birth';
        }
        $change = $input->detailsChange();
        if ($change !== null) {
            $changed = $this->api->changePerson($personId, $change);
            if ($changed instanceof Refusal) {
                $this->savedBefore($saved);

                return $this->outcome->refused($request, $changed, 'changePerson', self::FORM, $form);
            }
            $saved[] = 'contact details';
        }

        return $this->outcome->done($request, $this->pages->person($personId), $saved === [] ? 'Nothing was changed.' : 'The details were saved.');
    }

    /**
     * Say beside the refusal what was saved before it, where anything was.
     *
     * @param  list<string>  $saved  What was saved, in the order it was sent.
     */
    private function savedBefore(array $saved): void
    {
        if ($saved !== []) {
            $this->feedback->done('The '.implode(' and ', $saved).(count($saved) === 1 ? ' was saved.' : ' were saved.'));
        }
    }
}
