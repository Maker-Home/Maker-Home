<?php

declare(strict_types=1);

namespace App\Http\Requests\Queues;

use App\Enums\Queues\PostingMode;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\MinimumFields;
use App\Support\Notifications\SharedPlace;
use App\Support\PublicId;
use App\Support\Queues\QueuePosting;
use App\Support\Refusal;
use Illuminate\Validation\Rule;

/**
 * The input of changing a queue (docs/design.md QUE-3, QUE-4): the roles it is given to, whole, and
 * where it posts, whole. Only what is sent is changed, and something must be.
 */
#[MinimumFields(1)]
final class ChangeQueueRequest extends ApiRequest
{
    /** The most roles one queue is given to. */
    public const int MOST_ROLES = 50;

    /** The rule an id keeps. */
    private const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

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
            'posting.sharedPlaces' => ['present_with:posting', 'list', 'max:'.QueuePosting::MOST_PLACES],
            'posting.sharedPlaces.*' => ['array'],
            'posting.sharedPlaces.*.providerId' => ['required', 'string', self::ID_PATTERN],
            'posting.sharedPlaces.*.place' => ['required', 'string', 'min:1', 'max:200'],
        ];
    }

    /**
     * The roles sent; null when none were.
     *
     * @return ?list<PublicId>
     *
     * @throws \LogicException When an id passed the rules and is not an id, which the rules prevent.
     */
    public function roleIds(): ?array
    {
        $ids = $this->validated('roleIds');
        if (! is_array($ids)) {
            return null;
        }

        return array_values(array_map(static fn (mixed $id): PublicId => self::id(is_string($id) ? $id : ''), $ids));
    }

    /**
     * Where it is to post; null when that was not sent.
     *
     * @throws \LogicException When a provider id passed the rules and is not an id, which the rules prevent.
     */
    public function posting(): ?QueuePosting
    {
        $posting = $this->validated('posting');
        if (! is_array($posting)) {
            return null;
        }
        $places = [];
        foreach ((array) ($posting['sharedPlaces'] ?? []) as $place) {
            $place = (array) $place;
            $places[] = new SharedPlace(self::id((string) ($place['providerId'] ?? '')), (string) $place['place']);
        }

        return new QueuePosting(PostingMode::from((string) $posting['mode']), $places);
    }

    /**
     * An id the rules passed.
     *
     * @param  string  $value  The value the rules checked.
     *
     * @throws \LogicException When it is not an id, which the rules prevent.
     */
    private static function id(string $value): PublicId
    {
        $id = PublicId::fromText($value);
        if ($id instanceof Refusal) {
            throw new \LogicException('An id is checked by the rules.');
        }

        return $id;
    }
}
