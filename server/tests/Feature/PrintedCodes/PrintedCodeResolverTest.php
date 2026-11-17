<?php

declare(strict_types=1);

namespace Tests\Feature\PrintedCodes;

use App\Enums\Access\AccessCredentialType;
use App\Services\Access\CredentialResolvers;
use App\Services\PrintedCodes\PrintedCodeResolver;
use App\Services\PrintedCodes\PrintedCodes;
use App\Support\Access\ResolvedCredential;
use Illuminate\Support\Facades\DB;

/**
 * Whose a scanned text is, as a printed code (docs/design.md ACC-4, SEC-10, LOG-3): a code made resolves to
 * its person through the registry of credentials; a revoked code, a code never made, text of another
 * shape and a text of 512 characters resolve to nobody, and each costs the same one read, so nothing tells
 * them apart; a code answers for the moment it is asked about; and an empty text is no credential.
 */
final class PrintedCodeResolverTest extends PrintedCodesTestCase
{
    public function test_the_printed_code_is_a_type_of_credential_and_a_code_made_resolves_to_its_person(): void
    {
        $person = $this->people->person();
        $made = $this->codes->code($person);

        $this->assertContains(AccessCredentialType::PrintedCode, $this->app->make(CredentialResolvers::class)->types());
        $resolved = $this->app->make(CredentialResolvers::class)->resolve($made->text->text(), now()->toDateTimeImmutable());
        $this->assertInstanceOf(ResolvedCredential::class, $resolved);
        $this->assertSame([AccessCredentialType::PrintedCode, $person->public_id], [$resolved->type, $resolved->personId->value]);
    }

    public function test_text_that_is_no_working_code_resolves_to_nobody_each_by_the_same_one_read(): void
    {
        $working = $this->codes->code()->text->text();
        $texts = [
            'a revoked code' => $this->codes->revoked()->text->text(),
            'a code never made' => 'mhc_'.str_repeat('Q', 43),
            'text of another shape' => 'not a code at all',
            'a key\'s text' => 'mhk_devBenchRead_sampleReaderKeyForDevelopmentUse',
            'a text of 512 characters' => str_repeat('z', 512),
            'a code with its line ending' => $working."\r\n",
        ];
        $resolver = $this->app->make(PrintedCodeResolver::class);
        $statements = [];
        foreach (['a working code' => $working, ...$texts] as $what => $text) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $resolved = $resolver->resolve($text, now()->toDateTimeImmutable());
            $statements[$what] = array_map(static fn (array $query): string => (string) $query['query'], DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertSame($what === 'a working code', $resolved !== null, "{$what} resolves only where it is a working code.");
        }

        foreach ($statements as $what => $read) {
            $this->assertSame($statements['a working code'], $read, "{$what} costs the one read a working code does.");
        }
        $this->assertCount(1, $statements['a working code']);
    }

    public function test_a_code_answers_for_the_moment_it_is_asked_about(): void
    {
        $this->travelTo(now()->subHour());
        $made = $this->codes->code();
        $this->travelBack();
        $revoked = $this->app->make(PrintedCodes::class)->revoke($made->code);
        $resolver = $this->app->make(PrintedCodeResolver::class);
        $text = $made->text->text();

        $this->assertNotNull($revoked->revoked_at);
        $this->assertNull($resolver->resolve($text, $made->code->created_at->subMinute()), 'Before it was made, it was nobody\'s.');
        $this->assertNotNull($resolver->resolve($text, $made->code->created_at->addMinute()), 'While it worked, it was its person\'s.');
        $this->assertNull($resolver->resolve($text, $revoked->revoked_at), 'From the moment it was revoked, it is nobody\'s.');
    }

    public function test_an_empty_text_is_no_credential(): void
    {
        $this->assertThrows(fn (): mixed => $this->app->make(PrintedCodeResolver::class)->resolve('', now()->toDateTimeImmutable()), \InvalidArgumentException::class);
        $this->assertThrows(fn (): mixed => $this->app->make(CredentialResolvers::class)->resolve('', now()->toDateTimeImmutable()), \InvalidArgumentException::class);
    }
}
