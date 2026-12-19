<?php

namespace App\Domain\Calendar;

use RuntimeException;

/** The calendar was unticked (or belonged to another account) while it was being read: its entries aren't put back. */
final class SourceGone extends RuntimeException {}
