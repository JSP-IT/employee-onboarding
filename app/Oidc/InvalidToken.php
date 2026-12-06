<?php

namespace App\Oidc;

use RuntimeException;

/** A token from the provider failed validation, or the provider refused the authorization code. */
final class InvalidToken extends RuntimeException {}
