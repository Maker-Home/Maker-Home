<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Models\Tools\Tool;
use Illuminate\Database\Eloquent\Model;

/**
 * The types of record a cell of a table on a plugin's page may name (INT-6), each the word the contract's
 * `x-references` carries for it. A plugin names a record by its id, and the core reads its name.
 */
enum PluginReferenceType: string
{
    /** A person. */
    case Person = 'person';

    /** A membership plan. */
    case Plan = 'plan';

    /** A program, a class or an event. */
    case Program = 'program';

    /** A session of a program. */
    case Session = 'session';

    /** A certification. */
    case Certification = 'certification';

    /** A tool. */
    case Tool = 'tool';

    /** An area. */
    case Area = 'area';

    /** A role. */
    case Role = 'role';

    /**
     * The model a record of the type is read from.
     *
     * @return class-string<Model>
     */
    public function model(): string
    {
        return match ($this) {
            self::Person => Person::class,
            self::Plan => Plan::class,
            self::Program => Program::class,
            self::Session => Session::class,
            self::Certification => Certification::class,
            self::Tool => Tool::class,
            self::Area => Area::class,
            self::Role => Role::class,
        };
    }
}
