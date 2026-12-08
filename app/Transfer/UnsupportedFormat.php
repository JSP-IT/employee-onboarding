<?php

namespace App\Transfer;

use RuntimeException;

/** The import document is not this app's export, or it is of a newer format version than the app knows. */
final class UnsupportedFormat extends RuntimeException {}
