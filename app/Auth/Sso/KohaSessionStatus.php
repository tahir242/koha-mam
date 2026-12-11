<?php

namespace App\Auth\Sso;

/** What Koha (plugin 1.2+) says about the staff session behind a MAM sign-in. */
final class KohaSessionStatus
{
    /**
     * @param  list<string>  $kohaCapabilities  Plugin capabilities, when active.
     */
    public function __construct(
        public readonly bool $active,
        public readonly array $kohaCapabilities = [],
        public readonly ?string $reason = null,
    ) {}
}
