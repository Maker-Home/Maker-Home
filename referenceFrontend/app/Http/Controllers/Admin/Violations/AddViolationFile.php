<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/violations/{violationId}/files`: add a file to a violation (docs/design.md VIO-2, VIO-8,
 * addViolationFile), a picture or a PDF, from the file chooser Add file in the head of the violation's card
 * Files opens, which sends the file as soon as it is chosen, or, with script off, from its form
 * ({@see ShowAddViolationFile}). Its bytes go to the API as they came, and the API reads their type from them
 * and refuses a file that is no picture or PDF, one too large, or an eleventh, in its own words; the frontend
 * keeps nothing of it. The press carries the idempotency key its page drew, so a second press adds it once.
 * Back to the violation's page, where the card drawn again shows the new file, or with the refusal to the card
 * where the press came from it ({@see FROM_CARD}), else to the form, drawn again with its key.
 */
final readonly class AddViolationFile
{
    /** The query's field of a press sent from the card's file chooser, whose refusal is drawn in the card. */
    public const string FROM_CARD = 'fromCard';

    /** The field of the file. */
    public const string FILE_FIELD = 'file';

    /**
     * @param  ApiClient  $api  The API.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  FormOutcome  $outcome  How the write is answered.
     * @param  UrlGenerator  $urls  The violation's page and the form's.
     * @param  FileUploads  $uploads  The file, as it arrived.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     */
    public function __construct(
        private ApiClient $api,
        private IdempotencyKeys $keys,
        private RefusalsForPeople $refusals,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private FileUploads $uploads,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with the file and its idempotency key.
     * @param  string  $violationId  The violation.
     */
    public function __invoke(Request $request, string $violationId): RedirectResponse
    {
        $fromList = OpenedFrom::keptOrSent($request);
        $back = $this->urls->route('admin.violations.show', ['violationId' => $violationId, ...$fromList]);
        $form = $request->query(self::FROM_CARD) === '1' ? $back : $this->urls->route('admin.violations.files.new', ['violationId' => $violationId, ...$fromList]);
        $key = FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, ShowViolation::FILE_FORM);
        if ($this->access->knownNotPermitted('addViolationFile')) {
            return $this->outcome->notPermitted($request, ShowViolation::FILE_FORM, $form);
        }
        $upload = $this->uploads->read($request->files->get(self::FILE_FIELD), 'Choose a picture or a PDF to add.');
        if ($upload->fault !== null) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::InvalidArgument->value, $upload->fault, [self::FILE_FIELD => $upload->fault]), ShowViolation::FILE_FORM, $form, [IdempotencyKeys::FIELD => $key]);
        }
        $added = $this->api->addViolationFile($violationId, $upload->bytes, $key);
        if ($added instanceof Refusal) {
            return $this->outcome->refusedShown($request, $this->refusals->forPerson($added, 'addViolationFile'), ShowViolation::FILE_FORM, $form, [IdempotencyKeys::FIELD => $key]);
        }

        return $this->outcome->shown($request, $back, ShowViolation::FILES);
    }
}
