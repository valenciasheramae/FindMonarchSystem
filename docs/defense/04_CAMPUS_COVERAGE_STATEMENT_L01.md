# FindMonarchs — Campus Coverage Statement for Defense (Limitation L-01)

> **Source of Truth Verified:** Published `MapVersion #1` (`"SISC Campus Map v1 (Verified Release)"`) validated via `php artisan findmonarchs:validate-map --map-version=1`:  
> **Status:** `published` · **Publish Gate:** `PASS (READY)` · **Critical Blockers:** `0` · **Advisory Warnings:** `85` · **Unverified (D-2) Items:** `0`  
> **Limitation L-01 Compliance:** Only the buildings, floors, rooms, connections, and kiosks explicitly present and verified in `MapVersion #1` are supported by FindMonarchs.

---

## 1. Published Graph & Spatial Totals (`MapVersion #1`)

| Metric | Live Published Count | Notes |
| :--- | :---: | :--- |
| **Buildings / Zones** | **8** | `6` indoor multi-level/single-level buildings + `2` outdoor standalone landmarks (`CLINIC`, `PARK`) |
| **Floor Plans Imported** | **26** | All `26` drawings stored privately on disk (`campus_maps`) using exact printed floor titles |
| **Rooms & Facilities** | **231** | **`180`** Public Routable · **`5`** Public Unroutable (no door node on drawing) · **`46`** Staff-Only (hidden from public search) |
| **Navigation Nodes (`NavNode`)** | **396** | Includes indoor hallways/entrances/room entries/connectors + `20` outdoor courtyard/portal/landmark nodes |
| **Navigation Edges (`NavEdge`)** | **429** | `304` verified-accessible indoor/outdoor edges · `67` upper stair-locked floor edges flagged `is_verified_accessible = false` (advisory warning) · stairs & closed emergency/stage links |
| **Vertical Connectors (`FloorConnector`)** | **14** | `2` Accessible Elevators (`COLLEGE Main Elevator`, `WEST Elevator GF–5F`), `1` Accessible Ramp (`CENTER 2F RAMP DOWN`), `11` Stairways (`50` total connector stops) |
| **Configured Kiosks (`Kiosk`)** | **5** | Placed at `ADMIN`, `COLLEGE`, `WEST`, `EAST`, and `LUX` ground/main entrances (`L-07`) |

---

## 2. Building-by-Building Routability & Accessibility Coverage

| Building / Zone (`Code`) | Floors Covered (Exact Printed Names) | Total Rooms | Public Routable | Public Unroutable (`primary_node_id = null` & Reason) | Vertical Connectors | Accessible Coverage & Exact Reason (`L-01` / `D-9`) |
| :--- | :--- | :---: | :---: | :--- | :--- | :--- |
| **Admin Building** (`ADMIN`) | `ADMIN GROUND FLOOR` (1)<br>`ADMIN SECOND FLOOR` (2)<br>`ADMIN THIRD FLOOR` (3)<br>`ADMIN FOURTH FLOOR` (4)<br>`ADMIN FIFTH FLOOR` (5) | **54** | **35** | **3 public** (`ACCOUNTING / FINANCE` 12.10 sqm on GF, `LUX CONFERENCE` on 2F, `PHOTOCOPY AREA` on 3F — no doorway drawn in `LAYOUT/ADMIN*.png`)<br>*(plus `16` staff-only rooms)* | `Stairway 1 (Southwest)` (1F–5F)<br>`Stairway 2 (Center-Right)` (1F–5F)<br>`Stairway 3 (Northeast)` (1F–2F) | **Ground Floor Only accessible** (step-free main entrance). **2F–5F are NOT wheelchair-accessible** (no elevator or ramp exists in Admin Building drawings; accessible routing blocks with `NO_VERIFIED_ACCESSIBLE_ROUTE`). |
| **College Building** (`COLLEGE`) | `COLLEGE BUILDING LOWER GROUND` (0)<br>`COLLEGE BUILDING FIRST FLOOR` (1)<br>`COLLEGE BUILDING SECOND FLOOR` (2)<br>`COLLEGE BUILDING THIRD FLOOR` (3)<br>`COLLEGE BUILDING FOURTH FLOOR` (4)<br>`COLLEGE BUILDING FIFTH FLOOR` (5) | **69** | **58** | **1 public** (`STUDENTS' LOUNGE` on Lower Ground — no doorway drawn on `COLLEGELOWEGROUNDFLOOR.png`)<br>*(plus `10` staff-only rooms)* | `Main Elevator` (LG–5F, **Verified Accessible**)<br>`Stairway 1 (West / Elevator Lobby)` (LG–5F)<br>`Stairway 3 / Basement Steps` (LG–1F)<br>*(Unlinked stub `Stairway 2 LG Center` flagged as advisory warning)* | **All 6 floors accessible & routable** via `MAIN ENTRANCE (RAMP UP Foot)` + `Main Elevator` (`103` verified-accessible edges). |
| **West Wing** (`WEST`) | `WEST WING GROUND FLOOR` (1)<br>`WEST WING SECOND FLOOR` (2)<br>`WEST WING THIRD FLOOR` (3)<br>`WEST WING FOURTH FLOOR` (4)<br>`WEST WING FIFTH FLOOR` (5)<br>`WEST WING SIXTH FLOOR` (6) | **39** | **34** | **0 public**<br>*(plus `5` staff-only rooms)* | `West Wing Elevator (Ground–5th Floor Only)` (**Verified Accessible**, stops 1F–5F)<br>`West Wing Stairway 1 (Southeast)` (1F–6F) | **Ground–5F accessible** via `West Wing Elevator`; **`WEST WING SIXTH FLOOR` (`SCHOOL OF THE FUTURE`, `VIEWING HALL`) is NOT accessible** (elevator terminates at 5F; 6F reachable via stairs only). |
| **Center Zone** (`CENTER`) | `CENTER ZONE GROUND FLOOR` (1)<br>`CENTER ZONE SECOND FLOOR` (2)<br>`CENTER ZONE THIRD FLOOR` (3)<br>`CENTER ZONE FOURTH FLOOR` (4)<br>`CENTER ZONE FIFTH FLOOR` (5) | **33** | **27** | **0 public**<br>*(plus `6` staff-only rooms)* | `Center Zone Stairway 1 (2F–3F NE)`<br>`Center Zone Upper Stairs (3F–5F East)`<br>`Center Zone 2F SE Stairs (DOWN)`<br>**`Center Zone 2F RAMP DOWN`** (**Verified Accessible**, connects to East 2F) | Center Zone has **no internal elevator**; however, **all 5 floors (`1F–5F`) are verified-accessible via horizontal West Wing bridges (`West 1F–5F <-> Center 1F–5F`) + West Wing Elevator** (`62` verified-accessible edges). |
| **East Wing** (`EAST`) | `EAST WING FIRST FLOOR` (1)<br>`EAST WING SECOND FLOOR` (2)<br>`EAST WING THIRD FLOOR` (3) | **27** | **22** | **1 public** (`HIGHSCHOOL DEPUTY PRINCIPAL'S OFFICE` on 1F — doorway unconfirmed in `EASTWINGGroundFloor.png`)<br>*(plus `4` staff-only rooms)* | `East Wing Stairway 2 (Main Public Stairs)` (1F–3F)<br>`East Wing Stairway 1 (NE — Staff & Emergency Only)` *(closed links)* | **1F accessible** via South Main Entrance (subject to field threshold check `WT-EST-01`). East Wing has **no internal elevator**; **2F & 3F are accessible via West Wing Elevator -> Center Zone Bridges -> `Center 2F RAMP DOWN` (to East 2F) or `Center 3F Hallway Bridge` (to East 3F)**. |
| **Luxembourg Hall** (`LUX`) | `LUXEMBOURG HALL` (1) | **7** | **2** (`HALL AREA`, `STAGE AREA`) | **0 public**<br>*(plus `5` staff-only Corner Rooms; 4 outer/inner NW & NE rooms have no drawn doors)* | Center Front Stage Steps (`stairs`); Closed backstage wing stairs (`is_closed = true`); Closed SE Emergency Exit (`is_closed = true`) | **`HALL AREA` accessible** via step-free `9.650 m` South Main Entrance; **`STAGE AREA` is stairs-only** (no stage ramp shown; accessible mode blocks). |
| **Clinic** (`CLINIC`) | Standalone Outdoor Location (`0` floor plans) | **1** | **1** | **0** | N/A | **Accessible** via `map visualization.png` courtyard walkway (`CLINIC` pin). |
| **Monarchs Park** (`PARK`) | Standalone Outdoor Location (`0` floor plans) | **1** | **1** | **0** | N/A | **Accessible** via `map visualization.png` courtyard walkways (`MONARCHS PARK` pin). |

---

## 3. Explicitly NOT Covered (Defense Honesty List — Limitation L-01 to L-10)

1. **`Lux Gate 1` and `Lux Gate 2`** *(named in `LAYOUT.pdf` Needs Analysis)*: Not drawn on any of the 27 PNG source drawings and not present in `FindMonarchssystem_db`; kiosks start at the 5 main building entrances instead.
2. **Two Unlabeled Buildings on `map visualization.png`**: No floor plans or room inventories exist for those structures in `LAYOUT/`, so they are excluded per `L-01`.
3. **5 Unroutable Public Spaces & 46 Staff-Only Spaces**: Public rooms lacking visible/confirmed doorway nodes (`ACCOUNTING / FINANCE` 12.10 sqm, `LUX CONFERENCE`, `PHOTOCOPY AREA`, `College LG STUDENTS' LOUNGE`, `East 1F HIGHSCHOOL DEPUTY PRINCIPAL'S OFFICE`) are searchable as locations on floor plans but cannot compute turn-by-turn routes (`can_route = false`), and `46` non-public utility/storage rooms are hidden (`staff_only = true`).
4. **Verified Physical Distances (`scale_verified = false`)**: All 26 floor plans and the campus overview are marked `NOT TO SCALE` / `SCHEMATIC — NOT TO SCALE`; distances shown are **`ESTIMATED`** proportional weights, **not** physically surveyed meters.
5. **Kiosks Inside Center Zone or Upper Floors (`L-07`)**: Kiosks are configured at ground/main entrance lobbies of `ADMIN`, `COLLEGE`, `WEST`, `EAST`, and `LUX` only.
6. **Live GPS Tracking, Indoor Positioning & Offline Mode (`L-02`, `L-04`)**: Intentionally excluded; mobile progress advances solely via manual step confirmations (`"Yes, I'm here"`) over an active network connection, with a strict 8-hour session cap (`L-08`).
7. **Admin Web User-Management CRUD (`/admin/users`)**: Currently placeholder UI; admin/editor accounts are provisioned via CLI (`php artisan findmonarchs:create-user`).
8. **Kiosk Idle Advertisements**: Formally removed from Phase 9 scope per client/user approval (`2026-12-04`).
