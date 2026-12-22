<?php

declare(strict_types=1);

namespace StockSync\Http;

/** Request didn't get a response at all: timeout, DNS, connection refused. */
final class TransportException extends \RuntimeException
{
}
