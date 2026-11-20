<?php

declare(strict_types=1);

namespace App\Services\PrintedCodes;

use App\Contracts\RandomSource;
use App\Models\People\Person;
use App\Models\PrintedCodes\PrintedCode;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Database\RuntimeEnvironment;
use App\Support\PrintedCodes\PrintedCodeMade;
use App\Support\PrintedCodes\PrintedCodeText;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The printed codes (docs/design.md ACC-4, SEC-10, LOG-3, D195): the one place they are made, listed,
 * revoked and found, and where a scanned text is told to be one.
 *
 * A code's text is made from 256 bits of the system's random source and handed back once, in what
 * {@see make()} answers; the record keeps its fingerprint alone, under a unique index. A person may hold
 * several, each with its label and each revoked by itself, and nothing caps them. Revoking reads the code
 * again under a lock and leaves one already revoked as it is, so a second revoke answers as the first and
 * a revoked code is never brought back. Whose a scanned text is ({@see holderAt()}) is one read by the
 * fingerprint, whatever the text's shape, so text of another shape, a code never made and a revoked code
 * cost the same. It decides nothing about access. The log names a code by its id and never by its text.
 *
 * A development environment makes its sample codes with texts it already names ({@see makeKnown()});
 * that is refused in production, where a code's text comes only from the random source.
 */
final readonly class PrintedCodes
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each change. Its default connection is asked at each call.
     * @param  RandomSource  $random  Makes each code's text.
     * @param  ClockInterface  $clock  The time now.
     * @param  CursorPager  $pager  Pages a person's codes.
     * @param  RuntimeEnvironment  $environment  Where this runs, for the codes production refuses.
     * @param  LoggerInterface  $log  Says that a code was made or revoked, by its id.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RandomSource $random,
        private ClockInterface $clock,
        private CursorPager $pager,
        private RuntimeEnvironment $environment,
        private LoggerInterface $log,
    ) {}

    /**
     * Make a code for a person. The caller has its actor set.
     *
     * @param  Person  $person  Whose it is.
     * @param  string  $label  What the admin calls it, 1 to 100 characters.
     * @return PrintedCodeMade The code and its text, which is shown this once.
     */
    public function make(Person $person, string $label): PrintedCodeMade
    {
        return $this->saveNew($person, $label, PrintedCodeText::made($this->random));
    }

    /**
     * Make a code whose text is given, as a development environment makes the sample codes it names.
     * The caller has its actor set.
     *
     * @param  Person  $person  Whose it is.
     * @param  string  $label  What it is called.
     * @param  PrintedCodeText  $text  Its text, which no code has yet.
     *
     * @throws \LogicException In production, where every code's text comes from the random source.
     */
    public function makeKnown(Person $person, string $label, PrintedCodeText $text): PrintedCodeMade
    {
        if ($this->environment->isProduction()) {
            throw new \LogicException('A printed code with a given text is made only in development and in a test run.');
        }

        return $this->saveNew($person, $label, $text);
    }

    /**
     * One page of a person's codes, revoked ones included, the newest first.
     *
     * @param  Person  $person  Whose.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<PrintedCode>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = PrintedCode::query()->where('person_id', $person->id)->orderByDesc('id');
        $found = $this->pager->page($query, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return new Page(array_values(array_filter($found->items, static fn (mixed $code): bool => $code instanceof PrintedCode)), $found->nextCursor);
    }

    /**
     * Revoke a code: it stops working now and is never brought back. One revoked already is left as it
     * is. The caller has its actor set.
     *
     * @param  PrintedCode  $code  The code the path named, read before the transaction.
     * @return PrintedCode The code as it now stands.
     */
    public function revoke(PrintedCode $code): PrintedCode
    {
        return $this->connections->connection()->transaction(function () use ($code): PrintedCode {
            $locked = PrintedCode::query()->whereKey($code->id)->lockForUpdate()->firstOrFail();
            if ($locked->revoked_at !== null) {
                return $locked;
            }
            $locked->revoked_at = CarbonImmutable::instance($this->clock->now())->utc();
            $locked->save();
            $this->log->info('Printed code revoked', ['printedCodeId' => $locked->public_id]);

            return $locked;
        });
    }

    /**
     * A person's code by its public id, revoked or not.
     *
     * @param  Person  $person  Whose it must be.
     * @param  string  $publicId  The id as a path gave it.
     * @return ?PrintedCode Null where no code of that person has the id.
     */
    public function ofPerson(Person $person, string $publicId): ?PrintedCode
    {
        if (PublicId::fromText($publicId) instanceof Refusal) {
            return null;
        }

        return PrintedCode::query()->where('public_id', $publicId)->where('person_id', $person->id)->first();
    }

    /**
     * The code a text is, revoked or not, as the samples ask so as not to make one twice.
     *
     * @param  PrintedCodeText  $text  The text.
     */
    public function ofText(PrintedCodeText $text): ?PrintedCode
    {
        return PrintedCode::query()->where('fingerprint', $text->fingerprint())->first();
    }

    /**
     * The person a scanned text is a working printed code of, at a moment: one read, by the fingerprint's
     * unique index, for every text whatever its shape, joined to the person the code names now.
     *
     * @param  string  $presented  The text exactly as it was shown.
     * @param  \DateTimeImmutable  $at  The moment it was shown.
     * @return ?PublicId Null for text that is no code, a code never made, and one not working at that moment.
     */
    public function holderAt(#[\SensitiveParameter] string $presented, \DateTimeImmutable $at): ?PublicId
    {
        $code = PrintedCode::query()
            ->join('people', 'people.id', '=', 'printed_codes.person_id')
            ->where('printed_codes.fingerprint', PrintedCodeText::fingerprintOf($presented))
            ->first(['printed_codes.created_at', 'printed_codes.revoked_at', 'people.public_id as holder_public_id']);
        if ($code === null || ! $code->worksAt($at)) {
            return null;
        }
        $holder = PublicId::fromText((string) $code->getAttribute('holder_public_id'));

        return $holder instanceof PublicId ? $holder : null;
    }

    /**
     * Move a merged person's codes to the person kept, through the audit path (MEM-14).
     *
     * @param  Person  $from  The person merged.
     * @param  Person  $to  The person kept.
     */
    public function moveCodes(Person $from, Person $to): void
    {
        foreach (PrintedCode::query()->where('person_id', $from->id)->orderBy('id')->get() as $code) {
            $code->person_id = $to->id;
            $code->save();
        }
    }

    /**
     * Save a new code with its text's fingerprint, in one transaction.
     *
     * @param  Person  $person  Whose it is.
     * @param  string  $label  What it is called.
     * @param  PrintedCodeText  $text  Its text.
     */
    private function saveNew(Person $person, string $label, PrintedCodeText $text): PrintedCodeMade
    {
        return $this->connections->connection()->transaction(function () use ($person, $label, $text): PrintedCodeMade {
            $code = new PrintedCode([
                'person_id' => $person->id,
                'label' => $label,
                'fingerprint' => $text->fingerprint(),
                'revoked_at' => null,
            ]);
            $code->save();
            $this->log->info('Printed code made', ['printedCodeId' => $code->public_id, 'personId' => $person->public_id]);

            return new PrintedCodeMade($code, $text);
        });
    }
}
