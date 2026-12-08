<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeViolationRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\Violation;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/violations/{violationId}`: the Save of a violation's page, which is its form (docs/design.md
 * VIO-8, D317, changeViolation): what happened, the words for the person, what follows, where and the links,
 * and nothing else. The violation is read first, and only the fields typed otherwise than it stands are sent,
 * in one call, with the version tag the form was drawn with ({@see RecordTags}), so a change made since is
 * refused in the server's words; where none differs, nothing is sent. A text emptied is sent as none; a place
 * changed sends both the area and the tool, the one not chosen as none. A press of the links' Add or Remove
 * with script off saves nothing and draws the page again with one row more or one less. A person who may not
 * change violations is refused before anything is read. Back on the violation's page with the list it was
 * opened from, redrawn in place; a refusal comes back with the refusal at its field, what was typed and the
 * tag it was sent with.
 */
final readonly class ChangeViolation
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The violation's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with the violation's fields and the tag it holds.
     * @param  string  $violationId  The violation's id, from the path.
     */
    public function __invoke(Request $request, string $violationId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.violations.show', ['violationId' => $violationId, ...OpenedFrom::keptOrSent($request)]);
        $rowsChanged = $this->outcome->rowsChanged($request, ShowViolation::FORM, $backTo);
        if ($rowsChanged !== null) {
            return $rowsChanged;
        }
        if ($this->access->knownNotPermitted('changeViolation')) {
            return $this->outcome->notPermitted($request, ShowViolation::FORM, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeViolation', ShowViolation::FORM, $backTo);
        }
        $violation = $this->api->readViolation($violationId);
        if ($violation instanceof Refusal) {
            return $this->outcome->refused($request, $violation, 'readViolation', ShowViolation::FORM, $backTo);
        }
        $change = self::changeOf($violation, ViolationInput::from($request));
        if ($change === null) {
            return $this->outcome->done($request, $backTo, 'Nothing changed');
        }
        $changed = $this->api->changeViolation($violationId, $change, $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeViolation', ShowViolation::FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, 'Violation saved');
    }

    /**
     * The change as changeViolation takes it: each field typed otherwise than the violation stands, and no other.
     *
     * @param  Violation  $violation  The violation as it stands.
     * @param  ViolationInput  $typed  What was typed.
     * @return ?ChangeViolationRequest Null where nothing differs.
     */
    private static function changeOf(Violation $violation, ViolationInput $typed): ?ChangeViolationRequest
    {
        $placeChanged = $typed->areaId !== $violation->area?->id || $typed->toolId !== $violation->tool?->id;
        $fields = [
            'happened' => $typed->happened !== ($violation->happened ?? '') ? $typed->happened : Omitted::Field,
            'wordsForPerson' => $typed->wordsForPerson !== $violation->wordsForPerson ? $typed->wordsForPerson : Omitted::Field,
            'consequence' => $typed->consequence !== $violation->consequence ? $typed->consequence : Omitted::Field,
            'areaId' => $placeChanged ? $typed->areaId : Omitted::Field,
            'toolId' => $placeChanged ? $typed->toolId : Omitted::Field,
            'links' => $typed->links !== ($violation->links ?? []) ? $typed->links : Omitted::Field,
        ];
        if (array_filter($fields, static fn (mixed $value): bool => $value !== Omitted::Field) === []) {
            return null;
        }

        return new ChangeViolationRequest(...$fields);
    }
}
