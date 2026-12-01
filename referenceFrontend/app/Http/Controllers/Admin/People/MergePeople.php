<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\MergePeopleRequest;
use App\ApiClient\MergePeopleWithSignInRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/merges`: merge the record the form names into the one in the path,
 * keeping both histories (docs/design.md MEM-14). With no sign-in chosen to keep it is mergePeople,
 * which the API refuses with `signInOnRecord` where either record has a sign-in; with one chosen it is
 * mergePeopleWithSignIn, which keeps exactly that sign-in and asks a reauthentication each time. Either
 * goes with the kept record's version tag the form was drawn with ({@see RecordTags}).
 */
final readonly class MergePeople
{
    /** The form's name on its page. */
    public const string FORM = 'merge';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PersonPages  $pages  The kept person's page and the merge's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private PersonPages $pages,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request, with the merged record's id and the sign-in kept.
     * @param  string  $personId  The record kept, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $input = new PersonInput($request);
        $mergedPersonId = $input->text('mergedPersonId');
        $keepSignInOf = $input->text('keepSignInOfPersonId');
        $backTo = $this->pages->merge($personId, $mergedPersonId, OpenedFrom::keptOrSent($request));
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, $keepSignInOf === '' ? 'mergePeople' : 'mergePeopleWithSignIn', self::FORM, $backTo);
        }
        if ($keepSignInOf === '') {
            $merged = $this->api->mergePeople($personId, new MergePeopleRequest($mergedPersonId), $etag);
            if ($merged instanceof Refusal) {
                return $this->outcome->refused($request, $merged, 'mergePeople', self::FORM, $backTo);
            }
        } else {
            $merged = $this->api->mergePeopleWithSignIn($personId, new MergePeopleWithSignInRequest($mergedPersonId, $keepSignInOf), $etag);
            if ($merged instanceof Refusal) {
                return $this->outcome->refused($request, $merged, 'mergePeopleWithSignIn', self::FORM, $backTo, ['personId' => $personId]);
            }
        }

        return $this->outcome->done($request, $this->pages->person($merged->id, OpenedFrom::keptOrSent($request)), 'The records were merged.');
    }
}
