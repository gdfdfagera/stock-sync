<?php

declare(strict_types=1);

namespace StockSync\Queue;

enum JobStatus: string
{
    case Pending = 'pending';
    case Done = 'done';
    case Failed = 'failed';
}
