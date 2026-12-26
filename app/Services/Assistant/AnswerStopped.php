<?php

namespace App\Services\Assistant;

use Exception;

/**
 * The person pressed Stop or closed the page. Thrown while the answer is being passed on, to end the request behind it.
 * Not a RuntimeException: a client library takes those for a lost connection.
 */
class AnswerStopped extends Exception {}
