<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\RecordViolationRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Enums\PageReason;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\PersonSections;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/violations`: Record of the page Record violation (docs/design.md VIO-2,
 * recordViolation, addViolationFile), sent as a page with the idempotency key the page drew: the type, when it
 * happened, typed in the organization's time zone, what happened, the words for the person, what follows (left
 * empty, the type's usual consequence), where, and the links. A file chosen goes after, as it came, through
 * addViolationFile with a key of its own; a file that did not arrive is refused beside its field before
 * anything is sent. Recorded, it leads to the person's Violations tab with a notice; a refusal goes back to the
 * page in the API's words with what was typed, and a refused file, after the violation is recorded, is said on
 * the person's page. A press of the links' Add or Remove with script off records nothing and draws the page
 * again with one row more or one less. A person who may not record violations is refused before anything is
 * sent.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class RecordViolation
{
    /** The field of the file. */
    public const string FILE_FIELD = 'file';

    /** The reader's sentence where no file was chosen, which marks the form sent without one. */
    private const string NO_FILE = 'No file was chosen.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The person's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     * @param  OrganizationTime  $time  The organization's time zone, which the moment was typed in.
     * @param  FileUploads  $uploads  The file, as it arrived.
     * @param  IdempotencyKeys  $keys  A fresh key, for the file and where the form sent none.
     * @param  RefusalsForPeople  $refusals  A refused file, as a person reads it.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
        private OrganizationTime $time,
        private FileUploads $uploads,
        private IdempotencyKeys $keys,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with the violation's fields, the file and the idempotency key.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $fromList = OpenedFrom::keptOrSent($request);
        $backTo = $this->urls->route('admin.people.violations.create', ['personId' => $personId, ...$fromList]);
        $file = $request->files->get(self::FILE_FIELD);
        $request->files->remove(self::FILE_FIELD);
        $rowsChanged = $this->outcome->rowsChanged($request, ShowRecordViolation::FORM, $backTo);
        if ($rowsChanged !== null) {
            return $rowsChanged;
        }
        if ($this->access->knownNotPermitted('recordViolation')) {
            return $this->outcome->notPermitted($request, ShowRecordViolation::FORM, $backTo);
        }
        $upload = $this->uploads->read($file, self::NO_FILE);
        $withFile = $upload->fault !== self::NO_FILE;
        $occurredAt = $this->time->fromField(FormInput::text($request, 'occurredAt'), 'occurredAt');
        $faults = array_filter([
            self::FILE_FIELD => $withFile ? $upload->fault : null,
            'occurredAt' => $occurredAt === null ? 'Give the day and time it happened.' : null,
            'violationTypeId' => FormInput::filled($request, 'violationTypeId') === null ? 'Choose a type.' : null,
        ]);
        if ($occurredAt instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $occurredAt, ShowRecordViolation::FORM, $backTo);
        }
        if ($faults !== [] || $occurredAt === null) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::InvalidArgument->value, 'Nothing was recorded. Some of what you entered is not right.', $faults), ShowRecordViolation::FORM, $backTo);
        }
        $typed = ViolationInput::from($request);
        $key = FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, ShowRecordViolation::FORM);
        $recorded = $this->api->recordViolation($personId, new RecordViolationRequest(
            FormInput::text($request, 'violationTypeId'),
            $occurredAt,
            $typed->happened,
            $typed->wordsForPerson ?? Omitted::Field,
            $typed->consequence ?? Omitted::Field,
            $typed->areaId ?? Omitted::Field,
            $typed->toolId ?? Omitted::Field,
            $typed->links === [] ? Omitted::Field : $typed->links,
        ), $key);
        if ($recorded instanceof Refusal) {
            return $this->outcome->refused($request, $recorded, 'recordViolation', ShowRecordViolation::FORM, $backTo);
        }
        $person = $this->urls->route(ShowPerson::ROUTE, ['personId' => $personId, ...$fromList]).'#'.PersonSections::VIOLATIONS;
        if ($withFile) {
            $added = $this->api->addViolationFile($recorded->id, $upload->bytes, $this->keys->fresh());
            if ($added instanceof Refusal) {
                return $this->outcome->refusedShown($request, $this->refusals->forPerson($added, 'addViolationFile'), null, $person, []);
            }
        }

        return $this->outcome->done($request, $person, 'Violation recorded');
    }
}
