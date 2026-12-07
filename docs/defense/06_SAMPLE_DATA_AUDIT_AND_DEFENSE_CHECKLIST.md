# FindMonarchs — Sample Data Audit & Defense Readiness Checklist

> **Verified At:** `2026-12-04` (Phase 10 Step B)

---

## 1. `[SAMPLE DATA]` Cleanliness Audit (Database, Storage & Codebase)

| Surface Checked | Status | Verification Details |
| :--- | :--- | :--- |
| **Live MySQL Database (`FindMonarchssystem_db`)** | **`CLEAN`** | **`0`** `[SAMPLE DATA]` `MapVersion`s, buildings, floors, rooms, nodes, edges, or kiosks exist. Only published **`MapVersion #1` (`"SISC Campus Map v1 (Verified Release)"`)** is live (`8` buildings/zones, `26` floors, `231` rooms, `5` kiosks). |
| **Pre-Defense Analytics Telemetry** | **`CLEARED`** | The `13` pre-defense development logs (`search_logs`, `route_logs`, `navigation_sessions`) were truncated upon user approval (`0` rows each) so `/admin/reports` begins at a clean baseline for defense demos. |
| **Private Map Storage (`storage/app/private/campus-maps`)** | **`CLEAN`** | Contains **only** the `27` official SISC PNG drawings (`ADMINGroundFloor.png`–`map visualization.png`). **`0`** `uploads/sample-grid-*.png` test images remain on disk. |
| **`database/seeders/DatabaseSeeder.php`** | **`CLEAN`** | Stock `test@example.com` stub removed per CP-031 authorization; staff accounts are provisioned cleanly via `php artisan findmonarchs:create-user`. |
| **In-App `[SAMPLE DATA]` Sandbox Generator** (`HierarchyPanel.tsx` / `MapVersionController.php`) | **`CLEARLY LABELED (KEPT FOR PRACTICE)`** | Retained per explicit user instruction (`"+ Create [SAMPLE DATA] Floor"`). Generated fixtures always carry `[SAMPLE DATA]` prefixes, `Draft`-only status, `is_verified = false`, `MapVersionRollbackService` rollback block, and one-click `Delete [SAMPLE DATA]` cleanup — never visible to kiosks/phones. |

---

## 2. Pre-Defense Operational Verification Checklist

1. **Servers Running:**
   - Apache / Laravel Web Server (`php artisan serve` or XAMPP Apache vhost) & MySQL (`FindMonarchssystem_db`) running.
   - Verify built Vite bundle (`public/build/manifest.json`) is up to date (built cleanly via `npm.cmd run build`).
2. **Database & Publish Integrity Check (`CMD / PowerShell`):**
   - Run `php artisan findmonarchs:validate-map --map-version=1` -> confirm `Publish Gate: PASS (READY) | Critical Blockers: 0 | Unverified (D-2): 0`.
   - Confirm `MapVersion #1` shows `"SISC Campus Map v1 (Verified Release)"` `[published]`.
3. **Demo Hygiene During Defense (`is_test` Tagging):**
   - When demonstrating Admin Route Tester (`Map Workspace`) or Draft Previews (`?preview_draft=1`), events automatically record `is_test = true`, preserving `"Real Activity Only"` isolation on `/admin/reports`.
   - When demonstrating staff `?is_test=1` queries while signed in, confirm `/admin/reports` switches smoothly between **`Real Activity Only`**, **`Test Activity Only`**, and **`Combined (Real + Test)`**.
4. **Honest Claims Reminder (Do Not Overstate):**
   - Never claim live GPS positioning, offline access (`L-02`), physical meter calibration (`scale_verified = false` — all distances shown as `ESTIMATED`), or coverage of `Lux Gate 1 & 2` / the 2 unlabeled overview buildings (`L-01`).
   - State plainly that **58 automated PHPUnit tests (2,873 assertions)** passed (`60.29s`), while physical SISC walk-tests and human SUS/timing evaluations vs. asking guards are documented as structured protocols (**`NOT RUN`**) ready for execution.
