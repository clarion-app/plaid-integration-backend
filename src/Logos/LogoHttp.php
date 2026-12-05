<?php

namespace ClarionApp\PlaidIntegration\Logos;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;

/**
 * STUB (spec 141 Phase 3 tests): shape only. T043 gives it the production
 * options of research R4 §3. The second seam the logo tests bind: a test
 * subclass overrides stack() to add a middleware, nothing else.
 */
class LogoHttp
{
    public function client(): Client
    {
        return new Client(['handler' => $this->stack()]);
    }

    protected function stack(): HandlerStack
    {
        return HandlerStack::create();
    }
}
