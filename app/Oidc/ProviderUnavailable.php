<?php

namespace App\Oidc;

use RuntimeException;

/** The single sign-on provider could not be reached, or its discovery document or keys are unusable. */
final class ProviderUnavailable extends RuntimeException {}
