<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Format;
use App\Support\People\GuardianView;
use App\Support\PublicId;

/**
 * A guardian as a child's record names them (docs/design.md AGE-8, PRM-15, D186): who they are and how
 * to reach them. Its fields belong to the guardian and are judged for the guardian, so their child sees
 * the name and the contact details, and a caller who may see neither of the guardian sees no entry.
 */
final readonly class Guardian implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The guardian's id (SSO-12).
     * @param  string  $name  Their display name.
     * @param  ?string  $email  The address messages to them go to.
     * @param  ?string  $phone  Their phone number.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public string $name,
        #[Visibility(VisibilityClass::Profile)] #[Format(StringFormat::Email)] public ?string $email,
        #[Visibility(VisibilityClass::Profile)] public ?string $phone,
    ) {}

    /**
     * The answer for a guardian as read.
     *
     * @param  GuardianView  $view  The guardian with the ways to reach them.
     */
    public static function of(GuardianView $view): self
    {
        return new self($view->person->publicId(), $view->person->display_name, $view->email, $view->phone);
    }

    /**
     * The guardian.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->id;
    }
}
