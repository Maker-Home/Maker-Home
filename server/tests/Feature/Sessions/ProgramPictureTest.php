<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramPicture;
use App\Models\Sessions\Session;
use App\Services\Programs\ProgramPictures;
use App\Support\Sessions\CategoryDetails;
use Illuminate\Support\Facades\DB;
use Tests\Support\Files\LocalStorageInTest;

/**
 * A session's picture is its program's (docs/design.md EVT-1, EVT-38, P6): every answer of a session that
 * carries a picture carries its program's, under the program picture's id and at the program's address, read
 * through its program at each answer, for a session of a class and of an event alike, and gone once the
 * program's is removed; and a list of sessions reads their programs' pictures with no statement more,
 * however many sessions and programs it holds. On a local disk store of files of the test's own.
 */
final class ProgramPictureTest extends SessionsTestCase
{
    use LocalStorageInTest;

    private CategoryDetails $category;

    /** @var array<string, string> */
    private array $admin;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
        $this->category = $this->ground->category();
        [, $this->admin] = $this->admin();
    }

    public function test_every_answer_of_a_session_carries_its_programs_picture(): void
    {
        $program = $this->classProgram();
        $session = $this->sessions->event('Sewing class', [$this->category], self::elsewhere(), $this->at(7), ['programId' => $program->public_id, 'registration' => SessionRegistration::None]);
        $eventSession = $this->sessions->event('Open night', [$this->category], self::elsewhere(), $this->at(8), ['registration' => SessionRegistration::None]);
        $picture = $this->pictureOf($program, self::png(12, 8));
        $eventPicture = $this->pictureOf($this->programOfSession($eventSession), self::png(4, 4));
        $api = rtrim((string) config('app.url'), '/').'/api/v1';
        $answer = ['id' => $picture->public_id, 'url' => $api.'/programs/'.$program->public_id.'/pictures/'.$picture->public_id, 'width' => 12, 'height' => 8];

        $this->assertSame($answer, $this->withoutTags($this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->json('picture')), 'The session\'s page.');
        $listed = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/sessions?'.$this->span($this->category->id))->assertStatus(200)->json('items'), static fn (array $item): bool => $item['id'] === $session->public_id));
        $this->assertSame($answer, $this->withoutTags($listed[0]['picture']), 'The calendar.');
        $this->assertSame($answer, $this->withoutTags($this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $this->admin)->assertStatus(200)->json('picture')), 'The admin\'s read.');
        [, $reader] = $this->signedIn([Permission::EventsProgramView]);
        $this->assertSame($answer, $this->withoutTags($this->callOperation('GET', '/api/v1/programs/'.$program->public_id, headers: $reader)->assertStatus(200)->json('picture')), 'The program, at its own address.');
        $this->assertSame($eventPicture->public_id, $this->callOperation('GET', '/api/v1/sessions/'.$eventSession->public_id)->assertStatus(200)->json('picture.id'), 'A session of an event reads its program\'s alike.');
        $this->callOperation('GET', $answer['url'])->assertStatus(200);

        $this->app->make(ProgramPictures::class)->remove($program);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->assertJsonMissingPath('picture');
    }

    public function test_a_list_of_sessions_reads_their_programs_pictures_with_no_statement_more(): void
    {
        $one = $this->classProgram();
        $this->sessions->event('Sewing class', [$this->category], self::elsewhere(), $this->at(7), ['programId' => $one->public_id, 'registration' => SessionRegistration::None]);
        $this->pictureOf($one, self::png(2, 2));
        $session = $this->sessions->event('Open night', [$this->category], self::elsewhere(), $this->at(9), ['registration' => SessionRegistration::None]);
        $this->pictureOf($this->programOfSession($session), self::png(4, 4));
        $few = $this->pictureStatements();
        foreach ([1, 2, 3] as $more) {
            $program = $this->classProgram();
            $this->sessions->event('Sewing class', [$this->category], self::elsewhere(), $this->at($more + 7), ['programId' => $program->public_id, 'registration' => SessionRegistration::None]);
            $this->pictureOf($program, self::png(3, 3));
        }

        $many = $this->pictureStatements();

        $this->assertSame([2, 5], [$few[0], $many[0]], 'Every session of the list is given its picture.');
        $this->assertSame($few[1], $many[1], 'The same statements, however many sessions and programs.');
    }

    /**
     * A class's program for everyone, as the programs part makes one.
     */
    private function classProgram(): Program
    {
        $details = $this->ground->twoPriceProgram($this->money(0), $this->money(0), $this->money(0));

        return $this->stored(Program::class)->where('public_id', $details->id)->sole();
    }

    /**
     * The program a session is of.
     *
     * @param  Session  $session  The session.
     */
    private function programOfSession(Session $session): Program
    {
        return $this->stored(Program::class)->whereKey($session->program_id)->sole();
    }

    /**
     * Set a program's picture through the programs part.
     *
     * @param  Program  $program  The program.
     * @param  string  $bytes  The picture's bytes.
     */
    private function pictureOf(Program $program, string $bytes): ProgramPicture
    {
        $file = new \SplTempFileObject;
        $file->fwrite($bytes);
        $file->rewind();
        $set = $this->app->make(ProgramPictures::class)->set($program, $file);
        $this->assertIsArray($set);

        return $set[0];
    }

    /**
     * How many sessions of the admin's list carry a picture, and how many statements read the pictures.
     *
     * @return array{0: int, 1: int}
     */
    private function pictureStatements(): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $items = (array) $this->callOperation('GET', '/api/v1/sessions?state=draft,published,private,canceled&limit=200&categoryId='.$this->category->id, headers: $this->admin)->assertStatus(200)->json('items');
            // Whether each table is there is asked once, and is no read of the pictures.
            $statements = count(array_filter(DB::getQueryLog(), static fn (array $query): bool => (str_contains((string) $query['query'], '_pictures') && ! str_contains((string) $query['query'], 'pg_class')) || (str_contains((string) $query['query'], 'stored_files') && in_array(ProgramPictures::PURPOSE, $query['bindings'], true))));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        return [count(array_filter($items, static fn (array $item): bool => isset($item['picture']))), $statements];
    }

    /**
     * A PNG of the size given.
     *
     * @param  int  $width  Its width.
     * @param  int  $height  Its height.
     */
    private static function png(int $width, int $height): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0".str_repeat("\xFF\x80\x00", $width), $height))).$chunk('IEND', '');
    }
}
