<?php

namespace App\Support\Dns;

use RuntimeException;

/** The resolver could not be reached or answered SERVFAIL: the record may well exist, so nothing is concluded. */
class TemporaryDnsError extends RuntimeException {}
