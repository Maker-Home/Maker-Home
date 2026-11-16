<?php

declare(strict_types=1);

namespace Tests\Feature\PrintedCodes;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\PrintedCodes\MakePrintedCodeRequest;
use App\Models\People\Person;
use App\Services\Access\CredentialResolvers;
use Database\Fixtures\PrintedCodeFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * The base of the printed codes part's integration and operation tests, on the memberships part's base: a
 * person acting, every setting at its default as values a test can change, reauthentications the test gives,
 * real callers and the real permission function over real roles.
 */
abstract class PrintedCodesTestCase extends MembershipsTestCase
{
    /** What an admin who makes codes holds: the codes, and the names of the people they are for. */
    protected const array MAKER = [Permission::AccessPrintedCodeManage, Permission::AccessPrintedCodeView, Permission::MembersPersonView];

    protected PrintedCodeFixture $codes;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->codes = $this->app->make(PrintedCodeFixture::class);
    }

    /**
     * Call an operation, as the base class does, forgetting the form request of making a code after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(MakePrintedCodeRequest::class);

        return $response;
    }

    /**
     * The path of a person's printed codes.
     *
     * @param  Person|string  $person  The person, or an id in their place.
     */
    protected function codesOf(Person|string $person): string
    {
        return '/api/v1/people/'.($person instanceof Person ? $person->public_id : $person).'/printedCodes';
    }

    /**
     * Whose a text is, by the registry of credentials, now.
     *
     * @param  string  $text  The text.
     */
    protected function holderOf(string $text): ?string
    {
        return $this->app->make(CredentialResolvers::class)->resolve($text, now()->toDateTimeImmutable())?->personId->value;
    }

    /**
     * How many refusals of a permission are counted against a person.
     *
     * @param  Person  $person  The person calling.
     */
    protected function refusals(Person $person): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->where('subject', 'person:'.$person->public_id)->sum('count');
    }
}
