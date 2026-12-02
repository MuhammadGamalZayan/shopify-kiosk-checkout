<?php

namespace App\Enums;

enum SmsStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Failed = 'failed';

    /** SMS is switched off (no credentials), or the order never got a number. */
    case Skipped = 'skipped';
}
