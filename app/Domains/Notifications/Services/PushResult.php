<?php

namespace App\Domains\Notifications\Services;

enum PushResult: string
{
    case Delivered = 'delivered';

    /** The push service answered 404/410: the browser dropped this subscription. */
    case Expired = 'expired';

    case Failed = 'failed';
}
