<?php

namespace BBE_Vendor\Sabre\VObject\TimezoneGuesser;

use DateTimeZone;
use BBE_Vendor\Sabre\VObject\Component\VTimeZone;

interface TimezoneGuesser
{
    public function guess(VTimeZone $vtimezone, bool $failIfUncertain = false): ?DateTimeZone;
}
