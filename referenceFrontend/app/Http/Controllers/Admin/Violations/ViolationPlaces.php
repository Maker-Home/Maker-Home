<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\Violation;
use App\Http\Controllers\Admin\Sessions\AreaChoices;

/**
 * The Where of a violation's form (docs/design.md VIO-2, VIO-9, ACC-29): one choice of an area or a tool, each
 * a value of its own, `area:` or `tool:` and the id, drawn as a select whose areas and tools stand under their
 * groups' words, and Nowhere in particular first. The areas and tools are those the person may see
 * ({@see AreaChoices}, {@see ToolChoices}), asked together with the page's other reads.
 */
final readonly class ViolationPlaces
{
    /** The field of the form. */
    public const string FIELD = 'place';

    /** What a place left unchosen says. */
    public const string NOWHERE = 'Nowhere in particular';

    /**
     * @param  AreaChoices  $areas  The areas the person may see.
     * @param  ToolChoices  $tools  The tools the person may see.
     */
    public function __construct(
        private AreaChoices $areas,
        private ToolChoices $tools,
    ) {}

    /**
     * Ask for both reads in the request's pool.
     */
    public function ask(): void
    {
        $this->areas->ask();
        $this->tools->ask();
    }

    /**
     * The select's options: Nowhere in particular, then the areas and the tools under their groups' words. A
     * place the violation names that is not among them is kept, by its name, so a save never drops it.
     *
     * @param  ?Violation  $violation  The violation, whose place is kept; null on Record violation.
     * @return array<string, string|array<string, string>>
     */
    public function options(?Violation $violation = null): array
    {
        $areas = [];
        foreach ($this->areas->choices() ?? [] as $id => $name) {
            $areas['area:'.$id] = $name;
        }
        $tools = [];
        foreach ($this->tools->choices() ?? [] as $id => $name) {
            $tools['tool:'.$id] = $name;
        }
        if ($violation?->area !== null) {
            $areas['area:'.$violation->area->id] ??= $violation->area->name;
        }
        if ($violation?->tool !== null) {
            $tools['tool:'.$violation->tool->id] ??= $violation->tool->name;
        }

        return array_filter(['' => self::NOWHERE, 'Areas' => $areas, 'Tools' => $tools], static fn (string|array $option): bool => $option !== []);
    }

    /**
     * The value of the select for a violation's place.
     *
     * @param  ?Violation  $violation  The violation; null for none.
     */
    public static function valueOf(?Violation $violation): string
    {
        return match (true) {
            $violation?->tool !== null => 'tool:'.$violation->tool->id,
            $violation?->area !== null => 'area:'.$violation->area->id,
            default => '',
        };
    }

    /**
     * The area and the tool a value of the select names: at most one of the two.
     *
     * @param  string  $value  What the select sent.
     * @return array{areaId: ?string, toolId: ?string}
     */
    public static function chosen(string $value): array
    {
        return match (true) {
            str_starts_with($value, 'area:') && strlen($value) > 5 => ['areaId' => substr($value, 5), 'toolId' => null],
            str_starts_with($value, 'tool:') && strlen($value) > 5 => ['areaId' => null, 'toolId' => substr($value, 5)],
            default => ['areaId' => null, 'toolId' => null],
        };
    }
}
