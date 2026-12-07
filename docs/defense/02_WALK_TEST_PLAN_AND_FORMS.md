# FindMonarchs — Physical Data-Accuracy Walk-Test Plan & Record Forms

> **Status:** **`NOT RUN`** (Prepared for on-site verification at SISC; do not mark outcomes until each route is physically walked.)  
> **Important Calibration Note:** In published `MapVersion #1`, all 26 floor records currently have `is_not_to_scale = true` and `scale_verified = false`. Displayed distances carry the **`ESTIMATED`** badge. Walk-testers must verify **path topology, hallway/stair/elevator/ramp continuity, printed floor labels, doorway placement, and accessible step-free validity** rather than exact meter tape accuracy.

---

## 1. Walk-Test Route Schedule (At Least 1 Route Per Floor + Stairs & Elevator/Ramp Coverage)

| Route ID | Building | Target Floor(s) | Start Kiosk / Origin Node | Target Routable Destination | Connector(s) & Mode Exercised | Specific Field Checks Required |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **WT-ADM-01** | Admin (`ADMIN`) | `ADMIN GROUND FLOOR` | `KIOSK-ADMIN` (`MAIN ENTRANCE`) | `OFFICE OF THE REGISTRAR` & `STUFF SHOP` | Standard + **Accessible** (Ground Level) | Verify south/main entrance step-free apron; confirm `"Stuff Shop"` vs `"Staff Shop"` signage. |
| **WT-ADM-02** | Admin (`ADMIN`) | `Ground -> ADMIN SECOND FLOOR` | `KIOSK-ADMIN` | `CAPS` & `HE ROOM` | **Standard (`Stairway 1` / `Stairway 2`)** & **Accessible (Must Block)** | Confirm Admin 2F reachable via stairs; confirm no public elevator exists (`NO_VERIFIED_ACCESSIBLE_ROUTE`). |
| **WT-ADM-03** | Admin (`ADMIN`) | `2F -> ADMIN THIRD FLOOR` | `MAIN ENTRANCE` | `BASIC ED LIBRARY` | Standard (`Stairway 1` / `Stairway 2`) | Verify Basic Ed Library entry & pass-section passage. |
| **WT-ADM-04** | Admin (`ADMIN`) | `3F -> ADMIN FOURTH FLOOR` | `MAIN ENTRANCE` | `COLLEGE LIBRARY` & `THESES SECTION` | Standard (`Stairway 1` / `Stairway 2`) | Verify 4F College Library open aisle matches system step instructions. |
| **WT-ADM-05** | Admin (`ADMIN`) | `4F -> ADMIN FIFTH FLOOR` | `MAIN ENTRANCE` | `MINI THEATER` & `ROOM 502 (502)` | Standard (`Stairway 1` / `Stairway 2`) | Verify 5F classroom doors (`501`, `502`) & Mini Theater entry. |
| **WT-COL-00** | College (`COLLEGE`) | `COLLEGE BUILDING LOWER GROUND` | `KIOSK-COLLEGE` (`MAIN ENTRANCE RAMP UP Foot`) | `DIGITAL LABORATORY FOR IT INNOVATION` | **Accessible (`Main Elevator`)** + **Stairs (`Stairway 1` / `Stairway 3 Basement Steps`)** | Walk BOTH elevator & stair paths down to LG; verify `Stairway 2 LG Center` has no link (`unlinked stub` note) and `STUDENTS' LOUNGE` LG is marked unroutable. |
| **WT-COL-01** | College (`COLLEGE`) | `COLLEGE BUILDING FIRST FLOOR` | `KIOSK-COLLEGE` | `OFFICE OF THE STUDENT AFFAIRS & DISCIPLINE` | Standard + **Accessible (`RAMP UP` entrance)** | Confirm `RAMP UP` grade & handrails are usable for wheelchairs; confirm `OSAD` office door. |
| **WT-COL-02** | College (`COLLEGE`) | `1F -> COLLEGE BUILDING SECOND FLOOR` | `KIOSK-COLLEGE` | `CITE LABORATORY 3` | **Accessible (`Main Elevator`)** + **Stairs (`Stairway 1`)** | Walk both elevator and stairs routes to CITE Lab 3. |
| **WT-COL-03** | College (`COLLEGE`) | `1F -> COLLEGE BUILDING THIRD FLOOR` | `KIOSK-COLLEGE` | `NURSING SKILLS LABORATORY` | **Accessible (`Main Elevator`)** + Stairs (`Stairway 1`) | Confirm elevator stops cleanly on 3F & directional corridor turns. |
| **WT-COL-04** | College (`COLLEGE`) | `1F -> COLLEGE BUILDING FOURTH FLOOR` | `KIOSK-COLLEGE` | `PSYCH LABORATORY` & `ROOM 402 (402)` | **Accessible (`Main Elevator`)** + Stairs (`Stairway 1`) | Verify disambiguation between College Room 402 and Center/West rooms. |
| **WT-COL-05** | College (`COLLEGE`) | `1F -> COLLEGE BUILDING FIFTH FLOOR` | `KIOSK-COLLEGE` | `ROOM 501 (501)` | **Accessible (`Main Elevator`)** + Stairs (`Stairway 1`) | Verify elevator reaches 5F and College 501 vs Admin 501 separation. |
| **WT-WST-01** | West Wing (`WEST`) | `WEST WING GROUND FLOOR` | `KIOSK-WEST` (`West Wing South Main Entrance`) | `CAPS OFFICE` & `TECHNICAL ARTS ROOM` | Standard + **Accessible** (South Double Doors) | Verify south entrance threshold & GF room labels. |
| **WT-WST-02** | West Wing (`WEST`) | `GF -> WEST WING SECOND FLOOR` | `KIOSK-WEST` | `ROOM 215 (215)` | **Accessible (`West Wing Elevator`)** + **Stairs (`West Wing Stairway 1`)** | Walk both elevator and southeast stairway routes. |
| **WT-WST-03** | West Wing (`WEST`) | `GF -> WEST WING THIRD FLOOR` | `KIOSK-WEST` | `ROOM 313 (313)` | **Accessible (`West Wing Elevator`)** + Stairs (`West Wing Stairway 1`) | Verify 3F hallway & room sequence. |
| **WT-WST-04** | West Wing (`WEST`) | `GF -> WEST WING FOURTH FLOOR` | `KIOSK-WEST` | `ROOM 409 (409)` | **Accessible (`West Wing Elevator`)** + Stairs (`West Wing Stairway 1`) | Verify 4F elevator landing & room entries. |
| **WT-WST-05** | West Wing (`WEST`) | `GF -> WEST WING FIFTH FLOOR` | `KIOSK-WEST` | `DRAWING ROOM` | **Accessible (`West Wing Elevator`)** + Stairs (`West Wing Stairway 1`) | Verify elevator reaches 5F lobby (its upper terminus). |
| **WT-WST-06** | West Wing (`WEST`) | `5F -> WEST WING SIXTH FLOOR` | `KIOSK-WEST` | `SCHOOL OF THE FUTURE` | **Stairs Only (`West Wing Stairway 1`)** & **Accessible (Must Block)** | Verify elevator does **not** go to 6F physically & accessible routing blocks (`NO_VERIFIED_ACCESSIBLE_ROUTE`). |
| **WT-CNT-01** | Center Zone (`CENTER`) | `CENTER ZONE GROUND FLOOR` | `KIOSK-WEST` -> West/Center GF Bridge | `COMPUTER LABORATORY 1` | **Accessible** (`West GF <-> Center GF` corridor bridge) | Confirm horizontal corridor between West GF & Center GF is open and step-free. |
| **WT-CNT-02** | Center Zone (`CENTER`) | `CENTER ZONE SECOND FLOOR` | `KIOSK-WEST` -> Elev 2F -> Bridge | `ROOM 210 (210)` | **Accessible (`West Elev 2F + Bridge`)** + **Stairs (`Center Stairway 1 [2F–3F]`)** | Confirm West 2F -> Center 2F bridge open status. |
| **WT-CNT-03** | Center Zone (`CENTER`) | `CENTER ZONE THIRD FLOOR` | `KIOSK-WEST` -> Elev 3F -> Bridge | `ROOM 310 (310)` | **Accessible (`West Elev 3F + Bridge`)** + Stairs (`Upper Stairs`) | Confirm West 3F -> Center 3F bridge & NE stairways match map. |
| **WT-CNT-04** | Center Zone (`CENTER`) | `CENTER ZONE FOURTH FLOOR` | `KIOSK-WEST` -> Elev 4F -> Bridge | `BAND ROOM` | **Accessible (`West Elev 4F + Bridge`)** + Stairs (`Center Zone Upper Stairs`) | Confirm 4F bridge & Band Room doorway. |
| **WT-CNT-05** | Center Zone (`CENTER`) | `CENTER ZONE FIFTH FLOOR` | `KIOSK-WEST` -> Elev 5F -> Bridge | `MAC LABORATORY` | **Accessible (`West Elev 5F + Bridge`)** + Stairs (`Center Zone Upper Stairs`) | Confirm 5F bridge from West Wing reaches Mac Lab step-free. |
| **WT-EST-01** | East Wing (`EAST`) | `EAST WING FIRST FLOOR` | `KIOSK-EAST` (`South Main Entrance`) | `FACULTY OFFICE` & `PRINCIPAL'S OFFICE` | Standard + **Accessible** (**Physical D-9 check on south doorway**) | Check whether East Wing south doorway actually has steps or a ramp/level threshold! Also confirm `HIGHSCHOOL DEPUTY PRINCIPAL'S OFFICE` doorway location for future v2 update. |
| **WT-EST-02** | East Wing (`EAST`) | `EAST WING SECOND FLOOR` | A) `KIOSK-EAST` (Stairs)<br>B) `KIOSK-WEST` -> Elev 2F -> `Center 2F RAMP DOWN` | `ROOM 204 (204)` | A) **Stairs (`East Wing Stairway 2`)**<br>B) **Accessible (`Center Zone 2nd Floor RAMP DOWN`)** | **Priority D-9 Verification:** Physically walk `Center 2F RAMP DOWN` into East Wing 2F and confirm it is unlocked and wheelchair-safe; confirm `East Wing Stairway 1` remains staff/emergency only. |
| **WT-EST-03** | East Wing (`EAST`) | `EAST WING THIRD FLOOR` | A) `KIOSK-EAST` (Stairs)<br>B) `KIOSK-WEST` -> Elev 3F -> Center 3F Bridge | `ROOM 304B (304B)` | A) **Stairs (`East Wing Stairway 2`)**<br>B) **Accessible (`Center 3F Bridge`)** | Confirm level horizontal passage from Center 3F into East Wing 3F. |
| **WT-LUX-01** | Luxembourg Hall (`LUX`) | `LUXEMBOURG HALL` | `KIOSK-LUX` (`South 9.650m Entrance`) | A) `HALL AREA`<br>B) `STAGE AREA` | A) **Accessible** (Main floor)<br>B) **Standard (Front Stage Steps)** / Accessible Blocked | Verify main floor is step-free (`HALL AREA`); verify `STAGE AREA` requires front steps & accessible mode cleanly reports blocked (`NO_VERIFIED_ACCESSIBLE_ROUTE`). |
| **WT-OUT-01** | Courtyard & Landmarks (`CLINIC`, `PARK`) | `Campus Overview` + QR Mobile Handoff | `KIOSK-ADMIN` -> `CLINIC` -> `MONARCHS PARK` | `CLINIC` & `MONARCHS PARK` | **Multi-Destination + Mobile QR Session (`/nav/{token}`)** | Verify outdoor courtyard paths are clear/step-free (ignoring `NOT TO SCALE` pixel proportions), test phone browser refresh, `"Yes, I'm here"`, `"Back"`, and `"I'm not sure / Need help"` relocation. |

---

## 2. Walk-Test Field Recording Form (Blank — Complete On-Site)

> **Instructions:** Duplicate one row per `Route ID` walked during on-site validation. Leave blank or mark `N/A` if not walked. Never estimate or backfill results from memory.

| Route ID | Date & Time | Tester Name / Role | Interface Used (`Kiosk` / `Mobile Web` / `Route Tester`) | Route Mode Tested (`Std` / `Acc` / `Both`) | Steps Match Real Corridors & Landmarks? (`Yes` / `No`) | Doors / Stairs / Elevator / Ramp Open & Accurate? (`Yes` / `No`) | Actual Physical Walk Match Result (`Match` / `Mismatch` / `Blocked as Expected`) | Observed Discrepancies / Draft Fixes Needed (Node / Edge ID / Photo Ref) |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| `WT-ADM-01` | | | | | | | | |
| `WT-ADM-02` | | | | | | | | |
| `WT-ADM-03` | | | | | | | | |
| `WT-ADM-04` | | | | | | | | |
| `WT-ADM-05` | | | | | | | | |
| `WT-COL-00` | | | | | | | | |
| `WT-COL-01` | | | | | | | | |
| `WT-COL-02` | | | | | | | | |
| `WT-COL-03` | | | | | | | | |
| `WT-COL-04` | | | | | | | | |
| `WT-COL-05` | | | | | | | | |
| `WT-WST-01` | | | | | | | | |
| `WT-WST-02` | | | | | | | | |
| `WT-WST-03` | | | | | | | | |
| `WT-WST-04` | | | | | | | | |
| `WT-WST-05` | | | | | | | | |
| `WT-WST-06` | | | | | | | | |
| `WT-CNT-01` | | | | | | | | |
| `WT-CNT-02` | | | | | | | | |
| `WT-CNT-03` | | | | | | | | |
| `WT-CNT-04` | | | | | | | | |
| `WT-CNT-05` | | | | | | | | |
| `WT-EST-01` | | | | | | | | |
| `WT-EST-02` | | | | | | | | |
| `WT-EST-03` | | | | | | | | |
| `WT-LUX-01` | | | | | | | | |
| `WT-OUT-01` | | | | | | | | |
