<?php

declare(strict_types=1);

namespace App\Http\Requests\Violations;

use App\Http\Requests\Ledger\LedgerFields;
use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Support\Api\InputRecords;
use App\Support\Violations\ViolationPlace;
use App\Support\Violations\ViolationText;

/**
 * What an admin writes about a violation and where it happened (VIO-2, VIO-8), and the bounds:
 * what happened, 1 to 4000 characters; the words for the person, up to 2000; what follows, up to 500; one area
 * or one tool; up to ten links, each an https address.
 */
trait ViolationTextRules
{
    /**
     * The rules of the texts, the place and the links.
     *
     * @param  string  $presence  `required` where what happened must be sent, `sometimes` for a change.
     * @param  bool  $placeNullable  Whether a place may be sent as null, to clear it.
     * @return array<string, list<mixed>>
     */
    protected function textRules(string $presence, bool $placeNullable): array
    {
        $place = $placeNullable ? ['sometimes', 'nullable', 'string', LedgerFields::ID_PATTERN] : ['sometimes', 'string', LedgerFields::ID_PATTERN];

        return [
            'happened' => [$presence, 'string', 'min:1', 'max:4000', 'regex:/\S/'],
            'wordsForPerson' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'consequence' => ['sometimes', 'nullable', 'string', 'max:500'],
            'areaId' => $place,
            'toolId' => $place,
            'links' => ['sometimes', 'list', 'max:'.ViolationFields::MOST_LINKS],
            'links.*' => ['string', 'url', 'max:2000', 'regex:/^https:\/\/\S+$/'],
        ];
    }

    /**
     * The texts and links sent, each null for one not sent.
     */
    public function text(): ViolationText
    {
        $text = fn (string $field): ?string => $this->has($field) ? trim((string) $this->validated($field)) : null;
        /** @var ?list<string> $links */
        $links = $this->has('links') ? array_values(array_map(static fn (mixed $link): string => (string) $link, (array) $this->validated('links'))) : null;

        return new ViolationText($text('happened'), $text('wordsForPerson'), $text('consequence'), $links);
    }

    /**
     * Whether a place was sent: an area, a tool, or null to clear it.
     */
    public function placeSent(): bool
    {
        return $this->has('areaId') || $this->has('toolId');
    }

    /**
     * Whether both an area and a tool were sent, which names two places.
     */
    public function placeTwice(): bool
    {
        return is_string($this->validated('areaId')) && is_string($this->validated('toolId'));
    }

    /**
     * The place sent, as the step that resolves input ids found it; nowhere where none was sent or it was cleared.
     */
    public function place(): ViolationPlace
    {
        $records = InputRecords::of($this);

        return new ViolationPlace($records->one('areaId', Area::class), $records->one('toolId', Tool::class));
    }

    /**
     * Whether a place named is on no record.
     */
    public function placeUnknown(): bool
    {
        $place = $this->place();

        return (is_string($this->validated('areaId')) && $place->area === null) || (is_string($this->validated('toolId')) && $place->tool === null);
    }
}
