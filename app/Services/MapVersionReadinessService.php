<?php

namespace App\Services;

use App\Models\Building;
use App\Models\Floor;
use App\Models\FloorConnector;
use App\Models\FloorConnectorStop;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\NavEdge;
use App\Models\NavNode;
use App\Models\Room;

/**
 * Evaluates verification readiness of a MapVersion so unconfirmed draft items can never be published.
 */
final class MapVersionReadinessService
{
    /**
     * Collect counts and unverified item summaries for the given map version.
     *
     * @return array{
     *     can_publish: bool,
     *     unverified_count: int,
     *     unverified_items: list<array{entity_type: string, id: int, label: string, floor_id: int|null, source_reference: string|null}>,
     *     counts: array<string, array{total: int, verified: int, unverified: int}>
     * }
     */
    public function summarize(MapVersion $version): array
    {
        $counts = [];
        $unverifiedItems = [];

        $directSources = [
            'building' => Building::query()->where('map_version_id', $version->id)->get(['id', 'name', 'source_reference', 'is_verified']),
            'floor' => Floor::query()->where('map_version_id', $version->id)->get(['id', 'display_name', 'source_reference', 'is_verified']),
            'room' => Room::query()->where('map_version_id', $version->id)->get(['id', 'name', 'floor_id', 'source_reference', 'is_verified']),
            'nav_node' => NavNode::query()->where('map_version_id', $version->id)->get(['id', 'label', 'node_type', 'floor_id', 'source_reference', 'is_verified']),
            'nav_edge' => NavEdge::query()->where('map_version_id', $version->id)->get(['id', 'instruction_text', 'edge_type', 'source_reference', 'is_verified']),
            'floor_connector' => FloorConnector::query()->where('map_version_id', $version->id)->get(['id', 'name', 'source_reference', 'is_verified']),
            'kiosk' => Kiosk::query()->where('map_version_id', $version->id)->get(['id', 'name', 'floor_id', 'source_reference', 'is_verified']),
        ];

        foreach ($directSources as $type => $rows) {
            $verified = $rows->where('is_verified', true)->count();
            $total = $rows->count();
            $counts[$type] = [
                'total' => $total,
                'verified' => $verified,
                'unverified' => $total - $verified,
            ];

            foreach ($rows->where('is_verified', false) as $row) {
                $unverifiedItems[] = [
                    'entity_type' => $type,
                    'id' => (int) $row->id,
                    'label' => $this->resolveLabel($type, $row),
                    'floor_id' => isset($row->floor_id) ? ($row->floor_id !== null ? (int) $row->floor_id : null) : ($type === 'floor' ? (int) $row->id : null),
                    'source_reference' => $row->source_reference ?? null,
                ];
            }
        }

        $connectorIds = $directSources['floor_connector']->pluck('id');
        $stops = $connectorIds->isEmpty()
            ? collect()
            : FloorConnectorStop::query()
                ->whereIn('floor_connector_id', $connectorIds)
                ->get(['id', 'floor_connector_id', 'floor_id', 'is_verified']);

        $stopsVerified = $stops->where('is_verified', true)->count();
        $stopsTotal = $stops->count();
        $counts['floor_connector_stop'] = [
            'total' => $stopsTotal,
            'verified' => $stopsVerified,
            'unverified' => $stopsTotal - $stopsVerified,
        ];

        foreach ($stops->where('is_verified', false) as $stop) {
            $unverifiedItems[] = [
                'entity_type' => 'floor_connector_stop',
                'id' => (int) $stop->id,
                'label' => "Connector #{$stop->floor_connector_id} stop on floor #{$stop->floor_id}",
                'floor_id' => (int) $stop->floor_id,
                'source_reference' => null,
            ];
        }

        $unverifiedCount = count($unverifiedItems);

        return [
            'can_publish' => $unverifiedCount === 0,
            'unverified_count' => $unverifiedCount,
            'unverified_items' => $unverifiedItems,
            'counts' => $counts,
        ];
    }

    private function resolveLabel(string $type, object $row): string
    {
        return match ($type) {
            'building', 'room', 'floor_connector', 'kiosk' => (string) $row->name,
            'floor' => (string) $row->display_name,
            'nav_node' => (string) ($row->label ?: "Node #{$row->id}"),
            'nav_edge' => (string) ($row->instruction_text ?: "Edge #{$row->id}"),
            default => "#{$row->id}",
        };
    }
}
