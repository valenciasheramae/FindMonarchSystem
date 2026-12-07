<?php

namespace App\Enums;

/**
 * Authorized staff roles for the FindMonarchs administrative area.
 */
enum UserRole: string
{
    case Admin = 'admin';
    case MapEditor = 'map_editor';

    /**
     * Human-readable label for UI badges.
     */
    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Administrator',
            self::MapEditor => 'Map Editor',
        };
    }
}
