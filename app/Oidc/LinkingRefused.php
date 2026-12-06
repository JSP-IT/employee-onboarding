<?php

namespace App\Oidc;

use RuntimeException;

/** The person cannot be linked to a local user. The reason is a key in lang/<locale>/sso.php. */
final class LinkingRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Single sign-on linking refused: {$reason}");
    }
}
