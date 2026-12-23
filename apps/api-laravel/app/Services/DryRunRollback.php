<?php

namespace App\Services;

use RuntimeException;

/** Thrown at the end of a dry run to roll its transaction back: everything ran for real, nothing is kept. */
final class DryRunRollback extends RuntimeException {}
