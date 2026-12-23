# Changelog

Nowe wydania i lista zmian: [GitHub Releases](https://github.com/kyob/MCS/releases). Ten plik opisuje tylko pierwsze wydanie.

## 2026.12.1

**Przed aktualizacją**
- Podnieś PHP do 8.4 lub nowszego.
- Wpisz `mcs.genieacs.uiUrl` w `.env`, jeśli chcesz mieć linki do panelu GenieACS.
- Usuń `logger.threshold` z `.env` albo ustaw co najmniej 6. Inaczej ślad audytowy nie trafi do logu.

**Migracja bazy:** tak (`php spark migrate`)

**Bezpieczeństwo**
- Log produkcji zawiera logowania i zmiany w panelu: kto, z jakiego IP, co.
- Zmiana adresu API pomiarów lub GenieACS wymaga ponownego podania tokenu lub hasła.
- Panel nie pokazuje pełnej wartości zapisanych kluczy.

**Nowe**
- Wtyczki: `blocklist_de`, `genieacs_cve`, `kev_epss`, `shadowserver_api`, `spamhaus`, `urlhaus`.
- Skaner DNSBL dla własnych prefiksów (`/dashboard/dnsbl`).
- GreyNoise na karcie IP.
- Pomiary klientów: czas reakcji, stabilność i pora dnia.
- Znaczek i filtr NEW dla adresów widzianych pierwszy raz.
- Eksport incydentów do CSV.
- `siec_skan`: zakres `AS` skanuje wszystkie własne prefiksy IPv4.
- Numer wersji w stopce panelu i w `/api/health`.

**Zmiany**
- Klucze GreyNoise, URLhaus i Shadowserver API można wpisać w panelu.
- Stary skan DNSBL działa raz na dobę.
- RIPEstat: dłuższy limit czasu (30 s).

**Usunięte**
- Wtyczki `abusix` i `qrator` (płatne API). Ich tabele zostają w bazie.
- Spamhaus DQS w DNSBL (płatny dla ISP).
- Widok `/dashboard/zdrowie-as`.
