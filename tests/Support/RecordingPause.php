<?php

declare(strict_types=1);

namespace SchoolOsAdapter\Unifi\Tests\Support;

use SchoolOsAdapter\Unifi\Pause;

/** A pause that does not wait: it keeps the waits asked for. */
final class RecordingPause extends Pause
{
    /** @var list<float> */
    public array $waits = [];

    public function seconds(float $seconds): void
    {
        if ($seconds > 0) {
            $this->waits[] = round($seconds, 1);
        }
    }
}
