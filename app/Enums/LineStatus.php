<?php

namespace App\Enums;

enum LineStatus: string
{
    case Open = 'open';
    case AfterHours = 'after_hours';
    case Shabbos = 'shabbos';
    case Closed = 'closed';
}
