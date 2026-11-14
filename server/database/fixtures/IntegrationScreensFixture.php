<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\RandomSource;
use App\Enums\Catalogue\HookName;
use App\Models\Hooks\WebhookSubscription;
use App\Models\People\Person;
use App\Services\Hooks\WebhookSubscriptions;
use Illuminate\Database\ConnectionInterface;

/**
 * What the browser specs of the admin screens for providers, hooks, notifications and imports need
 * (docs/codingStandards.md, Browser tests), built through production services: a system admin who signs
 * in with a password and an authenticator app, and an outgoing webhook subscription at an address of its own. The providers, the
 * catalogue of notifications and the import sources are the installation's own, so a spec reads them
 * from the screens and makes none.
 *
 * The caller sets who is acting, as with {@see PersonFixture}.
 */
final readonly class IntegrationScreensFixture
{
    /** The letters a subscription's address is made unique with. */
    private const string ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

    /**
     * @param  SignInPagesFixture  $signIns  Makes a person who signs in with a password.
     * @param  SecondFactorPagesFixture  $secondFactors  Sets their authenticator app up.
     * @param  SystemAdmins  $systemAdmins  Makes them a system admin.
     * @param  WebhookSubscriptions  $subscriptions  Subscribes an address.
     * @param  ConnectionInterface  $database  The transaction a subscription is saved in.
     * @param  RandomSource  $random  Makes each address unique.
     */
    public function __construct(
        private SignInPagesFixture $signIns,
        private SecondFactorPagesFixture $secondFactors,
        private SystemAdmins $systemAdmins,
        private WebhookSubscriptions $subscriptions,
        private ConnectionInterface $database,
        private RandomSource $random,
    ) {}

    /**
     * A system admin who signs in with a password and an authenticator app: every permission the admin
     * screens ask is theirs. The app's secret and the recovery codes are answered so a spec can give the
     * second factor.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, authenticatorSecret: string, recoveryCodes: list<string>}
     */
    public function admin(string $password): array
    {
        $made = $this->signIns->withPassword($password);
        $this->systemAdmins->make($made['person']);
        $app = $this->secondFactors->authenticatorFor($made['person']);

        return [...$made, 'authenticatorSecret' => $app['secret'], 'recoveryCodes' => $app['recoveryCodes']];
    }

    /**
     * An outgoing webhook subscription to one hook, at an address of its own under example.org, which
     * carries no personal data.
     *
     * @return array{subscription: WebhookSubscription, address: string}
     */
    public function subscription(): array
    {
        $address = 'https://hooks-'.$this->tail().'.example.org/in';
        $added = $this->database->transaction(fn (): WebhookSubscription => $this->subscriptions->add($address, [HookName::PersonCreated], false)->subscription);

        return ['subscription' => $added, 'address' => $address];
    }

    /**
     * Random letters and digits that make a name unique.
     */
    private function tail(): string
    {
        $tail = '';
        for ($index = 0; $index < 12; $index++) {
            $tail .= self::ALPHABET[$this->random->integer(0, strlen(self::ALPHABET) - 1)];
        }

        return $tail;
    }
}
