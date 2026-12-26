<?php

declare(strict_types=1);

namespace App\Http\Requests\BillingSwitch;

use App\Enums\Memberships\MembershipBiller;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of switching a membership's biller (MIG-14, MIG-7): who bills it from today,
 * and why. Whether the membership can be switched is the operation's to answer; the input is well formed
 * either way.
 */
#[Example(['billedBy' => 'here', 'reason' => 'Payer saved a card and asked to move.'])]
#[Describes('Who bills the membership from today: this system (`here`), or the import source (`importSource`), which hands it back.', field: 'billedBy')]
#[Describes('Why, as the admin writes it. Needed to hand a membership back; to switch one here, it lets a payer with no card saved be switched. Kept with the membership.', field: 'reason')]
final class SwitchMembershipBillerRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'billedBy' => ['required', Rule::enum(MembershipBiller::class)],
            'reason' => ['sometimes', 'nullable', 'string', 'min:1', 'max:500'],
        ];
    }

    /** Who bills it from today. */
    public function billedBy(): MembershipBiller
    {
        return MembershipBiller::from((string) $this->validated('billedBy'));
    }

    /** Why, as the admin wrote it; null for none. */
    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
    }
}
