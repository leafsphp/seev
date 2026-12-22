<?php

namespace Leaf\Billing\Seev;

/**
 * A request Seev refused or did not answer.
 * The code is the HTTP status. A 404 or a 502 on a lookup means the status
 * is unknown, never that the payment failed.
 */
class Exception extends \Exception
{
    /**
     * The HTTP status Seev answered with
     */
    public function status(): int
    {
        return (int) $this->getCode();
    }
}
