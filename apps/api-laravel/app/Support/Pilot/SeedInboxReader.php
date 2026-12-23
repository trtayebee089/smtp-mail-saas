<?php

namespace App\Support\Pilot;

/**
 * Opens a seed inbox over IMAP. Bound as 'pilot.seed_reader' in tests so nothing leaves the machine
 * (see App\Services\Placement::reader()).
 */
interface SeedInboxReader
{
    /**
     * Connects and signs in. Throws when the server cannot be reached or refuses the login.
     *
     * @param  array{host: string, port: int, user: string, pass: string}  $o
     */
    public function connect(array $o): SeedInboxSession;
}
