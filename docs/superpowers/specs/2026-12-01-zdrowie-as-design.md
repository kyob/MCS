# Zdrowie AS — cienki agregat

Data: 2026-12-01. Status: zaakceptowane (podejście A).

## Cel

Jeden widok `/dashboard/zdrowie-as`, który składa istniejące sygnały higieny AS w statusy `ok` / `uwaga` / `krytyczne` / `brak_danych`. Bez nowych feedów, bez historii, bez crona, bez triage spraw.

Tylko sygnały z dokładnym IP lub prefiksem AS. **Speedtest poza wskaźnikiem** (anonimizacja Ookla do /24·/48). **Spoofer:** wyłącznie `routedspoof=received` — `rewritten` / `blocked` nie są problemem BCP38.

Główny `/` nadal liczy tylko KPI z `mcs_incydenty`. Higiena AS nie miesza się z kolejką abuse.

## Architektura

- Biblioteka `App\Libraries\ZdrowieAs` — `ocen()` zwraca `agregat` + listę `osie`.
- `Dashboard::zdrowieAs` tylko woła bibliotekę i przekazuje do widoku.
- Live odczyt `mcs_*_stan` (id=1) oraz lekkie adaptery Spoofer / Speedtest.
- Brak migracji, brak `spark`, brak zapisu.

### Kontrakt osi

```text
id, etykieta, status, problemy, wynik_at, link, msg
status ∈ ok | uwaga | krytyczne | brak_danych | wylaczone
```

Agregat: `{krytyczne, uwaga, ok, brak_danych}` — bez osi `wylaczone`.

## Osie i progi v1 (stałe w kodzie)

| id | Licznik | ok | uwaga | krytyczne | link |
|---|---|---|---|---|---|
| rpki | `mcs_rpki_stan.problemy` | 0 | 1–2 | ≥3 | `/dashboard/rpki` |
| ripe_audit | problemy z `mcs_ripe_audit_obiekty` o wadze ≥medium (bez `pusty descr`) | 0 | 1 | ≥2 | `/dashboard/ripe-audit` |
| ptr_check | `mcs_ptr_stan.problemy` | 0 | 1–50 | ≥51 | `/dashboard/ptr` |
| siec_skan | `mcs_siec_skan_stan.wykrycia` | 0 | 1–10 | ≥11 | `/dashboard/siec-skan` |
| genieacs_cve | `mcs_genieacs_cve_stan.trafienia` | 0 | 1–20 | ≥21 | `/dashboard/genieacs` |
| ioda | `mcs_ioda_stan.aktywne_alerty` | 0 | 1 | ≥2 | `/dashboard/ioda` |
| spamhaus | `mcs_spamhaus_stan.aktywne_trafienia` | 0 | — | ≥1 | `/dashboard/spamhaus` |
| threatfox | `mcs_threatfox_stan.aktywne_trafienia` | 0 | 1–2 | ≥3 | `/dashboard/threatfox` |
| spoofer | wiersze `routedspoof=received` only | 0 | 1 | ≥2 | `/dashboard/incydenty?zrodlo=spoofer` |

Świeżość: `wynik_at` (lub odpowiednik) starsze niż 48 h przy `problemy=0` → `brak_danych`, nie `ok`. Stała jak `ZdrowieWtyczek::STALE_GODZIN`.

## Widoczność

- Wtyczka `import_wstrzymany` → oś `wylaczone` (nie liczy się do agregatu); można pominąć w UI.
- GenieACS / Speedtest: dodatkowo `WidocznoscWtyczek::menu()` — brak konfiguracji → pominięcie osi.
- Błąd odczytu jednej osi → ta oś `brak_danych` + `msg`; reszta się liczy.

## UI

- Menu Przegląd: „Zdrowie AS” zaraz po „Przegląd”.
- Widok Bootstrap: badge agregatu + siatka kart osi (status, liczba problemów, data, link).
- Route zawsze dostępna dla zalogowanych (filtr sesji jak reszta dashboardu).

## Poza zakresem

Historia / snapshot, cron, mail, score 0–100, strojenie progów w `OpcjeMcs`, triage, IPv6 w skanerach, nowe źródła.
