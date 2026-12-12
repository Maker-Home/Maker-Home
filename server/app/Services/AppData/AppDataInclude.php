<?php

declare(strict_types=1);

namespace App\Services\AppData;

use App\Contracts\Includes\GrantedToSome;
use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\SignIn\CurrentTokenInclude;
use App\Http\Resources\AppData\AppData;
use App\Models\People\Person;
use App\Services\SignIn\ClientService;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\SignIn\CurrentAccessToken;
use Illuminate\Routing\Router;

/**
 * What the calling app keeps about the person as an include of the read of who is calling (docs/design.md API-25,
 * API-27, R577): the one JSON object readAppData answers for that app, an empty object where nothing is kept, so a
 * frontend draws its frame from one call. The app is the one the token in use was issued through. A token issued
 * through no app, a personal token, calls through none: it is not given the include, which is left out of
 * everything with no fault ({@see isGrantedTo()}), and readAppData, which names its app, reads it instead.
 */
final readonly class AppDataInclude implements GrantedToSome, RecordInclude
{
    /** The statements it reads in: the app, and its row for the person. */
    private const int STATEMENTS = 2;

    /**
     * @param  AppDataService  $appData  What apps keep.
     * @param  ClientService  $clients  The app the token was issued through.
     * @param  Router  $router  The call being answered, which carries its token.
     */
    public function __construct(
        private AppDataService $appData,
        private ClientService $clients,
        private Router $router,
    ) {}

    /**
     * Its name: appData.
     */
    #[\Override]
    public function name(): CurrentTokenInclude
    {
        return CurrentTokenInclude::AppData;
    }

    /**
     * readAppData's own permission: the person's own app data, which only they hold.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersAppDataMineView];
    }

    /**
     * It asks no reauthentication, as readAppData asks none.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * readAppData's own scopes.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything];
    }

    /**
     * The person's profile class, which readAppData names of the person its path names.
     */
    #[\Override]
    public function getVisibilityClass(): VisibilityClass
    {
        return VisibilityClass::Profile;
    }

    /**
     * Two: the app, and its row for the person.
     */
    #[\Override]
    public function statements(): int
    {
        return self::STATEMENTS;
    }

    /**
     * None: it is an object.
     */
    #[\Override]
    public function getListOperationId(): ?string
    {
        return null;
    }

    /**
     * None: it is an object.
     */
    #[\Override]
    public function size(): ?int
    {
        return null;
    }

    /**
     * readAppData's answer.
     *
     * @return class-string<AppData>
     */
    #[\Override]
    public function resource(): string
    {
        return AppData::class;
    }

    /**
     * Whether the token in use was issued through an app, whose data it is given.
     *
     * @param  object  $record  The person who is calling.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function isGrantedTo(object $record, Caller $caller): bool
    {
        return $this->clientId() !== null;
    }

    /**
     * What the calling app keeps about the person.
     *
     * @param  object  $record  The person who is calling, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return AppData|Refusal A refusal with code `notFound` where the app was removed meanwhile, which leaves it out.
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): AppData|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The app data is an include of who is calling, a person.');
        }
        $clientId = $this->clientId();
        $client = $clientId === null ? null : $this->clients->find($clientId);
        if ($client === null) {
            return new Refusal(RefusalCode::NotFound, 'That was not found.', 'The app the token in use was issued through is not registered.');
        }

        return AppData::of($record, $client, $this->appData->read($record, $client));
    }

    /**
     * The public id of the app the token in use was issued through; null for one issued through none.
     */
    private function clientId(): ?string
    {
        return CurrentAccessToken::of($this->router->getCurrentRequest())?->clientId;
    }
}
