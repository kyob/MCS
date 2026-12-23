# MCS: zasady dla Claude Code

Repo jest publiczne. Nie wpisuj tu adresów, haseł ani nazw hostów z produkcji.

## Wersje i wydania

- Numer wydania: `RRRR.MM.N` (np. `2026.12.1`), miesiąc bez zera na początku. `N` rośnie w miesiącu od 1.
- Źródłem wersji jest tag git. Nie ma pliku z numerem wersji. `app/Libraries/Wersja.php` czyta tag z `.git`, a wersję pokazują stopka panelu i pole `wersja` w `/api/health`.
- `2026.12.1+6ea2d3e` = commit nowszy niż to wydanie.
- Lista zmian powstaje w GitHub Releases z tytułów scalonych PR. Nie dopisuj zmian do `CHANGELOG.md`: opisuje tylko pierwsze wydanie.

### Każdy PR

- Tytuł PR to linia w liście zmian. Napisz go po polsku, dla administratora, bez nazw klas i numerów zadań.
- Nadaj jedną etykietę: `uwaga` (trzeba coś zrobić przed aktualizacją), `bezpieczenstwo`, `nowe`, `poprawka` albo `pomin` (ukrywa PR). PR bez etykiety trafia do sekcji „Zmiany”.
- `main` przyjmuje zmiany tylko przez PR z zielonym testem `PHP 8.4`.

### Nowe wydanie

1. Uruchom `scripts/wydanie.sh`. Pokazuje numer i listę zmian, nic nie tworzy. Wymaga zielonego CI na `main`.
2. Pokaż podgląd użytkownikowi i poczekaj na zgodę.
3. Uruchom `scripts/wydanie.sh --yes`. Tworzy tag i GitHub Release.
4. Wdrożenie na serwer to osobna zgoda. `git pull` pobiera też tag.
5. Sprawdź numer wersji w stopce panelu albo w `/api/health`.
