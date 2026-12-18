<?php

namespace Leela\Ops\Gst;

/** A GST period problem the user can act on (shown on the GST screen). $reason is a stable code for the UI. */
class GstPeriodError extends \RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'gst_period', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
