<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangePersonDateOfBirthRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SetPersonLegalNameRequest;
use App\ApiClient\SetPersonProfileFieldsRequest;
use App\ApiClient\SetPersonProfileFieldsRequestValues;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/details`: save Edit details (docs/design.md ADM-2, MEM-1, MEM-13, AGE-1).
 * It sends up to three calls, in this order, each only where its fields were typed otherwise than the
 * form was drawn with: setPersonLegalName, with the reason where one was typed (asked where an ID check
 * accepted the legal name, MEM-13), changePersonDateOfBirth (a date left empty is sent as none on
 * record), and changePerson with the display name and the parts of the contact details that changed
 * ({@see PersonInput::detailsChange()}). Last, setPersonProfileFields with every value of the fields the organization
 * defines that changed, an emptied one as none ({@see PersonInput::profileFieldsChange()}); a field it
 * finds at fault, which it names by its place in what was sent, is marked on its own input. A field the form did not send, one drawn disabled because the import source is in
 * charge of it (MIG-25) or one the caller may not change, is left out. The first refusal stops the rest:
 * the browser goes back to the form with the server's words and what was typed, and with a sentence that
 * says what was saved before it. Saved, it goes to the person's page. The first call goes with the
 * person's version tag the form was drawn with ({@see RecordTags}), so a person changed since the form
 * was opened is refused in the server's words and nothing is saved; each call after it goes with the tag
 * the call before it answered, the person as that call left them.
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
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changePerson', self::FORM, $form);
        }
        $input = new PersonInput($request);
        $saved = [];
        if ($input->changed('legalName')) {
            $reason = $input->text('reason');
            $named = $this->api->setPersonLegalName($personId, new SetPersonLegalNameRequest($input->text('legalName'), trim($reason) === '' ? Omitted::Field : $reason), $etag);
            if ($named instanceof Refusal) {
                return $this->outcome->refused($request, $named, 'setPersonLegalName', self::FORM, $form);
            }
            $etag = $named->etag;
            $saved[] = 'legal name';
        }
        if ($input->changed('dateOfBirth')) {
            $born = $this->api->changePersonDateOfBirth($personId, new ChangePersonDateOfBirthRequest($input->textOrNone('dateOfBirth')), $etag);
            if ($born instanceof Refusal) {
                $this->savedBefore($saved);

                return $this->outcome->refused($request, $born, 'changePersonDateOfBirth', self::FORM, $form);
            }
            $etag = $born->etag;
            $saved[] = 'date of birth';
        }
        $change = $input->detailsChange();
        if ($change !== null) {
            $changed = $this->api->changePerson($personId, $change, $etag);
            if ($changed instanceof Refusal) {
                $this->savedBefore($saved);

                return $this->outcome->refused($request, $changed, 'changePerson', self::FORM, $form);
            }
            $etag = $changed->etag;
            $saved[] = 'contact details';
        }
        $values = $input->profileFieldsChange();
        if ($values !== []) {
            $set = $this->api->setPersonProfileFields($personId, new SetPersonProfileFieldsRequest($values), $etag);
            if ($set instanceof Refusal) {
                $this->savedBefore($saved);

                return $this->outcome->refused($request, self::byField($set, $values), 'setPersonProfileFields', self::FORM, $form);
            }
            $saved[] = 'other details';
        }

        return $this->outcome->done($request, $this->pages->person($personId), $saved === [] ? 'Nothing was changed.' : 'The details were saved.');
    }

    /**
     * The refusal of the values of the fields the organization defines, each field at fault named as the
     * form names its input (`profileFields.{key}`) in place of its place in what was sent
     * (`values.0.value`), so it is marked on its own input.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  list<SetPersonProfileFieldsRequestValues>  $values  The values sent, in the order sent.
     */
    private static function byField(Refusal $refusal, array $values): Refusal
    {
        if ($refusal->error->fields === []) {
            return $refusal;
        }
        $fields = [];
        foreach ($refusal->error->fields as $name => $message) {
            $place = preg_match('/^values\.(\d+)(\.|$)/', (string) $name, $found) === 1 ? (int) $found[1] : null;
            $key = $place !== null ? ($values[$place] ?? null)?->fieldKey : null;
            $fields[$key !== null ? PersonInput::PROFILE_FIELDS.'.'.$key : (string) $name] = $message;
        }
        $answer = $refusal->toArray();
        $error = is_array($answer['error'] ?? null) ? $answer['error'] : [];
        $error['fields'] = $fields;

        return Refusal::fromArray([...$answer, 'error' => $error]);
    }

    /**
     * Say beside the refusal what was saved before it, where anything was, "were" after a plural such as
     * the contact details.
     *
     * @param  list<string>  $saved  What was saved, in the order it was sent.
     */
    private function savedBefore(array $saved): void
    {
        if ($saved !== []) {
            $this->feedback->done('The '.implode(' and ', $saved).(count($saved) === 1 && ! str_ends_with($saved[0], 's') ? ' was saved.' : ' were saved.'));
        }
    }
}
