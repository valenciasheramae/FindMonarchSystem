<?php

namespace App\Enums;

/**
 * Vertical or level-transition connector classification.
 */
enum ConnectorType: string
{
    case Stairs = 'stairs';
    case Elevator = 'elevator';
    case Ramp = 'ramp';
}
