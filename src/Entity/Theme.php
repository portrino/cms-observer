<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * The color mode of the interface; System follows the operating system.
 */
enum Theme: string
{
    case System = 'system';
    case Light = 'light';
    case Dark = 'dark';
}
