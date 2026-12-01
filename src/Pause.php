<?php

declare(strict_types=1);

namespace SchoolOsAdapter\Unifi;

/** A wait between two calls to the controller (a test replaces it, so it does not wait). */
class Pause
{
    public function seconds(float $seconds): void
    {
        if ($seconds > 0) {
            usleep((int) ($seconds * 1_000_000));
        }
    }
}
