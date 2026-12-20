<?php

namespace App\Domain\Ai;

use RuntimeException;

/** The model declined to answer (stop reason "refusal"), as opposed to an error on the way. */
final class AiRefusal extends RuntimeException {}
