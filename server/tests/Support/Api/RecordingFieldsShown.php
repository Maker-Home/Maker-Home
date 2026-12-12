<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\Permissions\FieldsShownByRole;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;
use App\Support\PublicId;

/**
 * What the answer writer told of the fields it wrote, recorded: each person's id with the values of the
 * classes written, in the order told.
 */
final class RecordingFieldsShown implements FieldsShownByRole
{
    /** @var list<array{0: string, 1: list<string>}> */
    public array $told = [];

    /**
     * Record what was told.
     *
     * @param  Caller  $caller  Who was answered.
     * @param  PublicId  $personId  Whose fields they were.
     * @param  list<VisibilityClass>  $classes  The classes written.
     */
    #[\Override]
    public function recordShown(Caller $caller, PublicId $personId, array $classes): void
    {
        $this->told[] = [$personId->value, array_map(static fn (VisibilityClass $class): string => $class->value, $classes)];
    }
}
