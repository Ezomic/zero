<?php

namespace App\Services\Assistant;

use RuntimeException;

/** A tool call that cannot be done; the message goes back to Claude as an error result. */
class ToolFailed extends RuntimeException {}
