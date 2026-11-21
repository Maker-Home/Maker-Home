<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\DocumentAudience;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\StoredFileType;
use App\Support\Admin\Words;

/**
 * A document's facts as the admin's document screens say them (docs/design.md CNT-1, CNT-4, CNT-7): who
 * can read it, a file's type and its size, and the mark that names a file in the document's text. A plan,
 * a role or a certification is named by the name the API gave for its id where the screen has it, and as
 * "a plan", "a role" or "a certification" where it has none. A value a newer server sends that this frontend does not know reads as its own words.
 */
final class DocumentWords
{
    /** The audience the forms offer for everyone, who need not sign in: the API's null. */
    public const string EVERYONE = 'everyone';

    /** What each audience the forms offer is called there, in the order they offer them. */
    public const array AUDIENCES = [
        self::EVERYONE => 'Everyone',
        'goodStanding' => 'Members in good standing',
        'goodStandingOrGrace' => 'Members in good standing or in their grace period',
        'onPlan' => 'Members on one plan',
        'roleHolders' => 'People who hold one role',
        'certificationHolders' => 'Holders of one certification',
        'courseRegistrants' => self::COURSE_REGISTRANTS,
    ];

    /** The audience of the people registered for a class of a course that carries the document, in words. */
    public const string COURSE_REGISTRANTS = 'People registered for a class of its course';

    /** What the forms say of that audience for a document no course carries yet. */
    public const string NO_COURSE_YET = 'Nobody reads it until a course carries it.';

    /**
     * Who can read a document, in a sentence's words.
     *
     * @param  ?DocumentAudience  $audience  Its audience; null for everyone.
     * @param  array<string, string>  $names  The names of plans, roles and certifications, by id, that the screen has.
     */
    public static function audience(?DocumentAudience $audience, array $names = []): string
    {
        if ($audience === null) {
            return 'Everyone';
        }
        $name = $audience->recordId !== null ? ($names[$audience->recordId] ?? null) : null;

        return match ($audience->set) {
            PeopleSetKey::GoodStanding => self::AUDIENCES['goodStanding'],
            PeopleSetKey::GoodStandingOrGrace => self::AUDIENCES['goodStandingOrGrace'],
            PeopleSetKey::OnPlan => $name !== null ? 'Members on the plan '.$name : 'Members on a plan',
            PeopleSetKey::RoleHolders => $name !== null ? 'People who hold the role '.$name : 'People who hold a role',
            PeopleSetKey::CertificationHolders => $name !== null ? 'Holders of the certification '.$name : 'Holders of a certification',
            PeopleSetKey::EventRegistrants => 'People registered for an event',
            PeopleSetKey::Instructors => 'Instructors',
            PeopleSetKey::CourseRegistrants => self::COURSE_REGISTRANTS,
            default => Words::of($audience->set),
        };
    }

    /**
     * The value of the forms' audience choice for an audience.
     *
     * @param  ?DocumentAudience  $audience  The audience; null for everyone.
     */
    public static function choiceOf(?DocumentAudience $audience): string
    {
        if ($audience === null) {
            return self::EVERYONE;
        }

        return $audience->set instanceof PeopleSetKey ? $audience->set->value : $audience->set;
    }

    /**
     * A file's type in words.
     *
     * @param  StoredFileType|string  $type  The type the API decided from its bytes.
     */
    public static function type(StoredFileType|string $type): string
    {
        return match ($type) {
            StoredFileType::Png => 'PNG picture',
            StoredFileType::Jpeg => 'JPEG picture',
            StoredFileType::Gif => 'GIF picture',
            StoredFileType::Webp => 'WebP picture',
            StoredFileType::Pdf => 'PDF document',
            StoredFileType::Text => 'Plain text',
            StoredFileType::Csv => 'CSV file',
            default => Words::of($type),
        };
    }

    /**
     * Whether a file of this type is a picture, which the text may draw.
     *
     * @param  StoredFileType|string  $type  The type the API decided from its bytes.
     */
    public static function isPicture(StoredFileType|string $type): bool
    {
        return in_array($type, [StoredFileType::Png, StoredFileType::Jpeg, StoredFileType::Gif, StoredFileType::Webp], true);
    }

    /**
     * A size in bytes as people read it: bytes under a kilobyte, then KB and MB of 1,000, to one place.
     *
     * @param  int  $bytes  The size, in bytes.
     */
    public static function size(int $bytes): string
    {
        if ($bytes < 1000) {
            return $bytes === 1 ? '1 byte' : $bytes.' bytes';
        }
        if ($bytes < 1000000) {
            return number_format($bytes / 1000, 1).' KB';
        }

        return number_format($bytes / 1000000, 1).' MB';
    }

    /**
     * The mark that puts a file in the document's text: a picture drawn where it stands, any other file a
     * link that saves it.
     *
     * @param  string  $fileId  The file's id.
     * @param  string  $name  Its name, as the mark's text.
     * @param  StoredFileType|string  $type  Its type.
     */
    public static function mark(string $fileId, string $name, StoredFileType|string $type): string
    {
        return (self::isPicture($type) ? '!' : '').'['.$name.'](file:'.$fileId.')';
    }
}
