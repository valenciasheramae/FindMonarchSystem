<?php

namespace App\Console\Commands;

use App\Models\MapVersion;
use App\Models\NavNode;
use App\Models\Room;
use App\Services\CampusRouteFinder;
use Illuminate\Console\Command;

/**
 * Plain CLI route-tester displaying step-by-step output, blocking links, and raw node sequence for hand checking.
 */
class TestRouteCommand extends Command
{
    protected $signature = 'findmonarchs:test-route
        {--map-version=1 : Target MapVersion ID}
        {--origin= : Origin NavNode ID or partial label match}
        {--dest=* : Destination Room ID(s) or partial name match}
        {--mode=standard : standard or accessible}
        {--omit-unverified : Omit unverified step distances instead of marking ESTIMATED}
        {--five-pairs : Run the 5 real campus route pairs requested for Phase 6 Step B}';

    protected $description = 'Run the Dijkstra routing engine on entered data and print plain hand-checkable step output';

    public function handle(CampusRouteFinder $routeFinder): int
    {
        $versionId = (int) $this->option('map-version');
        $version = MapVersion::query()->find($versionId);

        if (! $version) {
            $this->error("MapVersion #{$versionId} not found.");

            return self::FAILURE;
        }

        if ($this->option('five-pairs')) {
            return $this->runFiveRealPairs($routeFinder, $version);
        }

        $originOpt = (string) ($this->option('origin') ?? '');
        $destOpts = (array) $this->option('dest');
        $mode = (string) $this->option('mode');
        $omit = (bool) $this->option('omit-unverified');

        if ($originOpt === '' || $destOpts === []) {
            $this->error('Provide --origin and at least one --dest, or pass --five-pairs.');

            return self::FAILURE;
        }

        $originNode = $this->resolveOriginNode($version->id, $originOpt);
        if (! $originNode) {
            $this->error("Could not find origin NavNode matching '{$originOpt}' in MapVersion #{$version->id}.");

            return self::FAILURE;
        }

        $roomIds = [];
        foreach ($destOpts as $d) {
            $room = $this->resolveRoom($version->id, (string) $d);
            if (! $room) {
                $this->error("Could not find destination Room matching '{$d}' in MapVersion #{$version->id}.");

                return self::FAILURE;
            }
            $roomIds[] = (int) $room->id;
        }

        $this->renderRouteRun(
            routeFinder: $routeFinder,
            version: $version,
            title: 'Custom Route Test',
            originNode: $originNode,
            destRoomIds: $roomIds,
            mode: $mode,
            omit: $omit,
        );

        return self::SUCCESS;
    }

    private function runFiveRealPairs(CampusRouteFinder $routeFinder, MapVersion $version): int
    {
        $pairs = [
            [
                'title' => 'Route 1: ADMIN MAIN ENTRANCE -> OFFICE OF THE REGISTRAR (Standard Mode)',
                'origin_building' => 'ADMIN',
                'origin_label' => 'MAIN ENTRANCE',
                'dest_building' => 'ADMIN',
                'dest_name' => 'OFFICE OF THE REGISTRAR',
                'mode' => 'standard',
            ],
            [
                'title' => 'Route 2: CLINIC -> COLLEGE BUILDING FIFTH FLOOR [ROOM 501] (Accessible Mode)',
                'origin_building' => 'CLINIC',
                'origin_label' => 'CLINIC',
                'dest_building' => 'COLLEGE',
                'dest_name' => 'ROOM 501',
                'mode' => 'accessible',
            ],
            [
                'title' => 'Route 3: WEST WING GROUND FLOOR [Main Entrance] -> EAST WING THIRD FLOOR [ROOM 301] (Standard Mode)',
                'origin_building' => 'WEST',
                'origin_label' => 'West Wing South Main Entrance',
                'dest_building' => 'EAST',
                'dest_name' => 'ROOM 301',
                'mode' => 'standard',
            ],
            [
                'title' => 'Route 4: LUXEMBOURG HALL [South Main Entrance] -> MONARCHS PARK (Accessible Mode)',
                'origin_building' => 'LUX',
                'origin_label' => 'Luxembourg Hall South Main Entrance',
                'dest_building' => 'PARK',
                'dest_name' => 'MONARCHS PARK',
                'mode' => 'accessible',
            ],
            [
                'title' => 'Route 5: ADMIN SECOND FLOOR [CAPS Entry] -> COLLEGE BUILDING FOURTH FLOOR [ROOM 402] (Accessible Mode)',
                'origin_building' => 'ADMIN',
                'origin_label' => 'CAPS Entry',
                'dest_building' => 'COLLEGE',
                'dest_name' => 'ROOM 402',
                'mode' => 'accessible',
            ],
        ];

        $omit = (bool) $this->option('omit-unverified');

        foreach ($pairs as $pair) {
            $origin = NavNode::query()
                ->where('map_version_id', $version->id)
                ->whereHas('building', fn ($q) => $q->where('code', $pair['origin_building']))
                ->where('label', $pair['origin_label'])
                ->first();

            $dest = Room::query()
                ->where('map_version_id', $version->id)
                ->whereHas('building', fn ($q) => $q->where('code', $pair['dest_building']))
                ->where('name', $pair['dest_name'])
                ->first();

            if (! $origin || ! $dest) {
                $this->error("Failed to resolve fixtures for {$pair['title']}.");

                return self::FAILURE;
            }

            $this->renderRouteRun(
                routeFinder: $routeFinder,
                version: $version,
                title: $pair['title'],
                originNode: $origin,
                destRoomIds: [(int) $dest->id],
                mode: $pair['mode'],
                omit: $omit,
            );
            $this->newLine();
        }

        return self::SUCCESS;
    }

    private function renderRouteRun(
        CampusRouteFinder $routeFinder,
        MapVersion $version,
        string $title,
        NavNode $originNode,
        array $destRoomIds,
        string $mode,
        bool $omit,
    ): void {
        $this->line(str_repeat('=', 96));
        $this->info($title);
        $this->line("MapVersion #{$version->id} ({$version->label}, status={$version->status->value}) | mode={$mode} | origin=#{$originNode->id} ({$originNode->label})");

        $result = $routeFinder->findMultiStopRoute(
            version: $version,
            originNodeId: (int) $originNode->id,
            destinationRoomIds: $destRoomIds,
            routeMode: $mode,
            omitUnverifiedDistances: $omit,
        );

        if (! ($result['route_found'] ?? false)) {
            $this->warn("RESULT: {$result['error_code']}");
            $this->line("Reason: {$result['error_reason']}");
            if (! empty($result['blocking_links'])) {
                $this->table(
                    ['Edge ID', 'From Node -> To Node', 'Type', 'Acc', 'VerAcc', 'Closed', 'Blocking Reason', 'Source'],
                    array_map(fn (array $b): array => [
                        $b['edge_id'],
                        "{$b['from_label']} (#{$b['from_node_id']}) -> {$b['to_label']} (#{$b['to_node_id']})",
                        $b['edge_type'],
                        $b['is_accessible'] ? '1' : '0',
                        $b['is_verified_accessible'] ? '1' : '0',
                        $b['is_closed'] ? '1' : '0',
                        $b['blocking_reason'],
                        $b['source_reference'],
                    ], $result['blocking_links']),
                );
            }

            return;
        }

        $nodeMap = NavNode::query()
            ->whereIn('id', $result['path_node_ids'])
            ->with(['building', 'floor'])
            ->get()
            ->keyBy('id');

        $rawPathLabels = array_map(function (int $nid) use ($nodeMap): string {
            $n = $nodeMap->get($nid);
            if (! $n) {
                return "#{$nid}";
            }
            $loc = $n->is_outdoor
                ? 'OUTDOOR'
                : (($n->building?->code ?? '?').' / '.($n->floor?->display_name ?? '?'));

            return "#{$nid} {$n->label} [{$loc}]";
        }, $result['path_node_ids']);

        $this->line('Raw Dijkstra Node Path: '.implode(' -> ', $rawPathLabels));
        $this->line('Total Distance: '.($result['display_total_distance'] ?? 'OMITTED')." | Dijkstra Weight: {$result['total_weight']}");

        $this->table(
            ['#', 'Step Type', 'Building — Floor', 'Distance', 'Edges', 'Stored Instruction'],
            array_map(fn (array $s): array => [
                $s['step_index'] + 1,
                $s['step_type'],
                $s['is_outdoor'] ? 'Campus Outdoors' : "{$s['building_code']} — {$s['floor_name']}",
                $s['display_distance'] ?? 'OMITTED',
                $s['edge_ids'] !== [] ? implode(',', $s['edge_ids']) : '-',
                $s['instruction'],
            ], $result['steps']),
        );
    }

    private function resolveOriginNode(int $versionId, string $query): ?NavNode
    {
        if (ctype_digit($query)) {
            return NavNode::query()->where('map_version_id', $versionId)->find((int) $query);
        }

        return NavNode::query()
            ->where('map_version_id', $versionId)
            ->where('label', 'like', "%{$query}%")
            ->orderBy('id')
            ->first();
    }

    private function resolveRoom(int $versionId, string $query): ?Room
    {
        if (ctype_digit($query)) {
            return Room::query()->where('map_version_id', $versionId)->where('staff_only', false)->find((int) $query);
        }

        return Room::query()
            ->where('map_version_id', $versionId)
            ->where('staff_only', false)
            ->where('name', 'like', "%{$query}%")
            ->orderBy('id')
            ->first();
    }
}
