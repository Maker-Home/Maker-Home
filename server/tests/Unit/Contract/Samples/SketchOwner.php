<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * The person who drew a sketch: a person's record, every field with its visibility class, and the id
 * and the name, which every caller of a sketch sees, always there.
 */
#[Example(['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'name' => 'Example Person'])]
final readonly class SketchOwner implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The person's id.
     * @param  string  $name  The person's name.
     * @param  ?string  $email  Where the person is written to.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public string $name,
        #[Visibility(VisibilityClass::Profile)] #[Format(StringFormat::Email)] public ?string $email,
    ) {}

    /**
     * The person whose fields these are.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->id;
    }
}
