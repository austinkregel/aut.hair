<?php

namespace App\Services;

use Laravel\Jetstream\Agent as JetstreamAgent;

/**
 * Also recognizes Sunday, a thin client that signs in without a browser and calls itself
 * "Sunday/<version> (Linux <architecture>)".
 */
class Agent extends JetstreamAgent
{
    public function browser(): ?string
    {
        if ($this->match('^Sunday/', $this->getUserAgent() ?? '')) {
            return 'Sunday';
        }

        return parent::browser();
    }
}
