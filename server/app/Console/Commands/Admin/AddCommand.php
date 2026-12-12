<?php

declare(strict_types=1);

namespace App\Console\Commands\Admin;

use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Services\SignInPages\AdminAdditions;
use App\Services\SignInPages\SignInAccounts;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SignInPages\IssuedLink;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Adds a system admin and prints their one-time set-up link (docs/design.md OPS-31, D144, SEC-61): the
 * first one, a new one, or one to restore access when no system admin can sign in.
 *
 * The address names the admin: the person who signs in with it, or, with `--person`, a person on file
 * who has a sign-in address; otherwise a new person is made with that address as their sign-in address,
 * named `--name`. The person is given a role that carries the global admin permission, and the link,
 * printed once and kept nowhere, lets them choose their password on the sign-in pages. A person on file
 * is named first, by name, id and sign-in address, with whether their second factor will be reset, and
 * on a terminal the command asks to confirm before anything is done; `--person` with an address that is
 * not that person's sign-in address is refused. A person on file who has a second factor has it reset,
 * so an admin who lost theirs signs in again from the link and sets up a new one (SEC-61). The writes
 * name the person they are made for with `--for`; only while nobody is a system admin may it be left
 * out, and the first admin's writes are then made for that admin.
 *
 *     mh admin add admin@example.org --name="Sample Admin"
 *     mh admin add admin@example.org --name="Sample Admin" --for=<person id>
 *     mh admin add admin@example.org --person=<person id> --for=<person id>
 */
#[Signature('mh:admin:add
    {address : The email address the admin signs in with}
    {--name= : The name of a person created here}
    {--person= : The id of a person on file to make a system admin, in place of the address\'s}
    {--for= : The id of the person the change is made for; left out only for the first system admin}')]
#[Description('Add a system admin and print their one-time set-up link')]
final class AddCommand extends Command
{
    /**
     * Add the admin.
     *
     * @param  AdminAdditions  $additions  Makes the admin and the link.
     * @param  PersonRepository  $people  Finds the person `--person` names.
     * @param  SignInAccounts  $accounts  Finds the person the address names.
     * @param  SignInAddressRepository  $signInAddresses  The sign-in address of a person on file.
     */
    public function handle(AdminAdditions $additions, PersonRepository $people, SignInAccounts $accounts, SignInAddressRepository $signInAddresses): int
    {
        $for = $this->personOption('for');
        if ($for instanceof Refusal) {
            return $this->refused('--for: '.$for->message);
        }
        $named = $this->personOption('person');
        if ($named instanceof Refusal) {
            return $this->refused('--person: '.$named->message);
        }
        $address = trim((string) $this->argument('address'));

        $person = $named === null ? $accounts->byAddress($address) : $people->find($named->value);
        if ($named !== null && $person === null) {
            return $this->refused('No person was found with the id --person names.');
        }
        if ($person !== null) {
            $signInAddress = $signInAddresses->findForPerson($person)?->value;
            if ($named !== null && ($signInAddress === null || mb_strtolower($signInAddress) !== mb_strtolower($address))) {
                return $this->refused('The address is not the sign-in address of the person --person names.');
            }
            $reset = $additions->resetsSecondFactorOf($person);
            $this->line("This makes a person on file a system admin: {$person->display_name} ({$person->public_id}), who signs in with ".($signInAddress ?? 'no address').'.');
            $this->line($reset
                ? 'Their second factor will be reset: every factor and recovery code of theirs is removed and they are signed out everywhere.'
                : 'They have no second factor, so none is reset.');
            if ($this->input->isInteractive() && ! $this->confirm('Continue?', false)) {
                $this->line('Nothing was done.');

                return self::FAILURE;
            }
            $added = $additions->addExisting($person, $for);
        } else {
            $name = $this->option('name');
            $name = is_string($name) ? trim($name) : '';
            if ($name === '' && $this->input->isInteractive()) {
                $answer = $this->ask('The new admin\'s name');
                $name = is_string($answer) ? trim($answer) : '';
            }
            $added = $additions->addNew($name, $address, $for);
        }
        if ($added instanceof Refusal) {
            return $this->refused($added->message);
        }

        if ($added['reset']) {
            $this->line('Their second factor was reset.');
        }

        return $this->printed($added['person']->public_id, $added['person']->display_name, $added['link']);
    }

    /**
     * A person's id given as an option; null when it was not given.
     *
     * @param  string  $option  The option's name.
     */
    private function personOption(string $option): PublicId|Refusal|null
    {
        $value = $this->option($option);

        return is_string($value) && $value !== '' ? PublicId::fromText($value) : null;
    }

    /**
     * Print the admin and the link.
     *
     * @param  string  $personId  The admin's id.
     * @param  string  $name  Their name.
     * @param  IssuedLink  $link  The set-up link.
     */
    private function printed(string $personId, string $name, IssuedLink $link): int
    {
        $this->info("{$name} ({$personId}) is a system admin.");
        $this->line('Give them this link. It works once, until '.$link->link->expires_at->toIso8601String().', and lets them choose their password:');
        $this->line($link->address);

        return self::SUCCESS;
    }

    /**
     * Say why nothing was done.
     *
     * @param  string  $why  The reason.
     */
    private function refused(string $why): int
    {
        $this->error($why.' Nothing was done.');

        return self::FAILURE;
    }
}
