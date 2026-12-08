<?php

namespace App\Transfer;

use RuntimeException;

/** The import document is not valid: wrong types, broken references, duplicate ids or values the app refuses. */
final class InvalidDocument extends RuntimeException {}
