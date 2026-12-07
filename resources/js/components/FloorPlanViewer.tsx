import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
    NODE_TYPE_OPTIONS,
    toNumber,
    type CalibrationPoint,
    type EditorToolMode,
    type FloorRecord,
    type KioskRecord,
    type NavEdgeRecord,
    type NavNodeRecord,
    type RoomRecord,
    type SelectedEntity,
    type ViewerLayerVisibility,
} from '../types/campusMap';

export interface FloorPlanViewerProps {
    floor: FloorRecord | null;
    imageUrl: string | null;
    rooms: RoomRecord[];
    nodes: NavNodeRecord[];
    edges: NavEdgeRecord[];
    kiosks: KioskRecord[];
    toolMode: EditorToolMode;
    selectedEntity: SelectedEntity;
    draftPolygon: [number, number][];
    pendingEdgeFromNodeId: number | null;
    calibPointA: CalibrationPoint | null;
    calibPointB: CalibrationPoint | null;
    highlightedEdgeIds?: number[];
    highlightedNodeIds?: number[];
    highlightedRoomIds?: number[];
    currentStepNodeId?: number | null;
    youAreHereNodeId?: number | null;
    showLegend?: boolean;
    readOnly?: boolean;
    cleanMode?: boolean;
    underlayOpacity?: number;
    initialLayers?: Partial<ViewerLayerVisibility>;
    onSelectEntity: (entity: SelectedEntity) => void;
    onRoomClick?: (room: RoomRecord) => void;
    onCanvasClick: (x: number, y: number) => void;
    onNodeClick: (node: NavNodeRecord) => void;
    onNodeMove: (nodeId: number, x: number, y: number) => void;
    onCompletePolygon?: () => void;
}

const DEFAULT_LAYERS: ViewerLayerVisibility = {
    rooms: true,
    nodes: true,
    edges: true,
    kiosks: true,
    labels: true,
    unverifiedHighlight: true,
};

interface RoomLabelPlacement {
    lines: string[];
    fullText: string;
    boxX: number;
    boxY: number;
    width: number;
    height: number;
    anchorX: number;
    anchorY: number;
    showLeader: boolean;
}

const CLEAN_LOWER_WORDS = new Set(['of', 'the', 'and', 'for', 'in', 'on', 'at', 'to', 'a', 'an']);
const CLEAN_ACRONYMS = new Set(['HR', 'CR', 'OSAD', 'SISC', 'IT', 'PE', 'AV', 'TV', 'ID', 'QR', 'STEM', 'ABM', 'HUMSS']);

function formatCleanViewerName(value: string): string {
    const trimmed = value.trim();
    if (!trimmed) return '';
    const isAllCaps = trimmed === trimmed.toUpperCase() && /[A-Z]/.test(trimmed);
    if (!isAllCaps) return trimmed;
    return trimmed
        .split(/(\s+|\/|-|\(|\))/)
        .map((part, idx) => {
            if (!/[A-Za-z]/.test(part)) return part;
            const upper = part.toUpperCase();
            if (CLEAN_ACRONYMS.has(upper)) return upper;
            const lower = part.toLowerCase();
            if (idx > 0 && CLEAN_LOWER_WORDS.has(lower)) return lower;
            return lower.charAt(0).toUpperCase() + lower.slice(1);
        })
        .join('');
}

interface PastelCategoryStyle {
    key: string;
    label: string;
    fill: string;
    textColor: string;
}

function getPastelRoomStyle(category: string): PastelCategoryStyle {
    const cat = category.trim().toLowerCase();
    if (cat === 'office') {
        return { key: 'office', label: 'Office', fill: '#C7D2FE', textColor: '#3B0764' };
    }
    if (cat === 'facility' || cat === 'conference' || cat === 'auditorium') {
        return { key: 'facility', label: 'Facilities', fill: '#DDD6FE', textColor: '#3B0764' };
    }
    if (cat === 'restroom') {
        return { key: 'restroom', label: 'Restroom', fill: '#BFE6D9', textColor: '#3B0764' };
    }
    if (cat === 'library' || cat === 'study') {
        return { key: 'library', label: 'Library & Study', fill: '#FDE68A', textColor: '#3B0764' };
    }
    if (cat === 'classroom' || cat === 'laboratory') {
        return { key: 'classroom', label: 'Classroom & Lab', fill: '#FED7AA', textColor: '#3B0764' };
    }
    if (cat === 'clinic') {
        return { key: 'clinic', label: 'Clinic', fill: '#BAE6FD', textColor: '#3B0764' };
    }
    if (cat === 'landmark') {
        return { key: 'landmark', label: 'Landmark', fill: '#BBF7D0', textColor: '#3B0764' };
    }
    if (cat === 'storage' || cat === 'utility') {
        return { key: 'utility', label: 'Utility & Storage', fill: '#E5E7EB', textColor: '#6B7280' };
    }
    return { key: 'other', label: 'Common Area', fill: '#F3E8FF', textColor: '#3B0764' };
}

function formatCategoryWord(category: string): string {
    const trimmed = category.trim().toLowerCase();
    if (!trimmed) return 'Other';
    return trimmed.charAt(0).toUpperCase() + trimmed.slice(1);
}

function isPointInPolygon(px: number, py: number, pts: [number, number][]): boolean {
    let inside = false;
    for (let i = 0, j = pts.length - 1; i < pts.length; j = i++) {
        const [xi, yi] = pts[i];
        const [xj, yj] = pts[j];
        const intersect =
            yi > py !== yj > py && px < ((xj - xi) * (py - yi)) / (yj - yi || 1e-9) + xi;
        if (intersect) inside = !inside;
    }
    return inside;
}

function computeHorizontalSpanAtY(y: number, pts: [number, number][]): number | null {
    const xs: number[] = [];
    for (let i = 0, j = pts.length - 1; i < pts.length; j = i++) {
        const [x1, y1] = pts[i];
        const [x2, y2] = pts[j];
        if ((y1 <= y && y2 > y) || (y2 <= y && y1 > y)) {
            xs.push(x1 + ((y - y1) * (x2 - x1)) / (y2 - y1));
        }
    }
    if (xs.length < 2) return null;
    xs.sort((a, b) => a - b);
    let bestSpan = 0;
    for (let k = 0; k + 1 < xs.length; k += 2) {
        bestSpan = Math.max(bestSpan, xs[k + 1] - xs[k]);
    }
    return bestSpan > 0 ? bestSpan : null;
}

function computeVerticalSpanAtX(x: number, pts: [number, number][]): number | null {
    const ys: number[] = [];
    for (let i = 0, j = pts.length - 1; i < pts.length; j = i++) {
        const [x1, y1] = pts[i];
        const [x2, y2] = pts[j];
        if ((x1 <= x && x2 > x) || (x2 <= x && x1 > x)) {
            ys.push(y1 + ((x - x1) * (y2 - y1)) / (x2 - x1));
        }
    }
    if (ys.length < 2) return null;
    ys.sort((a, b) => a - b);
    let bestSpan = 0;
    for (let k = 0; k + 1 < ys.length; k += 2) {
        bestSpan = Math.max(bestSpan, ys[k + 1] - ys[k]);
    }
    return bestSpan > 0 ? bestSpan : null;
}

function tryWrapTwoLinesExact(text: string, maxChars: number): string[] | null {
    if (text.length <= maxChars) return [text];
    const words = text.split(/\s+/).filter(Boolean);
    if (words.length <= 1) return null;
    let line1 = '';
    let idx = 0;
    while (idx < words.length) {
        const next = line1 ? `${line1} ${words[idx]}` : words[idx];
        if (next.length <= maxChars) {
            line1 = next;
            idx += 1;
        } else {
            break;
        }
    }
    if (!line1) return null;
    const line2 = words.slice(idx).join(' ');
    if (!line2 || line2.length > maxChars) return null;
    return [line1, line2];
}

interface PastelBlockLabel {
    lines: string[];
    fontSize: number;
    lineHeight: number;
    centerX: number;
    centerY: number;
    fullText: string;
}

function computePastelBlockLabel(room: RoomRecord): PastelBlockLabel | null {
    const pts = room.hotspot_polygon_json ?? [];
    if (pts.length < 3) return null;

    let minX = Infinity;
    let maxX = -Infinity;
    let minY = Infinity;
    let maxY = -Infinity;
    let sumX = 0;
    let sumY = 0;
    for (const [px, py] of pts) {
        if (px < minX) minX = px;
        if (px > maxX) maxX = px;
        if (py < minY) minY = py;
        if (py > maxY) maxY = py;
        sumX += px;
        sumY += py;
    }

    const boxW = maxX - minX;
    const boxH = maxY - minY;
    if (boxW < 16 || boxH < 14) return null;

    const boxMidX = (minX + maxX) / 2;
    const boxMidY = (minY + maxY) / 2;
    const avgX = sumX / pts.length;
    const avgY = sumY / pts.length;
    const hx = toNumber(room.hotspot_x);
    const hy = toNumber(room.hotspot_y);

    let centerX = boxMidX;
    let centerY = boxMidY;
    if (!isPointInPolygon(centerX, centerY, pts)) {
        if (isPointInPolygon(avgX, avgY, pts)) {
            centerX = avgX;
            centerY = avgY;
        } else if (hx > 0 || hy > 0) {
            centerX = hx;
            centerY = hy;
        }
    }

    const spanW = computeHorizontalSpanAtY(centerY, pts) ?? boxW;
    const spanH = computeVerticalSpanAtX(centerX, pts) ?? boxH;
    const padX = Math.min(14, Math.max(4, spanW * 0.16));
    const padY = Math.min(12, Math.max(4, spanH * 0.16));
    const availW = Math.max(4, spanW - padX);
    const availH = Math.max(4, spanH - padY);

    const fullText = room.name.trim().toUpperCase();
    if (!fullText || availW < 14 || availH < 10) return null;

    const charFactor = 0.67;
    const sizes = [12, 11, 10, 9.2, 8.5, 7.8, 7.2, 6.6, 6, 5.5];
    for (const fs of sizes) {
        const lineHeight = fs * 1.18;
        const maxChars = Math.floor(availW / (fs * charFactor));
        if (maxChars < 3) continue;
        const wrapped = tryWrapTwoLinesExact(fullText, maxChars);
        if (wrapped && wrapped.length * lineHeight <= availH) {
            return {
                lines: wrapped,
                fontSize: fs,
                lineHeight,
                centerX,
                centerY,
                fullText,
            };
        }
    }

    // Compact fallback at smallest readable size (clipped cleanly by polygon clipPath)
    const fallbackFs = 5.5;
    const fallbackMaxChars = Math.floor(availW / (fallbackFs * charFactor));
    if (fallbackMaxChars < 3 || fallbackFs * 1.18 > availH) {
        return null;
    }
    const lines = wrapLabelText(fullText, fallbackMaxChars);
    const lineHeight = fallbackFs * 1.16;
    const fittedLines = lines.length * lineHeight <= availH ? lines : [lines[0]];
    return {
        lines: fittedLines,
        fontSize: fallbackFs,
        lineHeight,
        centerX,
        centerY,
        fullText,
    };
}

function wrapLabelText(text: string, maxCharsPerLine: number): string[] {
    if (text.length <= maxCharsPerLine) {
        return [text];
    }
    const words = text.split(/\s+/).filter(Boolean);
    if (words.length <= 1) {
        return [`${text.slice(0, Math.max(4, maxCharsPerLine - 1))}…`];
    }

    let line1 = '';
    let idx = 0;
    while (idx < words.length) {
        const next = line1 ? `${line1} ${words[idx]}` : words[idx];
        if (next.length <= maxCharsPerLine || line1 === '') {
            line1 = next;
            idx += 1;
        } else {
            break;
        }
    }
    if (line1.length > maxCharsPerLine) {
        line1 = `${line1.slice(0, Math.max(4, maxCharsPerLine - 1))}…`;
    }

    const rest = words.slice(idx).join(' ');
    if (!rest) {
        return [line1];
    }
    const line2 =
        rest.length <= maxCharsPerLine
            ? rest
            : `${rest.slice(0, Math.max(4, maxCharsPerLine - 1))}…`;
    return [line1, line2];
}

function computeRoomLabelPlacements(
    rooms: RoomRecord[],
    readOnly: boolean,
    cleanMode: boolean,
    highlightedRoomSet: Set<number>,
    selectedEntity: SelectedEntity,
    intrinsicWidth: number,
    intrinsicHeight: number,
): Map<number, RoomLabelPlacement> {
    const placements = new Map<number, RoomLabelPlacement>();
    const placedBoxes: Array<{ x1: number; y1: number; x2: number; y2: number }> = [];

    const roomMeta = rooms
        .map((room) => {
            const cx = toNumber(room.hotspot_x);
            const cy = toNumber(room.hotspot_y);
            if (cx <= 0 && cy <= 0) {
                return null;
            }
            const pts = room.hotspot_polygon_json ?? [];
            let bounds: { minX: number; maxX: number; minY: number; maxY: number; area: number } | null = null;
            if (pts.length >= 3) {
                let minX = Infinity;
                let maxX = -Infinity;
                let minY = Infinity;
                let maxY = -Infinity;
                for (const [px, py] of pts) {
                    if (px < minX) minX = px;
                    if (px > maxX) maxX = px;
                    if (py < minY) minY = py;
                    if (py > maxY) maxY = py;
                }
                bounds = {
                    minX,
                    maxX,
                    minY,
                    maxY,
                    area: Math.max(1, (maxX - minX) * (maxY - minY)),
                };
            }
            const isHighlighted = highlightedRoomSet.has(room.id);
            const isSelected = selectedEntity?.type === 'room' && selectedEntity.id === room.id;
            return { room, cx, cy, bounds, isHighlighted, isSelected };
        })
        .filter((item): item is NonNullable<typeof item> => item !== null);

    // Highlighted/selected first, then smaller rooms so tight classrooms keep an inside slot
    roomMeta.sort((a, b) => {
        const prioA = (a.isHighlighted ? 2 : 0) + (a.isSelected ? 1 : 0);
        const prioB = (b.isHighlighted ? 2 : 0) + (b.isSelected ? 1 : 0);
        if (prioA !== prioB) {
            return prioB - prioA;
        }
        const areaA = a.bounds?.area ?? 1e9;
        const areaB = b.bounds?.area ?? 1e9;
        if (areaA !== areaB) {
            return areaA - areaB;
        }
        return a.room.id - b.room.id;
    });

    for (const item of roomMeta) {
        const { room, cx, cy, bounds } = item;
        const prefix =
            (!readOnly && room.staff_only ? '[STAFF] ' : '') +
            (!readOnly && !room.is_verified ? '[DRAFT] ' : '');
        const displayName = cleanMode ? formatCleanViewerName(room.name) : room.name;
        const fullText = `${prefix}${room.room_number ? `${room.room_number} ` : ''}${displayName}`.trim();

        const prefMaxW = bounds ? Math.max(58, Math.min(128, bounds.maxX - bounds.minX - 6)) : 112;
        const maxChars = Math.max(10, Math.floor((prefMaxW - 10) / 4.7));
        const lines = wrapLabelText(fullText, maxChars);
        const longestLen = Math.max(...lines.map((line) => line.length));
        const width = Math.max(46, Math.min(132, Math.round(longestLen * 4.7 + 12)));
        const height = lines.length > 1 ? 22 : 14;

        const dyNear = height / 2 + 8;
        const dyMid = height / 2 + 22;
        const dyFar = height / 2 + 38;
        const dxShift = Math.max(24, Math.round(width * 0.45));

        const offsets: Array<[number, number]> = [
            [0, -dyNear],
            [0, dyNear],
            [0, -dyMid],
            [0, dyMid],
            [-dxShift, -dyNear],
            [dxShift, -dyNear],
            [-dxShift, dyNear],
            [dxShift, dyNear],
            [-dxShift * 1.4, 0],
            [dxShift * 1.4, 0],
            [0, -dyFar],
            [0, dyFar],
            [-dxShift, -dyMid],
            [dxShift, -dyMid],
            [-dxShift, dyMid],
            [dxShift, dyMid],
        ];

        let best = {
            x1: cx - width / 2,
            y1: cy - dyNear - height / 2,
            score: Infinity,
        };

        for (const [ox, oy] of offsets) {
            const centerX = Math.max(width / 2 + 4, Math.min(intrinsicWidth - width / 2 - 4, cx + ox));
            const centerY = Math.max(height / 2 + 4, Math.min(intrinsicHeight - height / 2 - 4, cy + oy));
            const x1 = centerX - width / 2;
            const y1 = centerY - height / 2;
            const x2 = x1 + width;
            const y2 = y1 + height;

            let score = Math.hypot(centerX - cx, centerY - cy) * 1.15;

            for (const other of placedBoxes) {
                const ix = Math.max(0, Math.min(x2, other.x2) - Math.max(x1, other.x1));
                const iy = Math.max(0, Math.min(y2, other.y2) - Math.max(y1, other.y1));
                if (ix > 0 && iy > 0) {
                    score += ix * iy * 500 + 2500;
                }
            }

            if (bounds) {
                const insideX = Math.max(0, Math.min(x2, bounds.maxX) - Math.max(x1, bounds.minX));
                const insideY = Math.max(0, Math.min(y2, bounds.maxY) - Math.max(y1, bounds.minY));
                const boxArea = width * height;
                const outsideArea = Math.max(0, boxArea - insideX * insideY);
                score += outsideArea * 2.5;
            }

            if (score < best.score) {
                best = { x1, y1, score };
                if (score < 40) {
                    break;
                }
            }
        }

        const boxX = Number(best.x1.toFixed(1));
        const boxY = Number(best.y1.toFixed(1));
        placedBoxes.push({
            x1: boxX - 2,
            y1: boxY - 2,
            x2: boxX + width + 2,
            y2: boxY + height + 2,
        });

        const labelCenterX = boxX + width / 2;
        const labelCenterY = boxY + height / 2;
        const distFromAnchor = Math.hypot(labelCenterX - cx, labelCenterY - cy);

        placements.set(room.id, {
            lines,
            fullText,
            boxX,
            boxY,
            width,
            height,
            anchorX: cx,
            anchorY: cy,
            showLeader: distFromAnchor > height + 14,
        });
    }

    return placements;
}

function getNodeVisual(nodeType: NavNodeRecord['node_type']): { short: string; color: string } {
    return (
        NODE_TYPE_OPTIONS.find((item) => item.value === nodeType) ?? {
            short: '?',
            color: '#475569',
        }
    );
}

export const FloorPlanViewer: React.FC<FloorPlanViewerProps> = ({
    floor,
    imageUrl,
    rooms,
    nodes,
    edges,
    kiosks,
    toolMode,
    selectedEntity,
    draftPolygon,
    pendingEdgeFromNodeId,
    calibPointA,
    calibPointB,
    highlightedEdgeIds = [],
    highlightedNodeIds = [],
    highlightedRoomIds = [],
    currentStepNodeId = null,
    youAreHereNodeId = null,
    showLegend = false,
    readOnly = false,
    cleanMode = false,
    underlayOpacity = 0,
    initialLayers,
    onSelectEntity,
    onRoomClick,
    onCanvasClick,
    onNodeClick,
    onNodeMove,
    onCompletePolygon,
}) => {
    const viewportRef = useRef<HTMLDivElement | null>(null);
    const stageRef = useRef<HTMLDivElement | null>(null);

    const [naturalSize, setNaturalSize] = useState<{ w: number; h: number }>({
        w: floor?.image_width_px ?? 1000,
        h: floor?.image_height_px ?? 700,
    });
    const [zoom, setZoom] = useState<number>(1);
    const [pan, setPan] = useState<{ x: number; y: number }>({ x: 24, y: 24 });
    const zoomRef = useRef<number>(zoom);
    const panRef = useRef<{ x: number; y: number }>(pan);
    zoomRef.current = zoom;
    panRef.current = pan;
    const wheelBufferRef = useRef<{ delta: number; lastEventAt: number; lastZoomAt: number }>({
        delta: 0,
        lastEventAt: 0,
        lastZoomAt: 0,
    });
    const [imageOpacity, setImageOpacity] = useState<number>(1);
    const [layers, setLayers] = useState<ViewerLayerVisibility>(() => ({
        ...DEFAULT_LAYERS,
        ...initialLayers,
    }));
    const [hoverPoint, setHoverPoint] = useState<CalibrationPoint | null>(null);
    const [imageLoadError, setImageLoadError] = useState<string | null>(null);

    const [dragNodeState, setDragNodeState] = useState<{
        nodeId: number;
        startX: number;
        startY: number;
        currentX: number;
        currentY: number;
        moved: boolean;
    } | null>(null);

    const [panDragState, setPanDragState] = useState<{
        startClientX: number;
        startClientY: number;
        startPanX: number;
        startPanY: number;
        moved: boolean;
    } | null>(null);

    const intrinsicWidth = floor?.image_width_px || naturalSize.w || 1000;
    const intrinsicHeight = floor?.image_height_px || naturalSize.h || 700;

    const fitToViewport = useCallback(
        (imgW?: number, imgH?: number) => {
            const container = viewportRef.current;
            const targetW = imgW ?? intrinsicWidth;
            const targetH = imgH ?? intrinsicHeight;
            if (!container || targetW <= 0 || targetH <= 0) {
                return;
            }
            const rect = container.getBoundingClientRect();
            const pad = 32;
            const availW = Math.max(120, rect.width - pad);
            const availH = Math.max(120, rect.height - pad);
            const fittedZoom = Math.min(2.5, Math.max(0.15, Math.min(availW / targetW, availH / targetH)));
            const offsetX = Math.round((rect.width - targetW * fittedZoom) / 2);
            const offsetY = Math.round((rect.height - targetH * fittedZoom) / 2);
            setZoom(Number(fittedZoom.toFixed(3)));
            setPan({ x: offsetX, y: offsetY });
        },
        [intrinsicHeight, intrinsicWidth],
    );

    useEffect(() => {
        setImageLoadError(null);
        if (floor?.image_width_px && floor?.image_height_px) {
            setNaturalSize({ w: floor.image_width_px, h: floor.image_height_px });
            fitToViewport(floor.image_width_px, floor.image_height_px);
        } else {
            fitToViewport(1000, 700);
        }
    }, [floor?.id, floor?.image_path, floor?.image_width_px, floor?.image_height_px, fitToViewport]);

    const clientToImagePoint = useCallback(
        (clientX: number, clientY: number): CalibrationPoint | null => {
            const stage = stageRef.current;
            if (!stage) {
                return null;
            }
            const rect = stage.getBoundingClientRect();
            if (rect.width <= 0 || rect.height <= 0) {
                return null;
            }
            const rawX = ((clientX - rect.left) / rect.width) * intrinsicWidth;
            const rawY = ((clientY - rect.top) / rect.height) * intrinsicHeight;
            return {
                x: Number(Math.max(0, Math.min(intrinsicWidth, rawX)).toFixed(2)),
                y: Number(Math.max(0, Math.min(intrinsicHeight, rawY)).toFixed(2)),
            };
        },
        [intrinsicHeight, intrinsicWidth],
    );

    useEffect(() => {
        const container = viewportRef.current;
        if (!container) {
            return;
        }

        const onWheel = (e: WheelEvent) => {
            e.preventDefault();
            e.stopPropagation();

            const now = performance.now();
            const buf = wheelBufferRef.current;
            if (now - buf.lastEventAt > 280) {
                buf.delta = 0;
            }
            buf.lastEventAt = now;

            const normalizedDelta =
                e.deltaMode === 1 ? e.deltaY * 33 : e.deltaMode === 2 ? e.deltaY * 120 : e.deltaY;
            buf.delta += normalizedDelta;

            const threshold = 95;
            if (Math.abs(buf.delta) < threshold) {
                return;
            }
            if (now - buf.lastZoomAt < 65) {
                buf.delta = Math.sign(buf.delta) * Math.min(Math.abs(buf.delta), threshold);
                return;
            }

            const direction = buf.delta < 0 ? 1 : -1;
            buf.delta = 0;
            buf.lastZoomAt = now;

            const rect = container.getBoundingClientRect();
            const cursorX = e.clientX - rect.left;
            const cursorY = e.clientY - rect.top;

            const curZoom = zoomRef.current;
            const curPan = panRef.current;
            const scaleFactor = direction > 0 ? 1.055 : 1 / 1.055;
            const nextZoom = Math.min(6, Math.max(0.15, curZoom * scaleFactor));
            const ratio = nextZoom / curZoom;

            const nextPan = {
                x: cursorX - (cursorX - curPan.x) * ratio,
                y: cursorY - (cursorY - curPan.y) * ratio,
            };
            const roundedZoom = Number(nextZoom.toFixed(3));
            zoomRef.current = roundedZoom;
            panRef.current = nextPan;
            setPan(nextPan);
            setZoom(roundedZoom);
        };

        container.addEventListener('wheel', onWheel, { passive: false });
        return () => {
            container.removeEventListener('wheel', onWheel);
        };
    }, []);

    const zoomCentered = (factor: number) => {
        const container = viewportRef.current;
        const nextZoom = Math.min(6, Math.max(0.15, zoom * factor));
        if (!container) {
            setZoom(Number(nextZoom.toFixed(3)));
            return;
        }
        const rect = container.getBoundingClientRect();
        const cx = rect.width / 2;
        const cy = rect.height / 2;
        const ratio = nextZoom / zoom;
        setPan({
            x: cx - (cx - pan.x) * ratio,
            y: cy - (cy - pan.y) * ratio,
        });
        setZoom(Number(nextZoom.toFixed(3)));
    };

    const nodesById = useMemo(() => {
        const map = new Map<number, NavNodeRecord>();
        for (const node of nodes) {
            map.set(node.id, node);
        }
        return map;
    }, [nodes]);

    const highlightedEdgeSet = useMemo(() => new Set(highlightedEdgeIds), [highlightedEdgeIds]);
    const highlightedNodeSet = useMemo(() => new Set(highlightedNodeIds), [highlightedNodeIds]);
    const highlightedRoomSet = useMemo(() => new Set(highlightedRoomIds), [highlightedRoomIds]);

    const roomLabelPlacements = useMemo(
        () =>
            computeRoomLabelPlacements(
                rooms,
                readOnly,
                cleanMode,
                highlightedRoomSet,
                selectedEntity,
                intrinsicWidth,
                intrinsicHeight,
            ),
        [rooms, readOnly, cleanMode, highlightedRoomSet, selectedEntity, intrinsicWidth, intrinsicHeight],
    );

    const cleanBlockLabels = useMemo(() => {
        const map = new Map<number, PastelBlockLabel>();
        if (!cleanMode) return map;
        for (const room of rooms) {
            const placed = computePastelBlockLabel(room);
            if (placed) {
                map.set(room.id, placed);
            }
        }
        return map;
    }, [cleanMode, rooms]);

    const cleanLegendItems = useMemo(() => {
        if (!cleanMode) return [];
        const grouped = new Map<string, { fill: string; categories: Set<string> }>();
        for (const room of rooms) {
            const style = getPastelRoomStyle(room.category);
            const entry = grouped.get(style.key);
            const catWord = formatCategoryWord(room.category);
            if (entry) {
                entry.categories.add(catWord);
            } else {
                grouped.set(style.key, {
                    fill: style.fill,
                    categories: new Set([catWord]),
                });
            }
        }
        return Array.from(grouped.entries()).map(([key, val]) => ({
            key,
            fill: val.fill,
            label: Array.from(val.categories).join(' / '),
        }));
    }, [cleanMode, rooms]);

    const getEffectiveNodeCoords = useCallback(
        (node: NavNodeRecord): { x: number; y: number } => {
            if (dragNodeState && dragNodeState.nodeId === node.id) {
                return { x: dragNodeState.currentX, y: dragNodeState.currentY };
            }
            return { x: toNumber(node.x), y: toNumber(node.y) };
        },
        [dragNodeState],
    );

    const activeCalibA = calibPointA ?? floor?.calibration_json?.point_a ?? null;
    const activeCalibB = calibPointB ?? floor?.calibration_json?.point_b ?? null;

    const handleViewportPointerDown = (e: React.PointerEvent<HTMLDivElement>) => {
        if (e.button === 1 || (e.button === 0 && e.altKey)) {
            e.preventDefault();
            setPanDragState({
                startClientX: e.clientX,
                startClientY: e.clientY,
                startPanX: pan.x,
                startPanY: pan.y,
                moved: true,
            });
            return;
        }

        if (e.button === 0 && toolMode === 'select') {
            setPanDragState({
                startClientX: e.clientX,
                startClientY: e.clientY,
                startPanX: pan.x,
                startPanY: pan.y,
                moved: false,
            });
        }
    };

    const handleViewportPointerMove = (e: React.PointerEvent<HTMLDivElement>) => {
        const imgPt = clientToImagePoint(e.clientX, e.clientY);
        if (imgPt) {
            setHoverPoint(imgPt);
        }

        if (dragNodeState && imgPt) {
            const dist = Math.hypot(imgPt.x - dragNodeState.startX, imgPt.y - dragNodeState.startY);
            setDragNodeState((prev) =>
                prev
                    ? {
                          ...prev,
                          currentX: imgPt.x,
                          currentY: imgPt.y,
                          moved: prev.moved || dist >= 2.5,
                      }
                    : null,
            );
            return;
        }

        if (panDragState) {
            const dx = e.clientX - panDragState.startClientX;
            const dy = e.clientY - panDragState.startClientY;
            const movedEnough = panDragState.moved || Math.hypot(dx, dy) >= 5;
            if (movedEnough) {
                setPan({
                    x: panDragState.startPanX + dx,
                    y: panDragState.startPanY + dy,
                });
                if (!panDragState.moved) {
                    setPanDragState((prev) => (prev ? { ...prev, moved: true } : null));
                }
            }
        }
    };

    const handleViewportPointerUp = (e: React.PointerEvent<HTMLDivElement>) => {
        if (dragNodeState) {
            const finished = dragNodeState;
            setDragNodeState(null);
            if (finished.moved) {
                onNodeMove(finished.nodeId, finished.currentX, finished.currentY);
            } else {
                const node = nodesById.get(finished.nodeId);
                if (node) {
                    onNodeClick(node);
                }
            }
            return;
        }

        if (panDragState) {
            const wasDrag = panDragState.moved;
            setPanDragState(null);
            if (wasDrag) {
                return;
            }
        }

        if (e.button !== 0 || e.altKey) {
            return;
        }

        // Handle clicks on background stage when SVG shape didn't capture it
        const target = e.target as HTMLElement | null;
        if (target && target.dataset.interactiveShape === 'true') {
            return;
        }

        const pt = clientToImagePoint(e.clientX, e.clientY);
        if (!pt) {
            return;
        }

        if (toolMode === 'draw_polygon' && draftPolygon.length >= 3 && onCompletePolygon) {
            const [firstX, firstY] = draftPolygon[0];
            const snapRadiusImg = Math.max(8, 14 / zoom);
            if (Math.hypot(pt.x - firstX, pt.y - firstY) <= snapRadiusImg) {
                onCompletePolygon();
                return;
            }
        }

        if (toolMode === 'select') {
            onSelectEntity(null);
            return;
        }

        onCanvasClick(pt.x, pt.y);
    };

    const cursorClass =
        dragNodeState || (panDragState && panDragState.moved)
            ? 'cursor-grabbing'
            : toolMode === 'select'
              ? 'cursor-grab'
              : 'cursor-crosshair';

    const pendingEdgeNode = pendingEdgeFromNodeId ? nodesById.get(pendingEdgeFromNodeId) : null;

    return (
        <div
            className={`flex h-full flex-col overflow-hidden shadow-sm ${
                readOnly
                    ? 'rounded-3xl border border-[#EDE9FE] bg-white'
                    : 'rounded-2xl border border-brand-200 bg-brand-900'
            }`}
        >
            {/* Top Viewer Bar: Zoom, Opacity, Layer Visibility, Scale Badge */}
            <div
                className={`flex flex-wrap items-center justify-between gap-2 border-b px-3.5 py-2.5 text-sm ${
                    readOnly
                        ? 'border-[#EDE9FE] bg-white text-[#3B0764]'
                        : 'border-brand-700 bg-brand-800 text-white'
                }`}
            >
                <div className="flex items-center gap-2">
                    <button
                        type="button"
                        onClick={() => zoomCentered(1 / 1.2)}
                        className={
                            readOnly
                                ? 'min-h-[40px] min-w-[40px] rounded-xl border-2 border-[#EDE9FE] bg-[#F5F2FF] px-2.5 py-1 text-lg font-extrabold text-[#5B21B6] transition hover:bg-[#EDE9FE] active:scale-[0.96] lg:min-h-[48px] lg:min-w-[48px] lg:rounded-2xl lg:px-3 lg:py-1.5 lg:text-2xl'
                                : 'min-h-10 rounded-xl border border-brand-600 bg-brand-700 px-3 py-1.5 text-base font-bold text-white transition hover:bg-brand-600'
                        }
                        title="Zoom Out"
                    >
                        −
                    </button>
                    <span
                        className={`min-w-[52px] text-center font-mono text-xs font-semibold lg:min-w-[58px] ${
                            readOnly ? 'text-[#5B21B6]' : 'text-brand-100'
                        }`}
                    >
                        {Math.round(zoom * 100)}%
                    </span>
                    <button
                        type="button"
                        onClick={() => zoomCentered(1.2)}
                        className={
                            readOnly
                                ? 'min-h-[40px] min-w-[40px] rounded-xl border-2 border-[#EDE9FE] bg-[#F5F2FF] px-2.5 py-1 text-lg font-extrabold text-[#5B21B6] transition hover:bg-[#EDE9FE] active:scale-[0.96] lg:min-h-[48px] lg:min-w-[48px] lg:rounded-2xl lg:px-3 lg:py-1.5 lg:text-2xl'
                                : 'min-h-10 rounded-xl border border-brand-600 bg-brand-700 px-3 py-1.5 text-base font-bold text-white transition hover:bg-brand-600'
                        }
                        title="Zoom In"
                    >
                        +
                    </button>
                    <button
                        type="button"
                        onClick={() => fitToViewport()}
                        className={
                            readOnly
                                ? 'ml-1 min-h-[40px] rounded-xl border-2 border-[#EDE9FE] bg-[#F5F2FF] px-3 py-1 text-sm font-bold text-[#5B21B6] transition hover:bg-[#EDE9FE] active:scale-[0.96] lg:min-h-[48px] lg:rounded-2xl lg:px-4 lg:py-1.5 lg:text-base'
                                : 'ml-1 min-h-10 rounded-xl border border-brand-600 bg-brand-700 px-3.5 py-1.5 text-sm font-bold text-white transition hover:bg-brand-600'
                        }
                        title="Fit drawing to viewport"
                    >
                        Fit
                    </button>
                    {!readOnly && (
                        <button
                            type="button"
                            onClick={() => {
                                setZoom(1);
                                setPan({ x: 16, y: 16 });
                            }}
                            className="min-h-10 rounded-xl border border-brand-600 bg-brand-700 px-3.5 py-1.5 text-sm font-bold text-white transition hover:bg-brand-600"
                            title="Reset to 100% pixel scale"
                        >
                            1:1
                        </button>
                    )}

                    {!readOnly && (
                        <label className="ml-3 flex items-center gap-2 text-xs font-medium text-brand-100">
                            <span>Drawing Opacity</span>
                            <input
                                type="range"
                                min={10}
                                max={100}
                                value={Math.round(imageOpacity * 100)}
                                onChange={(e) => setImageOpacity(Number(e.target.value) / 100)}
                                className="w-20 accent-brand-400"
                            />
                            <span className="w-8 font-mono">{Math.round(imageOpacity * 100)}%</span>
                        </label>
                    )}
                </div>

                {!readOnly && (
                    <div className="flex flex-wrap items-center gap-1.5">
                        {(
                            [
                                ['rooms', 'Rooms'],
                                ['nodes', 'Nodes'],
                                ['edges', 'Edges'],
                                ...(!readOnly ? [['kiosks', 'Kiosks'], ['unverifiedHighlight', 'Draft Halos']] : []),
                                ['labels', 'Labels'],
                            ] as [keyof ViewerLayerVisibility, string][]
                        ).map(([key, label]) => (
                            <button
                                key={key}
                                type="button"
                                onClick={() => setLayers((prev) => ({ ...prev, [key]: !prev[key] }))}
                                className={`min-h-10 rounded-xl border px-3 py-1.5 text-xs font-bold transition ${
                                    layers[key]
                                        ? 'border-brand-400 bg-brand-600 text-white shadow-xs'
                                        : 'border-brand-700 bg-brand-900/60 text-brand-200 hover:bg-brand-700/60'
                                }`}
                            >
                                {label}
                            </button>
                        ))}
                    </div>
                )}
            </div>

            {/* Viewer Notice Strip: Scale / Hover Coordinates / Drawing Dimensions (Admin Only) */}
            {!readOnly ? (
                <div className="flex flex-wrap items-center justify-between gap-2 border-b border-brand-700 bg-brand-900/90 px-3.5 py-2 text-xs text-brand-100">
                    <div className="flex flex-wrap items-center gap-2">
                        {floor ? (
                            <>
                                <span className="font-bold text-white">{floor.display_name}</span>
                                <span className="font-mono text-brand-200">
                                    {intrinsicWidth}×{intrinsicHeight} px
                                </span>
                                {floor.is_not_to_scale ? (
                                    <span className="rounded bg-amber-400/20 px-2 py-0.5 font-semibold text-amber-200">
                                        SCHEMATIC — NOT TO SCALE (Distances ESTIMATED)
                                    </span>
                                ) : (
                                    <span className="rounded bg-emerald-500/20 px-2 py-0.5 font-semibold text-emerald-200">
                                        Scale {floor.scale_verified ? 'Verified' : 'Unverified'}
                                    </span>
                                )}
                                {floor.scale_meters_per_px && (
                                    <span className="font-mono text-brand-200">
                                        {toNumber(floor.scale_meters_per_px).toFixed(5)} m/px
                                    </span>
                                )}
                            </>
                        ) : (
                            <span>Select or create a floor to inspect its plan drawing.</span>
                        )}
                    </div>
                    <div className="font-mono text-brand-200">
                        {hoverPoint ? `Cursor: (${hoverPoint.x.toFixed(1)}, ${hoverPoint.y.toFixed(1)}) px` : 'Hold Alt+Drag to pan'}
                    </div>
                </div>
            ) : floor ? (
                <div className="border-b border-[#EDE9FE] bg-[#F5F2FF]/70 px-4 py-2 text-base font-bold text-[#3B0764]">
                    {floor.display_name}
                </div>
            ) : null}

            {/* Interactive Canvas Container */}
            <div
                ref={viewportRef}
                onPointerDown={handleViewportPointerDown}
                onPointerMove={handleViewportPointerMove}
                onPointerUp={handleViewportPointerUp}
                className={`relative flex-1 select-none overflow-hidden ${
                    readOnly ? 'min-h-[260px] lg:min-h-[520px]' : 'min-h-[520px]'
                } ${cleanMode ? 'bg-[#FAF7FF]' : 'bg-brand-900'} ${cursorClass}`}
                style={
                    cleanMode
                        ? undefined
                        : {
                              backgroundImage:
                                  'radial-gradient(circle, rgba(196,181,253,0.18) 1px, transparent 1px)',
                              backgroundSize: '20px 20px',
                          }
                }
            >
                {!floor && (
                    <div className={`flex h-full items-center justify-center p-8 text-base ${cleanMode ? 'text-[#5B21B6]' : 'text-brand-200'}`}>
                        Choose a building and floor from the left panel or generate the deletable [SAMPLE DATA] draft.
                    </div>
                )}

                {floor && !imageUrl && (
                    <div className="flex h-full flex-col items-center justify-center gap-2 p-8 text-center">
                        <p className={`text-base font-medium ${cleanMode ? 'text-[#3B0764]' : 'text-brand-100'}`}>
                            No floor-plan drawing attached to {floor.display_name}.
                        </p>
                        <p className={`max-w-md text-xs ${cleanMode ? 'text-[#5B21B6]/80' : 'text-brand-200'}`}>
                            Upload the original PNG/JPG/WebP floor plan in the Floor Setup section on the left. Drawings are stored privately and served only inside /admin.
                        </p>
                    </div>
                )}

                {floor && imageUrl && (
                    <div
                        ref={stageRef}
                        style={{
                            width: `${intrinsicWidth}px`,
                            height: `${intrinsicHeight}px`,
                            transform: `translate(${pan.x}px, ${pan.y}px) scale(${zoom})`,
                            transformOrigin: '0 0',
                        }}
                        className={`absolute left-0 top-0 ${cleanMode ? 'bg-transparent' : 'shadow-2xl'}`}
                    >
                        {/* Base Layer Drawing (clean public view uses calibrated affine alignment when configured) */}
                        {readOnly &&
                        floor.public_image_path &&
                        floor.public_viewport_transform_json &&
                        floor.public_image_width_px &&
                        floor.public_image_height_px ? (
                            <div
                                className={`relative overflow-hidden ${cleanMode ? 'bg-transparent' : 'bg-white'}`}
                                style={{
                                    width: `${intrinsicWidth}px`,
                                    height: `${intrinsicHeight}px`,
                                }}
                            >
                                <img
                                    src={imageUrl}
                                    alt={`Floor plan for ${floor.display_name}`}
                                    width={floor.public_image_width_px}
                                    height={floor.public_image_height_px}
                                    draggable={false}
                                    style={{
                                        opacity: cleanMode ? underlayOpacity : imageOpacity,
                                        position: 'absolute',
                                        left: `${floor.public_viewport_transform_json.offset_x}px`,
                                        top: `${floor.public_viewport_transform_json.offset_y}px`,
                                        width: `${
                                            floor.public_image_width_px *
                                            floor.public_viewport_transform_json.scale_x
                                        }px`,
                                        height: `${
                                            floor.public_image_height_px *
                                            floor.public_viewport_transform_json.scale_y
                                        }px`,
                                        maxWidth: 'none',
                                        maxHeight: 'none',
                                    }}
                                    onError={() => {
                                        setImageLoadError(
                                            'Could not load private drawing image for this floor.',
                                        );
                                    }}
                                    className={`pointer-events-none block ${cleanMode ? '' : 'bg-white'}`}
                                />
                            </div>
                        ) : (
                            <img
                                src={imageUrl}
                                alt={`Floor plan for ${floor.display_name}`}
                                width={intrinsicWidth}
                                height={intrinsicHeight}
                                draggable={false}
                                style={{ opacity: cleanMode ? underlayOpacity : imageOpacity }}
                                onLoad={(e) => {
                                    const img = e.currentTarget;
                                    if (
                                        img.naturalWidth > 0 &&
                                        img.naturalHeight > 0 &&
                                        (!readOnly || !floor.public_image_path)
                                    ) {
                                        setNaturalSize({
                                            w: img.naturalWidth,
                                            h: img.naturalHeight,
                                        });
                                        if (!floor.image_width_px) {
                                            fitToViewport(img.naturalWidth, img.naturalHeight);
                                        }
                                    }
                                }}
                                onError={() => {
                                    setImageLoadError(
                                        'Could not load private drawing image for this floor.',
                                    );
                                }}
                                className={`pointer-events-none block h-full w-full object-contain ${cleanMode ? '' : 'bg-white'}`}
                            />
                        )}

                        {imageLoadError && (
                            <div className="absolute inset-0 flex items-center justify-center bg-slate-900/80 p-4 text-center text-sm text-rose-300">
                                {imageLoadError}
                            </div>
                        )}

                        {/* Vector Overlays Locked to Exact Image Coordinates */}
                        <svg
                            viewBox={`0 0 ${intrinsicWidth} ${intrinsicHeight}`}
                            width={intrinsicWidth}
                            height={intrinsicHeight}
                            className="absolute inset-0 h-full w-full overflow-visible"
                        >
                            <defs>
                                <filter id="pastel-room-shadow" x="-15%" y="-15%" width="130%" height="130%">
                                    <feDropShadow dx="0" dy="2" stdDeviation="3" floodColor="#5B21B6" floodOpacity="0.12" />
                                </filter>
                                {cleanMode &&
                                    rooms.map((room) => {
                                        const pts = room.hotspot_polygon_json ?? [];
                                        if (pts.length < 3) return null;
                                        return (
                                            <clipPath key={`clip-${room.id}`} id={`pastel-room-clip-${room.id}`}>
                                                <polygon points={pts.map(([x, y]) => `${x},${y}`).join(' ')} />
                                            </clipPath>
                                        );
                                    })}
                                <marker
                                    id="edge-arrow-verified"
                                    markerWidth="8"
                                    markerHeight="8"
                                    refX="14"
                                    refY="4"
                                    orient="auto"
                                >
                                    <path d="M0,1 L7,4 L0,7 Z" fill="#0284c7" />
                                </marker>
                                <marker
                                    id="edge-arrow-draft"
                                    markerWidth="8"
                                    markerHeight="8"
                                    refX="14"
                                    refY="4"
                                    orient="auto"
                                >
                                    <path d="M0,1 L7,4 L0,7 Z" fill="#d97706" />
                                </marker>
                                <marker
                                    id="edge-arrow-closed"
                                    markerWidth="8"
                                    markerHeight="8"
                                    refX="14"
                                    refY="4"
                                    orient="auto"
                                >
                                    <path d="M0,1 L7,4 L0,7 Z" fill="#dc2626" />
                                </marker>
                                <marker
                                    id="edge-arrow-highlight"
                                    markerWidth="8"
                                    markerHeight="8"
                                    refX="14"
                                    refY="4"
                                    orient="auto"
                                >
                                    <path d="M0,1 L7,4 L0,7 Z" fill="#7c3aed" />
                                </marker>
                            </defs>

                            {cleanMode ? (
                                <>
                                    {/* CLEAN MALL-DIRECTORY MODE (Kiosk Only) */}
                                    {/* 1. Hallway & Corridor Layer UNDER Rooms */}
                                    {layers.edges &&
                                        edges.map((edge) => {
                                            if (edge.edge_type !== 'hallway' && edge.edge_type !== 'outdoor') {
                                                return null;
                                            }
                                            const fromNode = nodesById.get(edge.from_node_id);
                                            const toNode = nodesById.get(edge.to_node_id);
                                            if (!fromNode || !toNode) return null;
                                            const p1 = getEffectiveNodeCoords(fromNode);
                                            const p2 = getEffectiveNodeCoords(toNode);
                                            return (
                                                <line
                                                    key={`clean-hall-${edge.id}`}
                                                    x1={p1.x}
                                                    y1={p1.y}
                                                    x2={p2.x}
                                                    y2={p2.y}
                                                    stroke="#E4E0EE"
                                                    strokeWidth={48}
                                                    strokeLinecap="round"
                                                    strokeLinejoin="round"
                                                />
                                            );
                                        })}

                                    {/* 2. Pastel Category Room Blocks + Inside UPPERCASE Labels */}
                                    {layers.rooms &&
                                        rooms.map((room) => {
                                            const isSelected =
                                                selectedEntity?.type === 'room' && selectedEntity.id === room.id;
                                            const isRoomHighlighted = highlightedRoomSet.has(room.id);
                                            const pts = room.hotspot_polygon_json ?? [];
                                            const pointsAttr = pts.map(([x, y]) => `${x},${y}`).join(' ');
                                            const cx = toNumber(room.hotspot_x);
                                            const cy = toNumber(room.hotspot_y);
                                            const pastel = getPastelRoomStyle(room.category);
                                            const blockLabel = cleanBlockLabels.get(room.id);

                                            return (
                                                <g key={`clean-room-${room.id}`}>
                                                    {pts.length >= 3 && (
                                                        <polygon
                                                            data-interactive-shape="true"
                                                            points={pointsAttr}
                                                            fill={pastel.fill}
                                                            fillOpacity={underlayOpacity > 0 ? 0.78 : 1}
                                                            stroke={isRoomHighlighted || isSelected ? '#A855F7' : '#FFFFFF'}
                                                            strokeWidth={isRoomHighlighted || isSelected ? 5 : 6}
                                                            strokeLinejoin="round"
                                                            filter="url(#pastel-room-shadow)"
                                                            onClick={(e) => {
                                                                if (readOnly && onRoomClick) {
                                                                    e.stopPropagation();
                                                                    onRoomClick(room);
                                                                } else if (!readOnly && toolMode === 'select') {
                                                                    e.stopPropagation();
                                                                    onSelectEntity({ type: 'room', id: room.id });
                                                                }
                                                            }}
                                                            className={
                                                                (readOnly && onRoomClick) || (!readOnly && toolMode === 'select')
                                                                    ? 'cursor-pointer'
                                                                    : ''
                                                            }
                                                        />
                                                    )}

                                                    {pts.length < 3 && (cx > 0 || cy > 0) && !isRoomHighlighted && (
                                                        <circle
                                                            data-interactive-shape="true"
                                                            cx={cx}
                                                            cy={cy}
                                                            r={7}
                                                            fill={pastel.fill}
                                                            stroke={isSelected ? '#A855F7' : '#FFFFFF'}
                                                            strokeWidth={isSelected ? 3 : 2}
                                                            onClick={(e) => {
                                                                if (readOnly && onRoomClick) {
                                                                    e.stopPropagation();
                                                                    onRoomClick(room);
                                                                } else if (!readOnly && toolMode === 'select') {
                                                                    e.stopPropagation();
                                                                    onSelectEntity({ type: 'room', id: room.id });
                                                                }
                                                            }}
                                                            className={
                                                                (readOnly && onRoomClick) || (!readOnly && toolMode === 'select')
                                                                    ? 'cursor-pointer'
                                                                    : ''
                                                            }
                                                        />
                                                    )}

                                                    {(layers.labels || isRoomHighlighted) && blockLabel && (
                                                        <g
                                                            clipPath={`url(#pastel-room-clip-${room.id})`}
                                                            className="pointer-events-none"
                                                        >
                                                            <title>{blockLabel.fullText}</title>
                                                            <text
                                                                x={blockLabel.centerX}
                                                                y={
                                                                    blockLabel.lines.length === 1
                                                                        ? blockLabel.centerY + blockLabel.fontSize * 0.34
                                                                        : blockLabel.centerY - blockLabel.lineHeight * 0.5 + blockLabel.fontSize * 0.34
                                                                }
                                                                textAnchor="middle"
                                                                fontSize={blockLabel.fontSize}
                                                                fontWeight={800}
                                                                letterSpacing="0.03em"
                                                                fill={pastel.textColor}
                                                            >
                                                                {blockLabel.lines.length === 1 ? (
                                                                    blockLabel.lines[0]
                                                                ) : (
                                                                    <>
                                                                        <tspan x={blockLabel.centerX} dy={0}>
                                                                            {blockLabel.lines[0]}
                                                                        </tspan>
                                                                        <tspan x={blockLabel.centerX} dy={blockLabel.lineHeight}>
                                                                            {blockLabel.lines[1]}
                                                                        </tspan>
                                                                    </>
                                                                )}
                                                            </text>
                                                        </g>
                                                    )}
                                                </g>
                                            );
                                        })}

                                    {/* 3. Active Route Line & Admin Editable Edges (ON TOP of Rooms) */}
                                    {layers.edges &&
                                        edges.map((edge) => {
                                            const isSelected =
                                                selectedEntity?.type === 'nav_edge' && selectedEntity.id === edge.id;
                                            const isHighlighted = highlightedEdgeSet.has(edge.id);
                                            if (readOnly && !isHighlighted && !edge.is_closed) {
                                                return null;
                                            }
                                            const fromNode = nodesById.get(edge.from_node_id);
                                            const toNode = nodesById.get(edge.to_node_id);
                                            if (!fromNode || !toNode) return null;
                                            const p1 = getEffectiveNodeCoords(fromNode);
                                            const p2 = getEffectiveNodeCoords(toNode);

                                            if (readOnly && !isHighlighted && edge.is_closed) {
                                                return (
                                                    <line
                                                        key={`clean-closed-${edge.id}`}
                                                        x1={p1.x}
                                                        y1={p1.y}
                                                        x2={p2.x}
                                                        y2={p2.y}
                                                        stroke="#dc2626"
                                                        strokeWidth={2.5}
                                                        strokeDasharray="6 4"
                                                        strokeOpacity={0.7}
                                                    />
                                                );
                                            }

                                            if (isHighlighted) {
                                                return (
                                                    <g
                                                        key={`clean-route-${edge.id}`}
                                                        data-interactive-shape="true"
                                                        onClick={(e) => {
                                                            if (!readOnly && toolMode === 'select') {
                                                                e.stopPropagation();
                                                                onSelectEntity({ type: 'nav_edge', id: edge.id });
                                                            }
                                                        }}
                                                        className={!readOnly && toolMode === 'select' ? 'cursor-pointer' : 'pointer-events-none'}
                                                    >
                                                        {!readOnly && (
                                                            <line
                                                                data-interactive-shape="true"
                                                                x1={p1.x}
                                                                y1={p1.y}
                                                                x2={p2.x}
                                                                y2={p2.y}
                                                                stroke="transparent"
                                                                strokeWidth={14}
                                                            />
                                                        )}
                                                        <line
                                                            x1={p1.x}
                                                            y1={p1.y}
                                                            x2={p2.x}
                                                            y2={p2.y}
                                                            stroke="#C4B5FD"
                                                            strokeWidth={10}
                                                            strokeLinecap="round"
                                                        />
                                                        <line
                                                            x1={p1.x}
                                                            y1={p1.y}
                                                            x2={p2.x}
                                                            y2={p2.y}
                                                            stroke="#7C3AED"
                                                            strokeWidth={4.5}
                                                            strokeDasharray="2 8"
                                                            strokeLinecap="round"
                                                        />
                                                    </g>
                                                );
                                            }

                                            const adminStroke = isSelected
                                                ? '#5B21B6'
                                                : edge.is_closed
                                                  ? '#dc2626'
                                                  : !edge.is_verified && layers.unverifiedHighlight
                                                    ? '#d97706'
                                                    : '#8B5CF6';

                                            return (
                                                <g
                                                    key={`clean-admin-edge-${edge.id}`}
                                                    data-interactive-shape="true"
                                                    onClick={(e) => {
                                                        if (toolMode === 'select') {
                                                            e.stopPropagation();
                                                            onSelectEntity({ type: 'nav_edge', id: edge.id });
                                                        }
                                                    }}
                                                    className={toolMode === 'select' ? 'cursor-pointer' : ''}
                                                >
                                                    <line
                                                        data-interactive-shape="true"
                                                        x1={p1.x}
                                                        y1={p1.y}
                                                        x2={p2.x}
                                                        y2={p2.y}
                                                        stroke="transparent"
                                                        strokeWidth={14}
                                                    />
                                                    <line
                                                        data-interactive-shape="true"
                                                        x1={p1.x}
                                                        y1={p1.y}
                                                        x2={p2.x}
                                                        y2={p2.y}
                                                        stroke={adminStroke}
                                                        strokeWidth={isSelected ? 3.5 : 1.75}
                                                        strokeOpacity={0.85}
                                                        strokeDasharray={
                                                            edge.is_closed
                                                                ? '6 4'
                                                                : !edge.is_verified || !edge.is_accessible
                                                                  ? '5 3'
                                                                  : undefined
                                                        }
                                                    />
                                                </g>
                                            );
                                        })}

                                    {/* Live Connect-Edge Preview in Admin Kiosk View */}
                                    {!readOnly && toolMode === 'connect_edge' && pendingEdgeNode && hoverPoint && (
                                        <line
                                            x1={toNumber(pendingEdgeNode.x)}
                                            y1={toNumber(pendingEdgeNode.y)}
                                            x2={hoverPoint.x}
                                            y2={hoverPoint.y}
                                            stroke="#7C3AED"
                                            strokeWidth={2.5}
                                            strokeDasharray="6 4"
                                            className="pointer-events-none"
                                        />
                                    )}

                                    {/* 4. Stairs / Elevators / Ramps Badges, Route Dots, & Admin Editable Nodes */}
                                    {layers.nodes &&
                                        nodes.map((node) => {
                                            const pos = getEffectiveNodeCoords(node);
                                            const isConnector =
                                                node.node_type === 'stairs' ||
                                                node.node_type === 'elevator' ||
                                                node.node_type === 'ramp';
                                            const isSelected =
                                                selectedEntity?.type === 'nav_node' && selectedEntity.id === node.id;
                                            const isPendingFrom = pendingEdgeFromNodeId === node.id;
                                            const isHighlighted = highlightedNodeSet.has(node.id);
                                            const isCurrentStep = currentStepNodeId === node.id;

                                            if (readOnly && !isConnector && !isHighlighted && !isCurrentStep) {
                                                return null;
                                            }

                                            return (
                                                <g
                                                    key={`clean-node-${node.id}`}
                                                    data-interactive-shape="true"
                                                    transform={`translate(${pos.x}, ${pos.y})`}
                                                    onPointerDown={(e) => {
                                                        if (!readOnly && toolMode === 'select' && e.button === 0 && !e.altKey) {
                                                            e.stopPropagation();
                                                            const pt = clientToImagePoint(e.clientX, e.clientY);
                                                            setDragNodeState({
                                                                nodeId: node.id,
                                                                startX: pos.x,
                                                                startY: pos.y,
                                                                currentX: pt ? pt.x : pos.x,
                                                                currentY: pt ? pt.y : pos.y,
                                                                moved: false,
                                                            });
                                                        } else if (!readOnly && toolMode === 'connect_edge' && e.button === 0) {
                                                            e.stopPropagation();
                                                            onNodeClick(node);
                                                        }
                                                    }}
                                                    className={
                                                        !readOnly && (toolMode === 'select' || toolMode === 'connect_edge')
                                                            ? 'cursor-pointer'
                                                            : 'pointer-events-none'
                                                    }
                                                >
                                                    {!readOnly && !node.is_verified && layers.unverifiedHighlight && (
                                                        <circle
                                                            data-interactive-shape="true"
                                                            cx={0}
                                                            cy={0}
                                                            r={14}
                                                            fill="none"
                                                            stroke="#f59e0b"
                                                            strokeWidth={2}
                                                            strokeDasharray="4 3"
                                                        />
                                                    )}

                                                    {isCurrentStep && (
                                                        <circle
                                                            data-interactive-shape="true"
                                                            cx={0}
                                                            cy={0}
                                                            r={21}
                                                            fill="rgba(251, 191, 36, 0.34)"
                                                            stroke="#FBBF24"
                                                            strokeWidth={2.5}
                                                        />
                                                    )}

                                                    {(isSelected || isPendingFrom) && (
                                                        <circle
                                                            data-interactive-shape="true"
                                                            cx={0}
                                                            cy={0}
                                                            r={16}
                                                            fill="none"
                                                            stroke="#38bdf8"
                                                            strokeWidth={2.5}
                                                        />
                                                    )}

                                                    {isConnector ? (
                                                        <g data-interactive-shape="true">
                                                            <rect
                                                                data-interactive-shape="true"
                                                                x={-12}
                                                                y={-12}
                                                                width={24}
                                                                height={24}
                                                                rx={6}
                                                                fill="#FFFFFF"
                                                                stroke={isCurrentStep ? '#FBBF24' : isSelected ? '#5B21B6' : '#C4B5FD'}
                                                                strokeWidth={isCurrentStep || isSelected ? 2.5 : 1.8}
                                                            />
                                                            {node.node_type === 'stairs' && (
                                                                <path
                                                                    data-interactive-shape="true"
                                                                    d="M-6 5 H-2 V1 H2 V-3 H6"
                                                                    fill="none"
                                                                    stroke="#5B21B6"
                                                                    strokeWidth={2.2}
                                                                    strokeLinecap="round"
                                                                    strokeLinejoin="round"
                                                                />
                                                            )}
                                                            {node.node_type === 'elevator' && (
                                                                <g data-interactive-shape="true" fill="none" stroke="#5B21B6" strokeWidth={1.8} strokeLinecap="round" strokeLinejoin="round">
                                                                    <rect x={-5.5} y={-5.5} width={11} height={11} rx={2} />
                                                                    <path d="M-2.2 -1 L0 -3.2 L2.2 -1 M-2.2 1 L0 3.2 L2.2 1" />
                                                                </g>
                                                            )}
                                                            {node.node_type === 'ramp' && (
                                                                <path
                                                                    data-interactive-shape="true"
                                                                    d="M-6 5 L6 -4 V5 Z"
                                                                    fill="none"
                                                                    stroke="#5B21B6"
                                                                    strokeWidth={2}
                                                                    strokeLinejoin="round"
                                                                />
                                                            )}
                                                        </g>
                                                    ) : isCurrentStep ? (
                                                        <circle
                                                            data-interactive-shape="true"
                                                            cx={0}
                                                            cy={0}
                                                            r={13}
                                                            fill="#FBBF24"
                                                            stroke="#FFFFFF"
                                                            strokeWidth={3}
                                                        />
                                                    ) : (
                                                        <circle
                                                            data-interactive-shape="true"
                                                            cx={0}
                                                            cy={0}
                                                            r={isSelected || isPendingFrom ? 7 : 5.5}
                                                            fill={isSelected ? '#3B0764' : '#7C3AED'}
                                                            stroke="#FFFFFF"
                                                            strokeWidth={1.8}
                                                        />
                                                    )}
                                                </g>
                                            );
                                        })}

                                    {/* Kiosk Badges in Admin Kiosk View */}
                                    {!readOnly &&
                                        layers.kiosks &&
                                        kiosks.map((kiosk) => {
                                            const anchor = nodesById.get(kiosk.assigned_node_id);
                                            if (!anchor) return null;
                                            const pos = getEffectiveNodeCoords(anchor);
                                            const isSelected =
                                                selectedEntity?.type === 'kiosk' && selectedEntity.id === kiosk.id;
                                            return (
                                                <g
                                                    key={`clean-kiosk-${kiosk.id}`}
                                                    data-interactive-shape="true"
                                                    transform={`translate(${pos.x + 12}, ${pos.y - 26})`}
                                                    onClick={(e) => {
                                                        if (toolMode === 'select') {
                                                            e.stopPropagation();
                                                            onSelectEntity({ type: 'kiosk', id: kiosk.id });
                                                        }
                                                    }}
                                                    className={toolMode === 'select' ? 'cursor-pointer' : ''}
                                                >
                                                    <rect
                                                        data-interactive-shape="true"
                                                        x={0}
                                                        y={0}
                                                        width={86}
                                                        height={18}
                                                        rx={4}
                                                        fill={isSelected ? '#be185d' : '#db2777'}
                                                        stroke={!kiosk.is_verified ? '#f59e0b' : '#ffffff'}
                                                        strokeWidth={2}
                                                        strokeDasharray={!kiosk.is_verified ? '4 2' : undefined}
                                                    />
                                                    <text
                                                        data-interactive-shape="true"
                                                        x={43}
                                                        y={12}
                                                        textAnchor="middle"
                                                        fontSize={8.5}
                                                        fontWeight={700}
                                                        fill="#ffffff"
                                                    >
                                                        KIOSK {kiosk.code}
                                                    </text>
                                                </g>
                                            );
                                        })}

                                    {/* 5. Destination Map Pins ON TOP of Rooms & Route */}
                                    {layers.rooms &&
                                        rooms.map((room) => {
                                            if (!highlightedRoomSet.has(room.id)) return null;
                                            const cx = toNumber(room.hotspot_x);
                                            const cy = toNumber(room.hotspot_y);
                                            if (cx <= 0 && cy <= 0) return null;
                                            return (
                                                <g
                                                    key={`clean-dest-pin-${room.id}`}
                                                    data-interactive-shape="true"
                                                    transform={`translate(${cx}, ${cy})`}
                                                    onClick={(e) => {
                                                        if (readOnly && onRoomClick) {
                                                            e.stopPropagation();
                                                            onRoomClick(room);
                                                        }
                                                    }}
                                                    className={readOnly && onRoomClick ? 'cursor-pointer' : 'pointer-events-none'}
                                                >
                                                    <path
                                                        data-interactive-shape="true"
                                                        d="M0 0 C-7 -9 -11 -14 -11 -20 A11 11 0 1 1 11 -20 C11 -14 7 -9 0 0 Z"
                                                        fill="#7C3AED"
                                                        stroke="#FFFFFF"
                                                        strokeWidth={2.5}
                                                        strokeLinejoin="round"
                                                    />
                                                    <circle data-interactive-shape="true" cx={0} cy={-20} r={4.2} fill="#FFFFFF" />
                                                </g>
                                            );
                                        })}
                                </>
                            ) : (
                                <>
                            {/* 1. Room Polygons & Hotspots */}
                            {layers.rooms &&
                                rooms.map((room) => {
                                    const isSelected =
                                        selectedEntity?.type === 'room' && selectedEntity.id === room.id;
                                    const isRoomHighlighted = highlightedRoomSet.has(room.id);
                                    const pts = room.hotspot_polygon_json ?? [];
                                    const pointsAttr = pts.map(([x, y]) => `${x},${y}`).join(' ');
                                    const cx = toNumber(room.hotspot_x);
                                    const cy = toNumber(room.hotspot_y);

                                    const strokeColor = cleanMode
                                        ? isRoomHighlighted || isSelected
                                            ? '#A855F7'
                                            : '#C4B5FD'
                                        : isRoomHighlighted
                                          ? '#7c3aed'
                                          : isSelected
                                            ? '#5b21b6'
                                            : !room.is_verified && layers.unverifiedHighlight
                                              ? '#d97706'
                                              : room.staff_only
                                                ? '#be123c'
                                                : '#0f766e';

                                    const fillColor = cleanMode
                                        ? isRoomHighlighted || isSelected
                                            ? '#F3E8FF'
                                            : '#EDE9FE'
                                        : isRoomHighlighted
                                          ? 'rgba(124, 58, 237, 0.25)'
                                          : isSelected
                                            ? 'rgba(91, 33, 182, 0.22)'
                                            : room.staff_only
                                              ? 'rgba(225, 29, 72, 0.16)'
                                              : !room.is_verified && layers.unverifiedHighlight
                                                ? 'rgba(245, 158, 11, 0.18)'
                                                : 'rgba(13, 148, 136, 0.14)';

                                    return (
                                        <g key={`room-${room.id}`}>
                                            {pts.length >= 3 && (
                                                <polygon
                                                    data-interactive-shape="true"
                                                    points={pointsAttr}
                                                    fill={fillColor}
                                                    stroke={strokeColor}
                                                    strokeWidth={isRoomHighlighted || isSelected ? 3.5 : 2}
                                                    strokeLinejoin={cleanMode ? 'round' : undefined}
                                                    strokeDasharray={!room.is_verified && layers.unverifiedHighlight ? '8 4' : undefined}
                                                    onClick={(e) => {
                                                        if (readOnly && onRoomClick) {
                                                            e.stopPropagation();
                                                            onRoomClick(room);
                                                        } else if (!readOnly && toolMode === 'select') {
                                                            e.stopPropagation();
                                                            onSelectEntity({ type: 'room', id: room.id });
                                                        }
                                                    }}
                                                    className={(readOnly && onRoomClick) || (!readOnly && toolMode === 'select') ? 'cursor-pointer' : ''}
                                                />
                                            )}

                                            {(cx > 0 || cy > 0) && (
                                                <g
                                                    data-interactive-shape="true"
                                                    onClick={(e) => {
                                                        if (readOnly && onRoomClick) {
                                                            e.stopPropagation();
                                                            onRoomClick(room);
                                                        } else if (!readOnly && toolMode === 'select') {
                                                            e.stopPropagation();
                                                            onSelectEntity({ type: 'room', id: room.id });
                                                        }
                                                    }}
                                                    className={(readOnly && onRoomClick) || (!readOnly && toolMode === 'select') ? 'cursor-pointer' : ''}
                                                >
                                                    {cleanMode ? (
                                                        isRoomHighlighted ? (
                                                            /* Clean-Mode Destination Map Pin at exact (cx, cy) */
                                                            <g data-interactive-shape="true" transform={`translate(${cx}, ${cy})`}>
                                                                <path
                                                                    data-interactive-shape="true"
                                                                    d="M0 0 C-7 -9 -11 -14 -11 -20 A11 11 0 1 1 11 -20 C11 -14 7 -9 0 0 Z"
                                                                    fill="#7C3AED"
                                                                    stroke="#ffffff"
                                                                    strokeWidth={2.5}
                                                                    strokeLinejoin="round"
                                                                />
                                                                <circle data-interactive-shape="true" cx={0} cy={-20} r={4.2} fill="#ffffff" />
                                                            </g>
                                                        ) : pts.length < 3 ? (
                                                            <circle
                                                                data-interactive-shape="true"
                                                                cx={cx}
                                                                cy={cy}
                                                                r={5.5}
                                                                fill="#C4B5FD"
                                                                stroke="#ffffff"
                                                                strokeWidth={1.5}
                                                            />
                                                        ) : null
                                                    ) : (
                                                        <circle
                                                            data-interactive-shape="true"
                                                            cx={cx}
                                                            cy={cy}
                                                            r={isRoomHighlighted ? 8 : 6}
                                                            fill={strokeColor}
                                                            stroke="#ffffff"
                                                            strokeWidth={1.5}
                                                        />
                                                    )}
                                                    {(layers.labels || isRoomHighlighted) && (() => {
                                                        const placement = roomLabelPlacements.get(room.id);
                                                        if (!placement) {
                                                            return null;
                                                        }
                                                        const labelMidX = placement.boxX + placement.width / 2;
                                                        const labelMidY = placement.boxY + placement.height / 2;
                                                        return (
                                                            <g>
                                                                <title>{placement.fullText}</title>
                                                                {placement.showLeader && (
                                                                    <line
                                                                        x1={placement.anchorX}
                                                                        y1={placement.anchorY}
                                                                        x2={labelMidX}
                                                                        y2={labelMidY}
                                                                        stroke={strokeColor}
                                                                        strokeWidth={1}
                                                                        strokeDasharray="2 2"
                                                                        opacity={0.75}
                                                                    />
                                                                )}
                                                                {!cleanMode && (
                                                                    <rect
                                                                        data-interactive-shape="true"
                                                                        x={placement.boxX}
                                                                        y={placement.boxY}
                                                                        width={placement.width}
                                                                        height={placement.height}
                                                                        rx={3}
                                                                        fill={
                                                                            isRoomHighlighted
                                                                                ? 'rgba(91, 33, 182, 0.95)'
                                                                                : 'rgba(46, 16, 101, 0.88)'
                                                                        }
                                                                        stroke={strokeColor}
                                                                        strokeWidth={1}
                                                                    />
                                                                )}
                                                                <text
                                                                    data-interactive-shape="true"
                                                                    x={labelMidX}
                                                                    y={
                                                                        placement.lines.length > 1
                                                                            ? placement.boxY + 9.5
                                                                            : placement.boxY + 10.2
                                                                    }
                                                                    textAnchor="middle"
                                                                    fontSize={cleanMode ? (placement.lines.length > 1 ? 8.8 : 9.5) : (placement.lines.length > 1 ? 8.5 : 9)}
                                                                    fontWeight={cleanMode ? (isRoomHighlighted ? 800 : 700) : 600}
                                                                    fill={cleanMode ? '#3B0764' : '#ffffff'}
                                                                    stroke={cleanMode ? '#ffffff' : undefined}
                                                                    strokeWidth={cleanMode ? 3 : undefined}
                                                                    strokeLinejoin={cleanMode ? 'round' : undefined}
                                                                    paintOrder={cleanMode ? 'stroke' : undefined}
                                                                >
                                                                    {placement.lines.length === 1 ? (
                                                                        placement.lines[0]
                                                                    ) : (
                                                                        <>
                                                                            <tspan x={labelMidX} dy={0}>
                                                                                {placement.lines[0]}
                                                                            </tspan>
                                                                            <tspan x={labelMidX} dy={9.5}>
                                                                                {placement.lines[1]}
                                                                            </tspan>
                                                                        </>
                                                                    )}
                                                                </text>
                                                            </g>
                                                        );
                                                    })()}
                                                </g>
                                            )}
                                        </g>
                                    );
                                })}

                            {/* 2. Navigation Edges (including highlighted route segment support) */}
                            {layers.edges &&
                                edges.map((edge) => {
                                    const fromNode = nodesById.get(edge.from_node_id);
                                    const toNode = nodesById.get(edge.to_node_id);
                                    if (!fromNode || !toNode) {
                                        return null;
                                    }

                                    const p1 = getEffectiveNodeCoords(fromNode);
                                    const p2 = getEffectiveNodeCoords(toNode);
                                    const isSelected =
                                        selectedEntity?.type === 'nav_edge' && selectedEntity.id === edge.id;
                                    const isHighlighted = highlightedEdgeSet.has(edge.id);

                                    const strokeColor = cleanMode
                                        ? isHighlighted
                                            ? '#7C3AED'
                                            : edge.is_closed
                                              ? '#dc2626'
                                              : '#DDD6FE'
                                        : isHighlighted
                                          ? '#7c3aed'
                                          : isSelected
                                            ? '#5b21b6'
                                            : edge.is_closed
                                              ? '#dc2626'
                                              : !edge.is_verified && layers.unverifiedHighlight
                                                ? '#d97706'
                                                : edge.is_accessible
                                                  ? '#0284c7'
                                                  : '#475569';

                                    const markerId = edge.one_way
                                        ? isHighlighted
                                            ? 'url(#edge-arrow-highlight)'
                                            : edge.is_closed
                                              ? 'url(#edge-arrow-closed)'
                                              : !edge.is_verified
                                                ? 'url(#edge-arrow-draft)'
                                                : 'url(#edge-arrow-verified)'
                                        : undefined;

                                    const midX = (p1.x + p2.x) / 2;
                                    const midY = (p1.y + p2.y) / 2;

                                    return (
                                        <g
                                            key={`edge-${edge.id}`}
                                            data-interactive-shape="true"
                                            onClick={(e) => {
                                                if (toolMode === 'select') {
                                                    e.stopPropagation();
                                                    onSelectEntity({ type: 'nav_edge', id: edge.id });
                                                }
                                            }}
                                            className={toolMode === 'select' ? 'cursor-pointer' : ''}
                                        >
                                            {/* Wide hit target */}
                                            <line
                                                data-interactive-shape="true"
                                                x1={p1.x}
                                                y1={p1.y}
                                                x2={p2.x}
                                                y2={p2.y}
                                                stroke="transparent"
                                                strokeWidth={14}
                                            />
                                            {isHighlighted && (
                                                <line
                                                    data-interactive-shape="true"
                                                    x1={p1.x}
                                                    y1={p1.y}
                                                    x2={p2.x}
                                                    y2={p2.y}
                                                    stroke={cleanMode ? '#C4B5FD' : 'rgba(124, 58, 237, 0.35)'}
                                                    strokeWidth={10}
                                                    strokeLinecap="round"
                                                />
                                            )}
                                            <line
                                                data-interactive-shape="true"
                                                x1={p1.x}
                                                y1={p1.y}
                                                x2={p2.x}
                                                y2={p2.y}
                                                stroke={strokeColor}
                                                strokeOpacity={
                                                    cleanMode && !isHighlighted
                                                        ? highlightedEdgeSet.size > 0
                                                            ? 0.45
                                                            : 0.85
                                                        : readOnly && highlightedEdgeSet.size > 0 && !isHighlighted
                                                          ? 0.25
                                                          : 1
                                                }
                                                strokeWidth={isSelected || isHighlighted ? 4.5 : cleanMode ? 2 : 2.5}
                                                strokeLinecap={cleanMode && isHighlighted ? 'round' : undefined}
                                                strokeDasharray={
                                                    cleanMode && isHighlighted
                                                        ? '8 6'
                                                        : edge.is_closed
                                                          ? '6 4'
                                                          : !edge.is_verified || !edge.is_accessible
                                                            ? '5 3'
                                                            : undefined
                                                }
                                                markerEnd={markerId}
                                            />
                                            {layers.labels && (!readOnly || isHighlighted || zoom >= 1.25) && (
                                                <g transform={`translate(${midX}, ${midY})`}>
                                                    <rect
                                                        data-interactive-shape="true"
                                                        x={-30}
                                                        y={-9}
                                                        width={60}
                                                        height={14}
                                                        rx={3}
                                                        fill="rgba(255,255,255,0.92)"
                                                        stroke={strokeColor}
                                                        strokeWidth={1}
                                                    />
                                                    <text
                                                        data-interactive-shape="true"
                                                        x={0}
                                                        y={1}
                                                        textAnchor="middle"
                                                        fontSize={8.5}
                                                        fontWeight={700}
                                                        fill={strokeColor}
                                                    >
                                                        {toNumber(edge.distance).toFixed(1)}m
                                                        {edge.distance_is_verified ? '' : ' EST'}
                                                    </text>
                                                </g>
                                            )}
                                        </g>
                                    );
                                })}

                            {/* Live Connect-Edge Preview */}
                            {toolMode === 'connect_edge' && pendingEdgeNode && hoverPoint && (
                                <line
                                    x1={toNumber(pendingEdgeNode.x)}
                                    y1={toNumber(pendingEdgeNode.y)}
                                    x2={hoverPoint.x}
                                    y2={hoverPoint.y}
                                    stroke="#38bdf8"
                                    strokeWidth={2.5}
                                    strokeDasharray="6 4"
                                    className="pointer-events-none"
                                />
                            )}

                            {/* 3. Navigation Nodes */}
                            {layers.nodes &&
                                nodes.map((node) => {
                                    const pos = getEffectiveNodeCoords(node);
                                    const visual = getNodeVisual(node.node_type);
                                    const isSelected =
                                        selectedEntity?.type === 'nav_node' && selectedEntity.id === node.id;
                                    const isPendingFrom = pendingEdgeFromNodeId === node.id;
                                    const isHighlighted = highlightedNodeSet.has(node.id);
                                    const isCurrentStep = currentStepNodeId === node.id;

                                    return (
                                        <g
                                            key={`node-${node.id}`}
                                            data-interactive-shape="true"
                                            onPointerDown={(e) => {
                                                if (!readOnly && toolMode === 'select' && e.button === 0 && !e.altKey) {
                                                    e.stopPropagation();
                                                    const pt = clientToImagePoint(e.clientX, e.clientY);
                                                    setDragNodeState({
                                                        nodeId: node.id,
                                                        startX: pos.x,
                                                        startY: pos.y,
                                                        currentX: pt ? pt.x : pos.x,
                                                        currentY: pt ? pt.y : pos.y,
                                                        moved: false,
                                                    });
                                                } else if (!readOnly && toolMode === 'connect_edge' && e.button === 0) {
                                                    e.stopPropagation();
                                                    onNodeClick(node);
                                                }
                                            }}
                                            className={
                                                !readOnly && (toolMode === 'select' || toolMode === 'connect_edge')
                                                    ? 'cursor-pointer'
                                                    : ''
                                            }
                                        >
                                            {!readOnly && !node.is_verified && layers.unverifiedHighlight && (
                                                <circle
                                                    data-interactive-shape="true"
                                                    cx={pos.x}
                                                    cy={pos.y}
                                                    r={14}
                                                    fill="none"
                                                    stroke="#f59e0b"
                                                    strokeWidth={2}
                                                    strokeDasharray="4 3"
                                                />
                                            )}

                                            {isCurrentStep && (
                                                <circle
                                                    data-interactive-shape="true"
                                                    cx={pos.x}
                                                    cy={pos.y}
                                                    r={cleanMode ? 21 : 22}
                                                    fill={cleanMode ? 'rgba(251, 191, 36, 0.32)' : 'rgba(124, 58, 237, 0.25)'}
                                                    stroke={cleanMode ? '#FBBF24' : '#5b21b6'}
                                                    strokeWidth={cleanMode ? 2.5 : 3}
                                                />
                                            )}

                                            {(isSelected || isPendingFrom || isHighlighted) && !(cleanMode && isCurrentStep) && (
                                                <circle
                                                    data-interactive-shape="true"
                                                    cx={pos.x}
                                                    cy={pos.y}
                                                    r={cleanMode ? 13 : 16}
                                                    fill="none"
                                                    stroke={isHighlighted ? '#7c3aed' : '#38bdf8'}
                                                    strokeWidth={cleanMode ? 2 : 2.5}
                                                />
                                            )}

                                            <circle
                                                data-interactive-shape="true"
                                                cx={pos.x}
                                                cy={pos.y}
                                                r={
                                                    cleanMode
                                                        ? isCurrentStep
                                                            ? 13
                                                            : isHighlighted
                                                              ? 8
                                                              : 6
                                                        : isCurrentStep || isHighlighted
                                                          ? 10
                                                          : 9
                                                }
                                                fill={
                                                    cleanMode
                                                        ? isCurrentStep
                                                            ? '#FBBF24'
                                                            : isHighlighted
                                                              ? '#7C3AED'
                                                              : node.node_type === 'hallway' || node.node_type === 'outdoor_walkway'
                                                                ? '#C4B5FD'
                                                                : visual.color
                                                        : visual.color
                                                }
                                                stroke="#ffffff"
                                                strokeWidth={cleanMode && isCurrentStep ? 3 : 2}
                                                fillOpacity={readOnly && highlightedNodeSet.size > 0 && !isHighlighted && !isCurrentStep ? 0.38 : 1}
                                            />
                                            {(!cleanMode || isCurrentStep || (node.node_type !== 'hallway' && node.node_type !== 'outdoor_walkway')) && (
                                                <text
                                                    data-interactive-shape="true"
                                                    x={pos.x}
                                                    y={pos.y + 3}
                                                    textAnchor="middle"
                                                    fontSize={cleanMode && isCurrentStep ? 8 : 7.5}
                                                    fontWeight={cleanMode && isCurrentStep ? 800 : 700}
                                                    fill={cleanMode && isCurrentStep ? '#3B0764' : '#ffffff'}
                                                >
                                                    {visual.short}
                                                </text>
                                            )}

                                            {(layers.labels || isCurrentStep || isHighlighted) &&
                                                (!readOnly ||
                                                    zoom >= 1.25 ||
                                                    isCurrentStep ||
                                                    isHighlighted ||
                                                    (node.node_type !== 'hallway' && node.node_type !== 'outdoor_walkway')) &&
                                                (node.label || (!readOnly && !node.is_verified)) && (
                                                <text
                                                    data-interactive-shape="true"
                                                    x={pos.x}
                                                    y={pos.y + 21}
                                                    textAnchor="middle"
                                                    fontSize={9.5}
                                                    fontWeight={600}
                                                    fill="#2e1065"
                                                    stroke="#ffffff"
                                                    strokeWidth={2.5}
                                                    paintOrder="stroke"
                                                >
                                                    {isCurrentStep ? '▶ ' : ''}
                                                    {!readOnly && !node.is_verified ? '[DRAFT] ' : ''}
                                                    {node.label ?? node.node_type}
                                                </text>
                                            )}
                                        </g>
                                    );
                                })}

                            {/* 4. Kiosk Badges */}
                            {layers.kiosks &&
                                kiosks.map((kiosk) => {
                                    const anchor = nodesById.get(kiosk.assigned_node_id);
                                    if (!anchor) {
                                        return null;
                                    }
                                    const pos = getEffectiveNodeCoords(anchor);
                                    const isSelected =
                                        selectedEntity?.type === 'kiosk' && selectedEntity.id === kiosk.id;

                                    return (
                                        <g
                                            key={`kiosk-${kiosk.id}`}
                                            data-interactive-shape="true"
                                            transform={`translate(${pos.x + 12}, ${pos.y - 26})`}
                                            onClick={(e) => {
                                                if (toolMode === 'select') {
                                                    e.stopPropagation();
                                                    onSelectEntity({ type: 'kiosk', id: kiosk.id });
                                                }
                                            }}
                                            className={toolMode === 'select' ? 'cursor-pointer' : ''}
                                        >
                                            <rect
                                                data-interactive-shape="true"
                                                x={0}
                                                y={0}
                                                width={86}
                                                height={18}
                                                rx={4}
                                                fill={isSelected ? '#be185d' : '#db2777'}
                                                stroke={!kiosk.is_verified ? '#f59e0b' : '#ffffff'}
                                                strokeWidth={2}
                                                strokeDasharray={!kiosk.is_verified ? '4 2' : undefined}
                                            />
                                            <text
                                                data-interactive-shape="true"
                                                x={43}
                                                y={12}
                                                textAnchor="middle"
                                                fontSize={8.5}
                                                fontWeight={700}
                                                fill="#ffffff"
                                            >
                                                KIOSK {kiosk.code}
                                            </text>
                                        </g>
                                    );
                                })}
                                </>
                            )}

                            {/* 4b. Prominent "YOU ARE HERE" Marker Pin */}
                            {youAreHereNodeId !== null &&
                                (() => {
                                    const hereNode = nodesById.get(youAreHereNodeId);
                                    if (!hereNode) return null;
                                    const hpos = getEffectiveNodeCoords(hereNode);
                                    return cleanMode ? (
                                        <g data-interactive-shape="true" transform={`translate(${hpos.x}, ${hpos.y})`} className="pointer-events-none">
                                            <circle cx={0} cy={0} r={24} fill="rgba(251, 191, 36, 0.32)" className="animate-pulse" />
                                            <circle cx={0} cy={0} r={18} fill="none" stroke="#FBBF24" strokeWidth={2} strokeOpacity={0.55} />
                                            <circle cx={0} cy={0} r={11} fill="#FBBF24" stroke="#ffffff" strokeWidth={3} />
                                            <g transform="translate(0, -30)">
                                                <rect x={-48} y={-11} width={96} height={22} rx={11} fill="#3B0764" stroke="#ffffff" strokeWidth={1.5} />
                                                <text x={0} y={3} textAnchor="middle" fontSize={10} fontWeight={800} fill="#ffffff">
                                                    You are here
                                                </text>
                                            </g>
                                        </g>
                                    ) : (
                                        <g data-interactive-shape="true" transform={`translate(${hpos.x}, ${hpos.y})`} className="pointer-events-none">
                                            <circle cx={0} cy={0} r={24} fill="rgba(251, 191, 36, 0.28)" stroke="#f59e0b" strokeWidth={3} />
                                            <circle cx={0} cy={0} r={11} fill="#5b21b6" stroke="#ffffff" strokeWidth={2.5} />
                                            <g transform="translate(0, -30)">
                                                <rect x={-56} y={-11} width={112} height={20} rx={5} fill="#5b21b6" stroke="#fbbf24" strokeWidth={1.5} />
                                                <text x={0} y={2} textAnchor="middle" fontSize={9} fontWeight={800} fill="#ffffff">
                                                    ★ YOU ARE HERE
                                                </text>
                                            </g>
                                        </g>
                                    );
                                })()}

                            {/* 5. Draft Room Polygon In Progress */}
                            {draftPolygon.length > 0 && (
                                <g className="pointer-events-none">
                                    <polygon
                                        points={draftPolygon.map(([x, y]) => `${x},${y}`).join(' ')}
                                        fill="rgba(56, 189, 248, 0.18)"
                                        stroke="#0284c7"
                                        strokeWidth={2}
                                        strokeDasharray="6 4"
                                    />
                                    {hoverPoint && toolMode === 'draw_polygon' && (
                                        <line
                                            x1={draftPolygon[draftPolygon.length - 1][0]}
                                            y1={draftPolygon[draftPolygon.length - 1][1]}
                                            x2={hoverPoint.x}
                                            y2={hoverPoint.y}
                                            stroke="#0284c7"
                                            strokeWidth={1.5}
                                            strokeDasharray="4 4"
                                        />
                                    )}
                                    {draftPolygon.map(([vx, vy], idx) => (
                                        <circle
                                            key={`draft-v-${idx}`}
                                            cx={vx}
                                            cy={vy}
                                            r={idx === 0 ? 6 : 4.5}
                                            fill={idx === 0 ? '#0ea5e9' : '#ffffff'}
                                            stroke="#0369a1"
                                            strokeWidth={2}
                                        />
                                    ))}
                                </g>
                            )}

                            {/* 6. Scale Calibration Two-Point Ruler */}
                            {(activeCalibA || activeCalibB) && (
                                <g className="pointer-events-none">
                                    {activeCalibA && activeCalibB && (
                                        <line
                                            x1={activeCalibA.x}
                                            y1={activeCalibA.y}
                                            x2={activeCalibB.x}
                                            y2={activeCalibB.y}
                                            stroke="#eab308"
                                            strokeWidth={2.5}
                                            strokeDasharray="7 4"
                                        />
                                    )}
                                    {activeCalibA && (
                                        <g transform={`translate(${activeCalibA.x}, ${activeCalibA.y})`}>
                                            <circle cx={0} cy={0} r={8} fill="#eab308" stroke="#1e293b" strokeWidth={2} />
                                            <text x={0} y={3} textAnchor="middle" fontSize={9} fontWeight={800} fill="#1e293b">
                                                A
                                            </text>
                                        </g>
                                    )}
                                    {activeCalibB && (
                                        <g transform={`translate(${activeCalibB.x}, ${activeCalibB.y})`}>
                                            <circle cx={0} cy={0} r={8} fill="#eab308" stroke="#1e293b" strokeWidth={2} />
                                            <text x={0} y={3} textAnchor="middle" fontSize={9} fontWeight={800} fill="#1e293b">
                                                B
                                            </text>
                                        </g>
                                    )}
                                </g>
                            )}
                        </svg>
                    </div>
                )}

                {/* Floating Bottom-Left Category Legend Pill (cleanMode only) */}
                {cleanMode && showLegend && cleanLegendItems.length > 0 && (
                    <div className="pointer-events-none absolute bottom-3 left-3 z-10 flex max-w-[92%] flex-wrap items-center gap-x-3 gap-y-1.5 rounded-2xl border border-[#EDE9FE] bg-white/95 px-3.5 py-2 text-xs font-bold text-[#3B0764] shadow-md backdrop-blur-xs">
                        {cleanLegendItems.map((item) => (
                            <span key={item.key} className="inline-flex items-center gap-1.5">
                                <span
                                    className="inline-block h-3 w-3 shrink-0 rounded-full border border-[#3B0764]/15"
                                    style={{ backgroundColor: item.fill }}
                                />
                                <span>{item.label}</span>
                            </span>
                        ))}
                    </div>
                )}
            </div>

            {showLegend && !cleanMode && (
                <div className="flex flex-wrap items-center gap-3.5 border-t border-brand-700 bg-brand-900 px-4 py-2.5 text-sm font-semibold text-brand-100">
                    <span className="font-extrabold uppercase tracking-wider text-brand-200">Legend:</span>
                    <span className="inline-flex items-center gap-1.5">
                        <span className="inline-block h-3.5 w-3.5 rounded-full border border-accent-400 bg-brand-700" />
                        You Are Here
                    </span>
                    <span className="inline-flex items-center gap-1.5">
                        <span className="inline-block h-2 w-5 rounded bg-brand-500" />
                        Active Route / Destination
                    </span>
                    <span className="inline-flex items-center gap-1.5">
                        <span className="inline-block h-3 w-3 rounded-full border border-white bg-emerald-600" />
                        Entrance (EN)
                    </span>
                    <span className="inline-flex items-center gap-1.5">
                        <span className="inline-block h-3 w-3 rounded-full border border-white bg-green-600" />
                        Elevator (EL)
                    </span>
                    <span className="inline-flex items-center gap-1.5">
                        <span className="inline-block h-3 w-3 rounded-full border border-white bg-teal-600" />
                        Ramp (RP)
                    </span>
                    <span className="inline-flex items-center gap-1.5">
                        <span className="inline-block h-3 w-3 rounded-full border border-white bg-orange-600" />
                        Stairs (ST)
                    </span>
                    <span className="inline-flex items-center gap-1.5">
                        <span className="inline-block h-1.5 w-4 border-b-2 border-dashed border-red-500" />
                        Closed
                    </span>
                </div>
            )}
        </div>
    );
};
