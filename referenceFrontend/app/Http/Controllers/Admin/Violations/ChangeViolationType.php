<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeViolationTypeRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\ViolationType;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/violation-types/{violationTypeId}`: the Save of a violation type's page, which is its form
 * (docs/design.md VIO-1, D317, changeViolationType). The type is read first, and only the fields typed
 * otherwise than it stands are sent, in one call, with the version tag the form was drawn with
 * ({@see RecordTags}), so a change made since is refused in the server's words; where none differs, nothing is
 * sent. A change changes nothing already recorded. A person who may not change types is refused before
 * anything is read. Back on the type's page, redrawn in place; a refusal comes back with the refusal at its
 * field, what was typed and the tag it was sent with.
 */
final readonly class ChangeViolationType
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The type's page.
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
     * @param  Request  $request  The form, with the type's six fields and the tag it holds.
     * @param  string  $violationTypeId  The type's id, from the path.
     */
    public function __invoke(Request $request, string $violationTypeId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.violationTypes.show', ['violationTypeId' => $violationTypeId]);
        if ($this->access->knownNotPermitted('changeViolationType')) {
            return $this->outcome->notPermitted($request, ShowViolationType::FORM, $backTo);
        }
        $typed = ViolationTypeInput::from($request);
        if ($typed instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $typed, ShowViolationType::FORM, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeViolationType', ShowViolationType::FORM, $backTo);
        }
        $type = $this->api->readViolationType($violationTypeId);
        if ($type instanceof Refusal) {
            return $this->outcome->refused($request, $type, 'readViolationType', ShowViolationType::FORM, $backTo);
        }
        $change = self::changeOf($type, $typed);
        if ($change === null) {
            return $this->outcome->done($request, $backTo, 'Nothing changed');
        }
        $changed = $this->api->changeViolationType($violationTypeId, $change, $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeViolationType', ShowViolationType::FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, 'Violation type saved');
    }

    /**
     * The change as changeViolationType takes it: each field typed otherwise than the type stands, and no other.
     *
     * @param  ViolationType  $type  The type as it stands.
     * @param  ViolationTypeInput  $typed  What was typed.
     * @return ?ChangeViolationTypeRequest Null where nothing differs.
     */
    private static function changeOf(ViolationType $type, ViolationTypeInput $typed): ?ChangeViolationTypeRequest
    {
        $fields = [
            'name' => $typed->name !== $type->name ? $typed->name : Omitted::Field,
            'description' => $typed->description !== $type->description ? $typed->description : Omitted::Field,
            'points' => $typed->points !== $type->points ? $typed->points : Omitted::Field,
            'countsForDays' => $typed->countsForDays !== $type->countsForDays ? $typed->countsForDays : Omitted::Field,
            'personIsTold' => $typed->personIsTold !== $type->personIsTold ? $typed->personIsTold : Omitted::Field,
            'usualConsequence' => $typed->usualConsequence !== $type->usualConsequence ? $typed->usualConsequence : Omitted::Field,
        ];
        if (array_filter($fields, static fn (mixed $value): bool => $value !== Omitted::Field) === []) {
            return null;
        }

        return new ChangeViolationTypeRequest(...$fields);
    }
}
