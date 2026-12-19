<?php

namespace App\Domain\Calendar;

use RuntimeException;

/** Another calendar read holds the calendar lock (CalendarReader::LOCK): nothing was changed; try again in a minute. */
final class FeedBusy extends RuntimeException {}
