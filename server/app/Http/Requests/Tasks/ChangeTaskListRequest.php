<?php

declare(strict_types=1);

namespace App\Http\Requests\Tasks;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Tasks\PostingMode;
use App\Http\Requests\ApiRequest;
use App\Models\Permissions\Role;
use App\Services\Tasks\TaskListSettings;
use App\Support\Api\InputIdNames;
use App\Support\Api\InputRecords;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\Notifications\TransportDestination;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Tasks\TaskListPosting;
use Illuminate\Validation\Rule;

/**
 * The input of changing a task list (QUE-3, QUE-4): the roles it is given to, whole, and
 * where it posts, whole. Only what is sent is changed, and something must be.
 */
#[Example(['roleIds' => ['Lt4wQ9zN']])]
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[NamedInput('posting', 'taskListPostingInput')]
#[NamedInput('posting.destinations.*', 'transportDestinationInput')]
#[Describes('The message transport that reaches the destination.', field: 'posting.destinations.*.pluginId')]
#[Describes('The transport\'s own name or id for the destination.', field: 'posting.destinations.*.destination')]
#[Describes('The roles it is given to, sent whole.', field: 'roleIds')]
#[Describes('Whether and where it posts to an admin channel.', field: 'posting')]
#[Describes('The destinations it posts to, sent whole, at most ten: each a place at a message transport.', field: 'posting.destinations')]
final class ChangeTaskListRequest extends ApiRequest
{
    /** The most roles one task list is given to. */
    public const int MOST_ROLES = 50;

    /** The rule an id keeps. */
    private const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'roleIds' => ['sometimes', 'list', 'max:'.self::MOST_ROLES],
            'roleIds.*' => ['string', self::ID_PATTERN],
            'posting' => ['sometimes', 'array', 'min:1'],
            'posting.mode' => ['required_with:posting', Rule::enum(PostingMode::class)],
            'posting.destinations' => ['present_with:posting', 'list', 'max:'.TaskListPosting::MOST_DESTINATIONS],
            'posting.destinations.*' => ['array'],
            'posting.destinations.*.pluginId' => ['required', 'string', self::ID_PATTERN],
            'posting.destinations.*.destination' => ['required', 'string', 'min:1', 'max:200'],
        ];
    }

    /**
     * The roles sent; null when none were.
     *
     * @return list<PublicId>|Refusal|null A refusal with code `unknownReference` for a value of the id's
     *                                     pattern that is not an id this system makes, which names no role.
     */
    public function roleIds(): array|Refusal|null
    {
        $ids = $this->validated('roleIds');
        if (! is_array($ids)) {
            return null;
        }
        $roleIds = [];
        foreach (array_values($ids) as $index => $id) {
            $roleId = PublicId::fromText(is_string($id) ? $id : '');
            if ($roleId instanceof Refusal) {
                return self::unknown("roleIds.{$index}", 'No role in use has this id.');
            }
            $roleIds[] = $roleId;
        }

        return $roleIds;
    }

    /**
     * The roles sent, as the step that resolves a call's ids found them ({@see InputRecords}), so none is looked
     * up again; null in place of an id that named none, and null when none were sent.
     *
     * @return list<?Role>|Refusal|null A refusal as {@see roleIds()} gives it.
     */
    public function roles(): array|Refusal|null
    {
        $roleIds = $this->roleIds();
        if (! is_array($roleIds)) {
            return $roleIds;
        }
        $named = InputRecords::of($this);

        return array_map(static fn (int $index): ?Role => $named->one("roleIds.{$index}", Role::class), array_keys($roleIds));
    }

    /**
     * Where it is to post; null when that was not sent.
     *
     * @return TaskListPosting|Refusal|null A refusal with code `unknownReference` for a plugin id of the id's
     *                                      pattern that is not an id this system makes, which names no transport.
     */
    public function posting(): TaskListPosting|Refusal|null
    {
        $posting = $this->validated('posting');
        if (! is_array($posting)) {
            return null;
        }
        $destinations = [];
        foreach (array_values((array) ($posting['destinations'] ?? [])) as $index => $destination) {
            $destination = (array) $destination;
            $pluginId = PublicId::fromText((string) ($destination['pluginId'] ?? ''));
            if ($pluginId instanceof Refusal) {
                return self::unknown("posting.destinations.{$index}.pluginId", 'No such transport posts to a destination.');
            }
            $destinations[] = new TransportDestination($pluginId, (string) $destination['destination']);
        }

        return new TaskListPosting(PostingMode::from((string) $posting['mode']), $destinations);
    }

    /**
     * The refusal of an id that names nothing, as {@see TaskListSettings::change()} answers one.
     *
     * @param  string  $field  The field.
     * @param  string  $fault  What is wrong with it.
     */
    private static function unknown(string $field, string $fault): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'One of the ids names nothing that is there.', 'Each id names a role in use, or an installed message transport that posts to a destination.', [$field => $fault]);
    }
}
