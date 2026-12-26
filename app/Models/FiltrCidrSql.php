<?php

namespace App\Models;

use App\Libraries\Siec\CidrMatcher;

/**
 * Wspólny warunek SQL „adres należy do grup CIDR” (AND między grupami, OR w grupie).
 *
 * PostgreSQL: natywne inet/cidr; SQLite (tylko testy): UDF z logiką CidrMatcher.
 */
trait FiltrCidrSql
{
    /** Regex IPv4 — strażnik przed cast ::inet (PostgreSQL rzuca błąd na wartościach nie-IP). */
    private const REGEX_IPV4 = '^((25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])\.){3}(25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])$';

    /** Regex IPv6 (także forma skompresowana z jednym „::”). */
    private const REGEX_IPV6 = '^(([0-9a-fA-F]{1,4}:){7}[0-9a-fA-F]{1,4}|([0-9a-fA-F]{1,4}:){1,7}:|([0-9a-fA-F]{1,4}:){1,6}:[0-9a-fA-F]{1,4}|([0-9a-fA-F]{1,4}:){1,5}(:[0-9a-fA-F]{1,4}){1,2}|([0-9a-fA-F]{1,4}:){1,4}(:[0-9a-fA-F]{1,4}){1,3}|([0-9a-fA-F]{1,4}:){1,3}(:[0-9a-fA-F]{1,4}){1,4}|([0-9a-fA-F]{1,4}:){1,2}(:[0-9a-fA-F]{1,4}){1,5}|[0-9a-fA-F]{1,4}:((:[0-9a-fA-F]{1,4}){1,6})|:((:[0-9a-fA-F]{1,4}){1,7}|:))$';

    private bool $udfCidrZarejestrowany = false;

    /**
     * Warunek „kolumna IN (adresy z tabeli, które należą do grup CIDR)”.
     *
     * Regexy i cast ::inet liczą się raz na różny adres, nie na każdy wiersz.
     * MATERIALIZED nie pozwala planerowi zepchnąć filtra pod DISTINCT.
     *
     * @param list<list<string>> $grupy  niepuste grupy niepustych CIDR
     * @param string             $tabela tabela źródłowa adresów (bez prefiksu)
     * @param string             $gdzie  opcjonalny WHERE tabeli źródłowej; musi obejmować wiersze zapytania głównego
     */
    private function sqlAdresWGrupachCidr(string $kolumna, array $grupy, string $tabela, string $adres, string $gdzie = ''): string
    {
        $t     = $this->db->prefixTable($tabela);
        $where = $gdzie === '' ? '' : " WHERE {$gdzie}";

        return "{$kolumna} IN (WITH adresy AS MATERIALIZED (SELECT DISTINCT {$adres} AS adres FROM {$t}{$where})"
            . ' SELECT adres FROM adresy WHERE ' . $this->sqlWierszWGrupachCidr('adres', $grupy) . ')';
    }

    /**
     * Ten sam warunek liczony na każdym wierszu — dla zapytań z LIMIT, które czytają mało wierszy.
     *
     * @param list<list<string>> $grupy niepuste grupy niepustych CIDR
     */
    private function sqlWierszWGrupachCidr(string $kolumna, array $grupy): string
    {
        $postgre = $this->db->getPlatform() === 'Postgre';
        if (! $postgre) {
            $this->zarejestrujUdfCidr();
        }

        $warunki = [];
        foreach ($grupy as $cidry) {
            $esc = array_map(fn (string $cidr): string => (string) $this->db->escape($cidr), $cidry);
            // Każdy CIDR jako osobny element tablicy: błędny wpis kończy się błędem, jak przy pojedynczym cast.
            $warunki[] = $postgre
                ? "{$kolumna}::inet <<= ANY(ARRAY[" . implode('::cidr, ', $esc) . '::cidr])'
                : '(' . implode(' OR ', array_map(static fn (string $c): string => "mcs_ip_w_cidr({$kolumna}, {$c})", $esc)) . ')';
        }
        $warunek = implode(' AND ', $warunki);
        if (! $postgre) {
            return $warunek;
        }

        // Strażnik regex: cast ::inet na śmieciach kończy się błędem PG; CidrMatcher takie IP odrzucał.
        return "CASE WHEN {$kolumna} ~ '" . self::REGEX_IPV4 . "' OR {$kolumna} ~ '" . self::REGEX_IPV6 . "'"
            . " THEN {$warunek} ELSE FALSE END";
    }

    /**
     * SQLite (tylko testy jednostkowe) nie zna operatorów inet — rejestrujemy UDF z logiką CidrMatcher.
     */
    private function zarejestrujUdfCidr(): void
    {
        if ($this->udfCidrZarejestrowany || $this->db->getPlatform() !== 'SQLite3') {
            return;
        }
        $conn = $this->db->connID;
        if ($conn instanceof \SQLite3) {
            $matcher = new CidrMatcher();
            $conn->createFunction(
                'mcs_ip_w_cidr',
                static fn ($ip, $cidr): bool => is_string($ip) && is_string($cidr) && $matcher->ipWCidr($ip, $cidr),
                2,
            );
        }
        $this->udfCidrZarejestrowany = true;
    }

    /**
     * Grupy bez pustych wpisów; puste grupy są pomijane.
     *
     * @param array<mixed>|null $grupyCidr
     *
     * @return list<list<string>>
     */
    private function oczyscGrupyCidr(?array $grupyCidr): array
    {
        $grupy = [];
        foreach ($grupyCidr ?? [] as $grupa) {
            if (! is_array($grupa)) {
                continue;
            }
            $cidry = [];
            foreach ($grupa as $cidr) {
                if (is_string($cidr) && trim($cidr) !== '') {
                    $cidry[] = trim($cidr);
                }
            }
            if ($cidry !== []) {
                $grupy[] = $cidry;
            }
        }

        return $grupy;
    }
}
