<?php

namespace App\Enums;

/**
 * Lifecycle state for campus map versions.
 */
enum MapVersionStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
}
