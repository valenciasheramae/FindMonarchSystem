# FindMonarchs — Comparative Evaluation Plan (vs. Asking for Directions)

> **Status:** **`NOT RUN`** (Evaluation protocol and blank instruments prepared for FR-12; **zero fabricated scores, timings, or participant counts**.)

---

## 1. Objective & Hypothesis

Evaluate whether **FindMonarchs** (Interactive Kiosk + Mobile Browser Guided Navigation) improves **time-to-directions**, **destination arrival accuracy**, **staff interruption reduction**, and **perceived usability** compared with SISC's existing baseline method (**word-of-mouth directions** from security guards, faculty, or static signage).

---

## 2. Participant Sampling & Experimental Design

- **Target Sample:** `15 to 30` consenting campus participants stratified across:
  - Newly enrolled / first-year students & campus visitors/parents (unfamiliar with interior layouts)
  - Existing students / faculty / staff unfamiliar with secondary wings
- **Privacy Guarantee:** Assign anonymous participant codes (`P-01`, `P-02`, ...) on paper/offline sheets only; **no personal names, student IDs, or tracking coordinates** are recorded in the system (and run test sessions with staff `?is_test=1` or purge before metrics export if mixing with kiosk logs).
- **Study Design:** Counterbalanced repeated-measures across two equivalent destination sets:
  - **Method A (Baseline — Word-of-Mouth / Signage):** Participant starts near a campus entrance and asks the nearest guard/staff member (or reads building signs) to locate the assigned target room.
  - **Method B (Treatment — FindMonarchs):** Participant uses a FindMonarchs kiosk (`/?kiosk` or `/kiosk/{code}`) to search the target, inspects the highlighted route, scans the QR handoff code onto a phone browser (`/nav/{token}`), and completes the guided walk via `"Yes, I'm here"` confirmations.

---

## 3. Standardized Evaluation Tasks

| Task Code | Scenario Type | Start Point | Assigned Target(s) | Primary Capabilities Tested |
| :--- | :--- | :--- | :--- | :--- |
| **EVAL-T1** | Single-Building Multi-Floor + Alias Search | Admin Building Entrance (`KIOSK-ADMIN`) | **Basic Ed Library** (search `"High School Library"` alias -> `Admin 3F`) | Alias matching (`FR-02`), Stair floor transition (`FR-04`) |
| **EVAL-T2** | Cross-Building Duplicate Room Disambiguation | West Wing Entrance (`KIOSK-WEST`) | **College Building Room 501** *(vs Admin Room 501)* | Search disambiguation (`FR-02`), Courtyard walkway (`FR-03`), `Main Elevator` (`FR-04`) |
| **EVAL-T3** | Strict Accessible Cross-Building Navigation | West Wing Entrance (`KIOSK-WEST`) | **East Wing Room 204** (`Route Mode: Accessible`) | `West Elevator 2F -> Center Bridge -> Center 2F RAMP DOWN -> East 2F` (`FR-05`), zero stairs |
| **EVAL-T4** | Multi-Destination + Guided Relocation Recovery | Admin Building Entrance (`KIOSK-ADMIN`) | Stop 1: **Clinic** -> Stop 2: **College Building OSAD** | Multi-stop sequence (`FR-06`), 8h refresh-safe QR (`FR-07`), `"Need help / Relocate"` recovery (`FR-08`) |

---

## 4. Quantitative Timing & Accuracy Log Sheet (Blank)

| Participant Code (`P-##`) | Method Order (`A->B` / `B->A`) | Task (`T1–T4`) | Method (`Baseline` / `FindMonarchs`) | Time to Obtain Directions (`sec`) | Total Time to Reach Doorway (`sec`) | Wrong Turns / Re-asks Count | Task Completed Independently? (`Y/N`) | Mobile Refresh Survived? (`Y/N/NA`) | Notes |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| `P-__` | | | | | | | | | |
| `P-__` | | | | | | | | | |

---

## 5. System Usability Scale (SUS) Questionnaire (Brooke, 1996)

Administered immediately after Condition B (**FindMonarchs**). Scale: **`1` = Strongly Disagree** to **`5` = Strongly Agree**.

| # | Standard SUS Statement | `1` | `2` | `3` | `4` | `5` |
| :---: | :--- | :---: | :---: | :---: | :---: | :---: |
| **1** | I think that I would like to use FindMonarchs frequently when visiting unfamiliar SISC areas. | `[ ]` | `[ ]` | `[ ]` | `[ ]` | `[ ]` |
| **2** | I found FindMonarchs unnecessarily complex. | `[ ]` | `[ ]` | `[ ]` | `[ ]` | `[ ]` |
| **3** | I thought FindMonarchs was easy to use. | `[ ]` | `[ ]` | `[ ]` | `[ ]` | `[ ]` |
| **4** | I think that I would need the support of a technical person to be able to use FindMonarchs. | `[ ]` | `[ ]` | `[ ]` | `[ ]` | `[ ]` |
| **5** | I found the various functions in FindMonarchs (search, step guide, QR handoff) were well integrated. | `[ ]` | `[ ]` | `[ ]` | `[ ]` | `[ ]` |
| **6** | I thought there was too much inconsistency in FindMonarchs. | `[ ]` | `[ ]` | `[ ]` | `[ ]` | `[ ]` |
| **7** | I would imagine that most people would learn to use FindMonarchs very quickly. | `[ ]` | `[ ]` | `[ ]` | `[ ]` | `[ ]` |
| **8** | I found FindMonarchs very cumbersome to use. | `[ ]` | `[ ]` | `[ ]` | `[ ]` | `[ ]` |
| **9** | I felt very confident navigating with FindMonarchs. | `[ ]` | `[ ]` | `[ ]` | `[ ]` | `[ ]` |
| **10** | I needed to learn a lot of things before I could get going with FindMonarchs. | `[ ]` | `[ ]` | `[ ]` | `[ ]` | `[ ]` |

### SUS Scoring Formula (Compute Only From Collected Data)
- Odd items (`1, 3, 5, 7, 9`): contribution = `score - 1`.
- Even items (`2, 4, 6, 8, 10`): contribution = `5 - score`.
- `Participant SUS Score = (sum of contributions) × 2.5` (range `0–100`).
- Report **Mean, Standard Deviation, Median, and Min–Max** across collected questionnaires only.

---

## 6. Accessibility Inspection Checklist (Digital + Physical Field Check)

| Check Item | Verification Criteria | Result (`Pass` / `Fail` / `Not Run`) | Notes |
| :--- | :--- | :---: | :--- |
| **No-Stairs Accessible Mode (`FR-05`)** | Switching `"Wheelchair Accessible"` mode ON never returns `stairs` edges and never silently falls back to stairs when blocked (`NO_VERIFIED_ACCESSIBLE_ROUTE`). | **`PASS` (Automated)** / **`NOT RUN` (Field)** | Physical check needed for East Wing GF entrance & Center 2F RAMP DOWN (`WT-EST-01`, `WT-EST-02`). |
| **Non-Metric Honesty Label (`NOT TO SCALE`)** | Campus overview displays `SCHEMATIC — NOT TO SCALE` and routes display `ESTIMATED` distances (no false meter precision claims). | **`PASS` (Automated)** / **`NOT RUN` (Visual Device)** | Verify readability on portrait/landscape kiosk display & phone viewport. |
| **Touch Target & Mobile Step Clarity (`FR-01` / `FR-08`)** | Kiosk quick tiles and mobile `"Yes, I'm here"`, `"Back"`, and `"I'm not sure / Need help"` buttons meet large touch sizing (`min-h-12`) with clear status badges beyond color alone. | **`NOT RUN`** | Inspect in live touchscreen browser & smartphone screen. |
| **Browser Refresh / Wake Persistence (`FR-07`)** | Locking phone screen and reloading `/nav/{token}` keeps `current_step_index` without extending the 8h limit. | **`PASS` (API Test)** / **`NOT RUN` (Mobile Browser)** | Verify on Android Chrome & iOS Safari during walk-test. |
