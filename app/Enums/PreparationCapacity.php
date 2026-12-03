<?php

namespace App\Enums;

/**
 * The capacity in which an officer prepares a memo a Head of Department asked them to prepare (3 December 2026).
 * The Head chooses it when sending the request; the officer cannot change it.
 */
enum PreparationCapacity: string
{
    /** The memo is the Head's: the officer drafts it for them, and either signs as its preparer or leaves it for the Head to sign. */
    case OnBehalfOfHod = 'on_behalf_of_hod';

    /** The memo is the officer's own activity or responsibility: they complete it and sign it in their own name. */
    case ForOfficer = 'for_officer';

    public function label(): string
    {
        return match ($this) {
            self::OnBehalfOfHod => 'On behalf of the Head of Department',
            self::ForOfficer => 'For the officer\'s own activity',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::OnBehalfOfHod => 'The officer drafts the memo for you. They may sign it as its preparer, or send it to you to sign.',
            self::ForOfficer => 'The memo is the officer\'s own activity or responsibility. They complete it and sign it in their own name; you still review it and send it on.',
        };
    }

    /** Whether the officer may choose between signing themselves and leaving the signing to the Head. */
    public function officerChoosesSigner(): bool
    {
        return $this === self::OnBehalfOfHod;
    }
}
