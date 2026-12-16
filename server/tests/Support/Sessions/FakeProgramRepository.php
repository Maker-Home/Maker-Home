<?php

declare(strict_types=1);

namespace Tests\Support\Sessions;

use App\Contracts\Sessions\ProgramRepository;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use App\Support\Sessions\AgeLines;
use App\Support\Sessions\PricingLevelDetails;
use App\Support\Sessions\ProgramDetails;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\WhoCanCome;

/**
 * The programs a test adds, for a test of a part that reads programs through their contract alone. Each
 * program is given the next row key and a random public id, as the programs part gives them. A default
 * left out is null, as a program's is.
 */
final class FakeProgramRepository implements ProgramRepository
{
    /** @var array<int, ProgramDetails> Each program added, by its row key. */
    private array $programs = [];

    /**
     * Add a program, its facts in the order the facts take them.
     *
     * @param  string  $name  Its name: a placeholder, never a real program's.
     * @param  string  $description  Its description, as plain text.
     * @param  ?Money  $memberPrice  Its default member's price, or null for none.
     * @param  ?Money  $nonmemberPrice  Its default nonmember's price, or null for none.
     * @param  ?Money  $materialsFee  Its default materials fee, or null for none.
     * @param  ?int  $lengthSeconds  Its default length in seconds, or null for none.
     * @param  ?int  $seats  Its default number of seats, or null for none.
     * @param  AgeLines  $ageLines  Its lines; none, so every band reads alone, where left out.
     * @param  bool  $retired  Whether it is retired.
     * @param  ProgramAudience  $audience  Who every session of it is for.
     * @param  list<int>  $categoryKeys  Its categories' row keys.
     * @return ProgramDetails The program added.
     */
    public function add(
        string $name = 'Safety class one',
        string $description = 'A sample program.',
        ?Money $memberPrice = null,
        ?Money $nonmemberPrice = null,
        ?Money $materialsFee = null,
        ?int $lengthSeconds = null,
        ?int $seats = null,
        AgeLines $ageLines = new AgeLines([]),
        bool $retired = false,
        ProgramAudience $audience = ProgramAudience::Everyone,
        array $categoryKeys = [],
    ): ProgramDetails {
        $program = new ProgramDetails(
            count($this->programs) + 1,
            PublicId::fromStream(random_bytes(...))->value,
            $name,
            $description,
            [new PricingLevelDetails((count($this->programs) + 1) * 10, PublicId::fromStream(random_bytes(...))->value, 0, null, null, $memberPrice, $nonmemberPrice, $materialsFee, null, false)],
            $lengthSeconds,
            $seats,
            new WhoCanCome($audience, $ageLines),
            $categoryKeys,
            $retired,
            SessionAccess::starting(),
            ProgramType::ClassProgram,
        );
        $this->programs[$program->key] = $program;

        return $program;
    }

    /**
     * The program a public id names, retired or not.
     *
     * @param  string  $programId  The program's public id.
     */
    #[\Override]
    public function find(string $programId): ?ProgramDetails
    {
        foreach ($this->programs as $program) {
            if ($program->id === $programId) {
                return $program;
            }
        }

        return null;
    }

    /**
     * The programs that row keys name, retired ones included.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, ProgramDetails>
     */
    #[\Override]
    public function getByKeys(array $keys): array
    {
        return array_intersect_key($this->programs, array_flip($keys));
    }

    /**
     * The name of every program added that is not retired, by its public id.
     *
     * @return array<string, string>
     */
    #[\Override]
    public function listNamesInUse(): array
    {
        $names = [];
        foreach ($this->programs as $program) {
            if (! $program->retired) {
                $names[$program->id] = $program->name;
            }
        }

        return $names;
    }
}
