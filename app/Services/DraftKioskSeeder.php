<?php

namespace App\Services;

use App\Models\Building;
use App\Models\Floor;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\NavNode;
use App\Support\DraftMapGuard;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Seeds the 5 building entrance lobby Kiosk records (D-2 draft state) into a Draft MapVersion.
 */
final class DraftKioskSeeder
{
    /**
     * Create 5 lobby Kiosk records inside targetVersion (all starting is_verified = false per D-2).
     *
     * @return list<array{code: string, name: string, building_code: string, floor_name: string, assigned_node_label: string}>
     */
    public function seed(MapVersion $targetVersion, bool $replace = false): array
    {
        return DB::transaction(function () use ($targetVersion, $replace): array {
            DraftMapGuard::assertEditableVersion($targetVersion);

            $definitions = [
                [
                    'code' => 'KIOSK-ADMIN',
                    'name' => 'Admin Building Main Entrance Kiosk',
                    'building_code' => 'ADMIN',
                    'floor_level' => 1,
                    'node_label' => 'MAIN ENTRANCE',
                    'source_reference' => '[SRC: LAYOUT/ADMINGroundFloor.png, MAIN ENTRANCE]',
                ],
                [
                    'code' => 'KIOSK-COLLEGE',
                    'name' => 'College Building RAMP UP Kiosk',
                    'building_code' => 'COLLEGE',
                    'floor_level' => 1,
                    'node_label' => 'MAIN ENTRANCE (RAMP UP Foot)',
                    'source_reference' => '[SRC: LAYOUT/COLLEGEGroundFloor.png, RAMP UP]',
                ],
                [
                    'code' => 'KIOSK-WEST',
                    'name' => 'West Wing Main Entrance Kiosk',
                    'building_code' => 'WEST',
                    'floor_level' => 1,
                    'node_label' => 'West Wing South Main Entrance',
                    'source_reference' => '[SRC: LAYOUT/WESTWINGroundFloor.png, South Double Doors]',
                ],
                [
                    'code' => 'KIOSK-EAST',
                    'name' => 'East Wing 1F Lobby Kiosk',
                    'building_code' => 'EAST',
                    'floor_level' => 1,
                    'node_label' => 'East Wing South Main Entrance',
                    'source_reference' => '[SRC: LAYOUT/EASTWINGGroundFloor.png, South Main Entrance]',
                ],
                [
                    'code' => 'KIOSK-LUX',
                    'name' => 'Luxembourg Hall Entrance Kiosk',
                    'building_code' => 'LUX',
                    'floor_level' => 1,
                    'node_label' => 'Luxembourg Hall South Main Entrance',
                    'source_reference' => '[SRC: LAYOUT/LUXEMBOURGHALL.png, 9.650 m South Opening]',
                ],
            ];

            $codes = array_column($definitions, 'code');
            $existing = Kiosk::query()
                ->where('map_version_id', $targetVersion->id)
                ->whereIn('code', $codes)
                ->get();

            if ($existing->isNotEmpty()) {
                if (! $replace) {
                    throw new RuntimeException(
                        "One or more starter Kiosks already exist in MapVersion #{$targetVersion->id}. Re-run with --replace to recreate them.",
                    );
                }

                Kiosk::query()
                    ->where('map_version_id', $targetVersion->id)
                    ->whereIn('code', $codes)
                    ->delete();
            }

            $created = [];
            foreach ($definitions as $def) {
                $building = Building::query()
                    ->where('map_version_id', $targetVersion->id)
                    ->where('code', $def['building_code'])
                    ->first();

                if (! $building) {
                    throw new RuntimeException("Building '{$def['building_code']}' not found in MapVersion #{$targetVersion->id}.");
                }

                $floor = Floor::query()
                    ->where('building_id', $building->id)
                    ->where('level_order', $def['floor_level'])
                    ->first();

                if (! $floor) {
                    throw new RuntimeException("Floor level {$def['floor_level']} for building '{$def['building_code']}' not found in MapVersion #{$targetVersion->id}.");
                }

                $node = NavNode::query()
                    ->where('floor_id', $floor->id)
                    ->where('label', $def['node_label'])
                    ->first();

                if (! $node) {
                    throw new RuntimeException("Anchor node '{$def['node_label']}' not found on {$floor->display_name}.");
                }

                DraftMapGuard::run(fn () => Kiosk::query()->create([
                    'map_version_id' => $targetVersion->id,
                    'building_id' => $building->id,
                    'floor_id' => $floor->id,
                    'assigned_node_id' => $node->id,
                    'code' => $def['code'],
                    'name' => $def['name'],
                    'is_active' => true,
                    'source_reference' => $def['source_reference'],
                    'is_verified' => false,
                ]));

                $created[] = [
                    'code' => $def['code'],
                    'name' => $def['name'],
                    'building_code' => $building->code,
                    'floor_name' => $floor->display_name,
                    'assigned_node_label' => $node->label,
                ];
            }

            return $created;
        });
    }
}
