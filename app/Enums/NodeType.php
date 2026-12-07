<?php

namespace App\Enums;

/**
 * Graph vertex classification for indoor floor plans and outdoor campus paths.
 */
enum NodeType: string
{
    case RoomEntry = 'room_entry';
    case Hallway = 'hallway';
    case Door = 'door';
    case Stairs = 'stairs';
    case Elevator = 'elevator';
    case Ramp = 'ramp';
    case BuildingEntrance = 'building_entrance';
    case OutdoorWalkway = 'outdoor_walkway';
    case Kiosk = 'kiosk';
    case Landmark = 'landmark';
}
