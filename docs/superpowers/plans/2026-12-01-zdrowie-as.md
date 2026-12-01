# Zdrowie AS Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Live view `/dashboard/zdrowie-as` aggregating existing AS hygiene stan counters into ok/uwaga/krytyczne.

**Architecture:** Pure library `ZdrowieAs::ocen()` reads `mcs_*_stan` (+ Spoofer/Speedtest adapters); thin `Dashboard::zdrowieAs` + Bootstrap view; no migrations/cron.

**Tech Stack:** PHP 8.2, CodeIgniter 4, PostgreSQL, PHPUnit, Bootstrap 5.3 (existing MCS shell).

## Global Constraints

- No new DB tables or spark commands.
- Thresholds hardcoded in `ZdrowieAs` (YAGNI for OpcjeMcs).
- Stale after 48 h → `brak_danych` when problems=0.
- One axis failure must not break the page.
- Polish UI copy; Bootstrap cards matching existing dashboards.
- Spec: `docs/superpowers/specs/2026-12-01-zdrowie-as-design.md`.

---

## File map

| File | Role |
|---|---|
| `app/Libraries/ZdrowieAs.php` | Aggregation + thresholds |
| `app/Controllers/Dashboard.php` | `zdrowieAs()` + title in `daneWidoku` |
| `app/Config/Routes.php` | `dashboard/zdrowie-as` |
| `app/Views/dashboard/zdrowie_as.php` | UI |
| `app/Views/layouts/mcs.php` | Nav item + `navDashboard` |
| `tests/unit/ZdrowieAsTest.php` | Mapping / stale / isolation |
| `tests/unit/ZdrowieAsViewTest.php` | View smoke |
| `tests/unit/LayoutNavTest.php` | Menu link |
| `README.md` | One-line mention under Co robi |

---

### Task 1: Library + unit tests (TDD)

- [x] Write failing `ZdrowieAsTest` for thresholds, stale, wylaczone, agregat, isolation.
- [x] Implement `App\Libraries\ZdrowieAs` with injectable readers for tests.
- [x] Run `vendor/bin/phpunit --filter ZdrowieAsTest` — green.

### Task 2: Route, controller, view, nav

- [x] Add route + `Dashboard::zdrowieAs` + title.
- [x] Create `dashboard/zdrowie_as.php`.
- [x] Add „Zdrowie AS” to Przegląd menu; include `zdrowie-as` in `$navDashboard`.
- [x] View + LayoutNav tests green.

### Task 3: Docs touch + full test run

- [x] README one-liner.
- [x] `vendor/bin/phpunit` — ZdrowieAs/LayoutNav green; 5 failures unrelated (BezpiecznyUrl/LMS .env, SNDS live HTTP, IMAP).
