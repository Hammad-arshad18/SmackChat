<?php

namespace App\Support;

use RuntimeException;

/** A stored file that is not what its name says: not encrypted, changed, or cut short. Not storage being away. */
class DamagedFile extends RuntimeException {}
