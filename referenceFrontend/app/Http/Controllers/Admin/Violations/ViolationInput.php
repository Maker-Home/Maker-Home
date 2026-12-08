<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\Support\Admin\FormInput;
use Illuminate\Http\Request;

/**
 * What the fields every violation form shares sent (docs/design.md VIO-2, VIO-8): what happened, the words for
 * the person, what follows, where, and the links, each trimmed; an empty text read as none, and a link row left
 * empty left out. Every limit is the API's to say.
 */
final readonly class ViolationInput
{
    /** The rows' field of the links. */
    public const string LINKS = 'links';

    /** The most links a violation holds. */
    public const int MOST_LINKS = 10;

    /**
     * @param  string  $happened  What happened, as typed.
     * @param  ?string  $wordsForPerson  The words for the person; null for none.
     * @param  ?string  $consequence  What follows; null for none.
     * @param  ?string  $areaId  The area where it happened; null for none.
     * @param  ?string  $toolId  The tool where it happened; null for none.
     * @param  list<string>  $links  The links, in order.
     */
    private function __construct(
        public string $happened,
        public ?string $wordsForPerson,
        public ?string $consequence,
        public ?string $areaId,
        public ?string $toolId,
        public array $links,
    ) {}

    /**
     * Read the form.
     *
     * @param  Request  $request  The form.
     */
    public static function from(Request $request): self
    {
        $place = ViolationPlaces::chosen(FormInput::text($request, ViolationPlaces::FIELD));

        return new self(
            self::lines(FormInput::text($request, 'happened')),
            self::orNone(FormInput::text($request, 'wordsForPerson')),
            self::orNone(FormInput::text($request, 'consequence')),
            $place['areaId'],
            $place['toolId'],
            self::links($request),
        );
    }

    /**
     * The rows of the links as the form holds them, for a form drawn from a violation.
     *
     * @param  ?list<string>  $links  The violation's links; null where none was given.
     * @return array<int, array{address: string}>
     */
    public static function rows(?array $links): array
    {
        return array_map(static fn (string $address): array => ['address' => $address], $links ?? []);
    }

    /**
     * The links typed, in order, a row left empty left out.
     *
     * @param  Request  $request  The form.
     * @return list<string>
     */
    private static function links(Request $request): array
    {
        $links = [];
        foreach (FormInput::group($request, self::LINKS) as $row) {
            $address = is_array($row) && is_string($row['address'] ?? null) ? trim($row['address']) : '';
            if ($address !== '') {
                $links[] = $address;
            }
        }

        return $links;
    }

    /**
     * A text with each line ended by a line feed alone, trimmed.
     *
     * @param  string  $text  What was typed.
     */
    private static function lines(string $text): string
    {
        return trim(str_replace("\r\n", "\n", $text));
    }

    /**
     * A text trimmed, or null where nothing is left.
     *
     * @param  string  $text  What was typed.
     */
    private static function orNone(string $text): ?string
    {
        $trimmed = self::lines($text);

        return $trimmed === '' ? null : $trimmed;
    }
}
