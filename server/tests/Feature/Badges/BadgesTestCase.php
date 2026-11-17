<?php

declare(strict_types=1);

namespace Tests\Feature\Badges;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Http\Requests\Badges\EnrollBadgeRequest;
use App\Http\Requests\PagedListRequest;
use App\Models\Badges\BadgeEnrollment;
use App\Models\People\Person;
use App\Services\Badges\BadgeEnrollments;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Access\AccessTestCase;
use Tests\Support\Api\RecordingHookAnnouncer;
use Tests\Support\Badges\PhoneKey;

/**
 * The base of the badges part's tests: the access part's, every step real, with the hooks recorded. A
 * phone is a sodium key pair, enrolled through the badges part's own service, and its codes are signed by
 * that key, of the full production shape.
 */
abstract class BadgesTestCase extends AccessTestCase
{
    protected RecordingHookAnnouncer $hooks;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->hooks = new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class));
        $this->app->instance(HookAnnouncer::class, $this->hooks);
        $this->app->forgetInstance(BadgeEnrollments::class);
    }

    /**
     * Call an operation, as the base class does, forgetting the badge's form requests after it.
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
        $this->app->forgetInstance(EnrollBadgeRequest::class);
        $this->app->forgetInstance(PagedListRequest::class);

        return $response;
    }

    /**
     * A phone enrolled for a person through the part's service.
     *
     * @param  Person  $person  Whose it is.
     * @return array{key: PhoneKey, enrollment: BadgeEnrollment}
     */
    protected function phoneOf(Person $person): array
    {
        $key = PhoneKey::make();
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($person, $key->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);

        return ['key' => $key, 'enrollment' => $enrollment];
    }

    /**
     * A code of an enrolled phone, made a number of seconds before now.
     *
     * @param  array{key: PhoneKey, enrollment: BadgeEnrollment}  $phone  The phone.
     * @param  Person  $person  The person the code names.
     * @param  int  $secondsAgo  How long ago the phone made it; negative for ahead of the server's clock.
     */
    protected function codeOfPhone(array $phone, Person $person, int $secondsAgo = 1): string
    {
        return $phone['key']->code($person->public_id, $phone['enrollment']->public_id, now()->getTimestamp() - $secondsAgo);
    }

    /**
     * The path of a person's enrollments.
     *
     * @param  Person|string  $person  The person, or an id in their place.
     */
    protected function enrollmentsOf(Person|string $person): string
    {
        return '/api/v1/people/'.($person instanceof Person ? $person->public_id : $person).'/badgeEnrollments';
    }

    /**
     * The hooks of one name announced so far.
     *
     * @param  HookName  $name  The hook.
     * @return list<array<string, string|int|bool|null>>
     */
    protected function announced(HookName $name): array
    {
        $about = [];
        foreach ($this->hooks->announced as [$hook, $facts]) {
            if ($hook === $name) {
                $about[] = $facts;
            }
        }

        return $about;
    }
}
