<?php

namespace App\Services;

use App\Models\MapVersion;
use App\Models\Room;
use App\Models\SearchLog;

/**
 * Searches public non-staff rooms and landmarks within a MapVersion, disambiguated by building and printed floor title.
 */
final class RoomSearchService
{
    /**
     * Search public rooms inside the given MapVersion (strictly excluding staff_only or non-searchable records).
     *
     * @return list<array{
     *     id: int,
     *     name: string,
     *     room_number: string|null,
     *     category: string,
     *     building_id: int,
     *     building_code: string,
     *     building_name: string,
     *     floor_id: int|null,
     *     floor_name: string,
     *     floor_level_order: int,
     *     has_indoor_plans: bool,
     *     primary_node_id: int|null,
     *     can_route: bool,
     *     aliases_json: list<string>,
     *     area_sqm: float|null,
     *     hotspot_x: float|null,
     *     hotspot_y: float|null,
     *     hotspot_polygon_json: list<array{0: float, 1: float}>|null
     * }>
     */
    public function search(
        MapVersion $version,
        string $query = '',
        ?string $buildingCode = null,
        ?int $kioskId = null,
        bool $isPreview = false,
        bool $logSearch = false,
        ?bool $isTest = null,
    ): array {
        $normalizedQuery = mb_strtolower(trim($query));
        $normalizedBuilding = $buildingCode !== null && trim($buildingCode) !== ''
            ? strtoupper(trim($buildingCode))
            : null;

        $rooms = Room::query()
            ->with(['building:id,code,name,has_indoor_plans', 'floor:id,display_name,level_order'])
            ->where('map_version_id', $version->id)
            ->where('staff_only', false)
            ->where('is_searchable', true)
            ->when($normalizedBuilding !== null, function ($q) use ($normalizedBuilding): void {
                $q->whereHas('building', fn ($bq) => $bq->where('code', $normalizedBuilding));
            })
            ->get();

        $scored = [];
        foreach ($rooms as $room) {
            $building = $room->building;
            $floor = $room->floor;
            if (! $building) {
                continue;
            }

            $aliases = is_array($room->aliases_json) ? array_values($room->aliases_json) : [];
            $score = $this->scoreMatch(
                $normalizedQuery,
                $room->name,
                $room->room_number,
                $room->category,
                $aliases,
                $room->keywords_text,
                $building->code,
                $building->name,
                $floor?->display_name ?? 'Campus Outdoors',
            );

            if ($normalizedQuery !== '' && $score === 0) {
                continue;
            }

            $scored[] = [
                'score' => $score,
                'item' => [
                    'id' => (int) $room->id,
                    'name' => $room->name,
                    'room_number' => $room->room_number,
                    'category' => $room->category,
                    'building_id' => (int) $building->id,
                    'building_code' => $building->code,
                    'building_name' => $building->name,
                    'floor_id' => $room->floor_id !== null ? (int) $room->floor_id : null,
                    'floor_name' => $floor?->display_name ?? 'Campus Outdoors',
                    'floor_level_order' => $floor !== null ? (int) $floor->level_order : 0,
                    'has_indoor_plans' => (bool) $building->has_indoor_plans,
                    'primary_node_id' => $room->primary_node_id !== null ? (int) $room->primary_node_id : null,
                    'can_route' => $room->primary_node_id !== null,
                    'aliases_json' => $aliases,
                    'area_sqm' => $room->area_sqm !== null ? (float) $room->area_sqm : null,
                    'hotspot_x' => $room->hotspot_x !== null ? (float) $room->hotspot_x : null,
                    'hotspot_y' => $room->hotspot_y !== null ? (float) $room->hotspot_y : null,
                    'hotspot_polygon_json' => is_array($room->hotspot_polygon_json) ? $room->hotspot_polygon_json : null,
                ],
            ];
        }

        usort($scored, function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }

            $bldgCmp = strcmp($a['item']['building_name'], $b['item']['building_name']);
            if ($bldgCmp !== 0) {
                return $bldgCmp;
            }

            if ($a['item']['floor_level_order'] !== $b['item']['floor_level_order']) {
                return $a['item']['floor_level_order'] <=> $b['item']['floor_level_order'];
            }

            return strcmp($a['item']['name'], $b['item']['name']);
        });

        $results = array_map(fn (array $row): array => $row['item'], $scored);

        if ($logSearch && $normalizedQuery !== '') {
            SearchLog::query()->create([
                'map_version_id' => $version->id,
                'kiosk_id' => $kioskId,
                'query_text' => mb_substr(trim($query), 0, 150),
                'matched_room_id' => $results[0]['id'] ?? null,
                'result_count' => count($results),
                'is_test' => $isTest ?? $isPreview,
            ]);
        }

        return $results;
    }

    /**
     * @param list<string> $aliases
     */
    private function scoreMatch(
        string $q,
        string $name,
        ?string $roomNumber,
        string $category,
        array $aliases,
        ?string $keywords,
        string $bldgCode,
        string $bldgName,
        string $floorName,
    ): int {
        if ($q === '') {
            return 1;
        }

        $nameL = mb_strtolower($name);
        $numL = $roomNumber !== null ? mb_strtolower($roomNumber) : '';
        $catL = mb_strtolower($category);
        $bldgCodeL = mb_strtolower($bldgCode);
        $bldgNameL = mb_strtolower($bldgName);
        $floorL = mb_strtolower($floorName);
        $kwL = $keywords !== null ? mb_strtolower($keywords) : '';

        if ($numL !== '' && $numL === $q) {
            return 100;
        }
        if ($nameL === $q) {
            return 95;
        }
        foreach ($aliases as $alias) {
            if (mb_strtolower($alias) === $q) {
                return 90;
            }
        }

        if ($numL !== '' && str_starts_with($numL, $q)) {
            return 80;
        }
        if (str_starts_with($nameL, $q)) {
            return 75;
        }
        foreach ($aliases as $alias) {
            if (str_starts_with(mb_strtolower($alias), $q)) {
                return 70;
            }
        }

        if (str_contains($nameL, $q)) {
            return 60;
        }
        if ($numL !== '' && str_contains($numL, $q)) {
            return 55;
        }
        foreach ($aliases as $alias) {
            if (str_contains(mb_strtolower($alias), $q)) {
                return 50;
            }
        }

        if (str_contains($catL, $q) || ($kwL !== '' && str_contains($kwL, $q))) {
            return 35;
        }

        $combinedLocation = "{$bldgNameL} {$bldgCodeL} {$floorL} {$nameL}";
        $tokens = array_values(array_filter(preg_split('/\s+/', $q) ?: []));
        if (count($tokens) > 1) {
            foreach ($tokens as $tok) {
                if (! str_contains($combinedLocation, $tok)) {
                    return 0;
                }
            }

            return 30;
        }

        if (str_contains($bldgNameL, $q) || str_contains($floorL, $q)) {
            return 20;
        }

        return 0;
    }
}
