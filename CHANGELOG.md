# Changelog

Format wzorowany na [Keep a Changelog](https://keepachangelog.com/).

## [Unreleased]

### Added
- Pomiary klientów (`sprawdz_pomiary`): czas reakcji (ping bez obciążenia, przy pobieraniu i wysyłaniu) oraz stabilność 30 s (przerwy, jitter) w tabeli pomiarów; sekcja „Pora dnia” (pomiary, % słabych, mediany i wzrost czasu reakcji wg godziny). Migracja dodaje kolumny `lat_idle_ms`, `lat_down_ms`, `lat_up_ms`, `jitter_ms`, `przerwy`, `proby`.
- Wtyczka `kev_epss`: katalog CVE z CISA KEV (aktywnie eksploatowane) i FIRST EPSS (prawdopodobieństwo eksploatacji w 30 dni). Oba źródła publiczne, bez klucza API, pobierane raz na dobę. Dane referencyjne — nie tworzą incydentów.
- Wtyczka `genieacs_cve`: inwentarz CPE klientów z GenieACS (TR-069 NBI) dopasowany do KEV/EPSS. Wykrywa podatne urządzenia klientów; incydent gdy external_ip CPE należy do naszego AS. Wymaga `mcs.genieacs.baseUrl/username/password`.
- Wtyczka `blocklist_de`: listy ataków z 48 h (ssh, mail, bruteforcelogin, bots, strongips), incydent tylko dla adresów z prefiksów AS.
- Wtyczka `urlhaus`: zrzut recent abuse.ch, incydent gdy host URL-a jest adresem IP z prefiksów AS.
- Enrichment GreyNoise Community na `/ip/{ip}` (poza badge, bez zapytań z crona).
- Klucz GreyNoise i URLhaus wpisuje się w panelu: Wtyczki → przycisk Klucz. Puste pole wraca do wartości z `.env`.
- Skaner DNSBL dla prefiksów AS: `php spark mcs:dnsbl-skan`, widok `/dashboard/dnsbl`, lokalny resolver, cache wyników.
- Wtyczka `spamhaus`: lokalne dopasowanie Spamhaus DROP, DROPv6 i ASN-DROP, widok `/dashboard/spamhaus`.
- Licencja MIT, SECURITY.md, opis projektu w README.
- Stary skan DNSBL (IP z LMS i AS) idzie raz na dobę (`mcs.dnsbl.skanLmsCoGodzin`), a nie przy każdym przebiegu crona.
- Znaczek NEW dla IP widzianego pierwszy raz w MCS (okno `mcs.nowe.dni`, domyślnie 7 dni): listy IP, kolejka dnia, incydenty, `/ip/{ip}`. Filtr „Tylko NEW” na problematycznych IP i w kolejce.
- Wtyczka `shadowserver_api`: raporty Shadowserver API v2 (`reports/query`, HMAC2) dla własnego ASN, raz na 12 h, widok `/dashboard/shadowserver-api`. API Key i API Secret wpisuje się w panelu (Wtyczki → Klucz) albo w `.env`.
- Eksport CSV incydentów z bieżącymi filtrami (`/dashboard/incydenty/eksport.csv`, max 1000 wierszy).
- `siec_skan`: opcja `mcs.siecSkan.cidry` przyjmuje słowo `AS` (wszystkie prefixy IPv4 własnego AS, maska /21–/32).

### Security
- Produkcja zapisuje w logu nieudane i udane logowania oraz ślad audytowy (kto, IP, co): zmiany kont, opcji, prefiksów AS, stanu wtyczek i ukrycie incydentu. Próg logu w produkcji to teraz `notice` (6). Sekrety nie trafiają do logu.
- Zmiana adresu API pomiarów albo GenieACS NBI w panelu wymaga ponownego podania tokenu lub hasła. Zapisany sekret nie trafi na nowy adres.
- Karta IP: trafienia Tor/VPN są wstawiane jako tekst, nie HTML.
- CI: akcje przypięte do SHA, token tylko do odczytu. Dependabot dla Composera i akcji.

### Changed
- Wymagane PHP 8.4 lub nowsze. PHP 8.2 traci wsparcie bezpieczeństwa 2026-12-31. Przed aktualizacją MCS podnieś PHP na serwerze.
- Adres panelu GenieACS dla linków do urządzeń jest teraz w `.env`: `mcs.genieacs.uiUrl`. Puste = numer urządzenia bez linku.
- Opis i metadane `composer.json` dla projektu MCS.
- Modal Klucz w panelu wtyczek nie pokazuje już pełnej wartości klucza. Puste pole = bez zmian, usunięcie przez checkbox.
- RIPEstat: domyślny timeout HTTP 30 s (opcja `mcs.ripestat.httpTimeout` w WWW), limit czasu POST enrichmentu na `/ip/{ip}` 180 s.

### Removed
- Eksperymentalny widok `/dashboard/zdrowie-as` (agregat higieny AS) — odrzucony; osobne dashboardy źródeł wystarczają.
- Wtyczka `abusix` (płatna subskrypcja). Tabele `mcs_abusix_*` zostają w bazie.
- Wtyczka `qrator` (API Qrator Radar płatne). Tabela `mcs_qrator_wiersze` zostaje w bazie.
- Opcja Spamhaus DQS w DNSBL (`mcs.dnsbl.spamhausDqsKey`, `mcs.dnsbl.listaSpamhaus`). Spamhaus zen/DQS jest płatny dla ISP. Darmowa wtyczka `spamhaus` (DROP) zostaje.
