<?php

declare(strict_types=1);

namespace Tests\Feature\PrintedCodes;

use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Services\PrintedCodes\PrintedCodes;
use App\Services\SignInPages\ReauthenticationWords;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * A printed code's text is a secret (docs/design.md LOG-3, SEC-10, AUD-9, SEC-59): once made, it is in no
 * column of any table, no audit entry, no log line and no job, and the answer that made it is the one
 * place it ever was; the record keeps its fingerprint, which the audit trail records as set and never by
 * its value. The words a reauthentication for making one gives name the person by their id alone, whoever asks,
 * exactly as an id that names nobody is named.
 */
final class PrintedCodeSecretsTest extends PrintedCodesTestCase
{
    public function test_a_codes_text_is_in_no_table_no_audit_entry_no_log_line_and_no_job_once_made(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(PrintedCodes::class);
        [, $as] = $this->signedIn(self::MAKER);
        $person = $this->people->person();

        $response = $this->callOperation('POST', $this->codesOf($person), ['label' => 'Sample tag'], $as)->assertStatus(201);
        $code = (string) $response->json('code');
        $id = (string) $response->json('printedCode.id');
        $this->callOperation('DELETE', $this->codesOf($person).'/'.$id, headers: $as)->assertStatus(200);

        $this->assertTrue($log->has('info', 'Printed code made'));
        $this->assertTrue($log->has('info', 'Printed code revoked'));
        $logged = json_encode($log->entries(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($code, $logged);
        $this->assertStringNotContainsString(substr($code, 4), $logged, 'Not even the part after the prefix.');
        $tables = array_values(DB::table('information_schema.tables')->whereRaw('table_schema = current_schema()')->where('table_type', 'BASE TABLE')->orderBy('table_name')
            ->pluck('table_name')->map(static fn (mixed $name): string => (string) $name)->all());
        $this->assertContains('printed_codes', $tables);
        $this->assertContains('jobs', $tables);
        $this->assertFalse(TableText::anyHolds($tables, substr($code, 4)), 'No column of any table holds the code.');
        $fingerprint = hash('sha256', $code);
        $this->assertSame($fingerprint, DB::table('printed_codes')->where('public_id', $id)->value('fingerprint'), 'The record keeps the fingerprint alone.');
        $this->assertFalse(TableText::anyHolds(['audit_entries', 'audit_sensitive_values', 'jobs'], $fingerprint), 'The trail and the jobs do not hold even the fingerprint.');
    }

    public function test_the_words_of_a_reauthentication_for_making_a_code_name_the_person_by_their_id_alone_to_anyone(): void
    {
        $person = $this->people->person(name: 'Sample Named Person');
        $nobody = $this->unknownId()->value;
        $words = $this->app->make(ReauthenticationWords::class);
        $mayNotSee = $this->callers->signedIn();
        $maySee = $this->callers->signedIn();
        $this->give($maySee['person'], self::MAKER);

        foreach (['a caller who may not be given the person' => $mayNotSee, 'a caller who may' => $maySee] as $who => $made) {
            $this->assertSame([$person->public_id], $words->records($this->reauthenticationFor($made, $person->public_id)), "To {$who}, the person is named by their id.");
            $this->assertSame([$nobody], $words->records($this->reauthenticationFor($made, $nobody)), "To {$who}, an id that names nobody is named the same way.");
            $this->assertSame('Make a printed code for a person, behind a reauthentication each time.', $words->action($this->reauthenticationFor($made, $person->public_id)));
        }
    }

    /**
     * The reauthentication a signed-in person asks for, to make a code for a person.
     *
     * @param  array{person: Person, session: SignInSession, client: Client, secret: string, token: string, refreshToken: string, headers: array<string, string>}  $made  The person signed in.
     * @param  string  $personId  The person's id, or one that names nobody.
     */
    private function reauthenticationFor(array $made, string $personId): Reauthentication
    {
        $asked = $this->callOperation('POST', '/api/v1/reauthenticationRequests', [
            'operationId' => 'makePrintedCode',
            'pathParameters' => ['personId' => $personId],
            'returnAddress' => $made['client']->redirect_uris[0],
            'state' => 'state-of-the-sample-client',
        ], $made['headers'])->assertStatus(201);

        return $this->stored(Reauthentication::class)->where('public_id', $asked->json('id'))->sole();
    }
}
