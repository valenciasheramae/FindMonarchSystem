<?php

namespace App\Enums;

/**
 * Graph edge classification governing routing instructions and accessibility rules.
 */
enum EdgeType: string
{
    case Hallway = 'hallway';
    case Door = 'door';
    case Stairs = 'stairs';
    case Elevator = 'elevator';
    case Ramp = 'ramp';
    case Outdoor = 'outdoor';
}
