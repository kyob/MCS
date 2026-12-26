<?php

// Atrapa DNS dla testów, tylko 127.0.0.1 na losowym porcie (wypisywanym na stdout).
// Argument: '' (normalnie) | martwy (milczy) | bez-forward (odpowiada tylko na PTR klientów).
$tryb = $argv[1] ?? '';
$s    = stream_socket_server('udp://127.0.0.1:0', $errno, $err, STREAM_SERVER_BIND);
echo substr(strrchr(stream_socket_get_name($s, false), ':'), 1), "\n";

$nazwa = static function (string $n): string {
    $out = '';
    foreach (explode('.', $n) as $e) {
        $out .= chr(strlen($e)) . $e;
    }

    return $out . "\0";
};
$rr  = static fn (string $owner, int $typ, string $dane): string => $nazwa($owner) . pack('nnNn', $typ, 1, 60, strlen($dane)) . $dane;
$ptr = static fn (string $q, string $cel): array => [0, [$rr($q, 12, $nazwa($cel))]];
$a   = static fn (string $q, string $ip): array => [0, [$rr($q, 1, inet_pton($ip))]];

// [rcode, rekordy] albo null = brak odpowiedzi
$odpowiedz = static function (string $q, int $typ) use ($tryb, $nazwa, $rr, $ptr, $a): ?array {
    if ($tryb === 'martwy') {
        return null;
    }
    if ($q === '1.0.0.127.in-addr.arpa') {
        return $tryb === 'bez-forward' ? null : $ptr($q, 'localhost');
    }
    if (str_ends_with($q, '.ip6.arpa')) {
        return $ptr($q, 'v6.test.invalid');
    }
    if (str_ends_with($q, '.in-addr.arpa')) {
        [$d, $c, $b, $x] = explode('.', $q);
        $host = static fn (string $ost): string => "h-{$x}-{$b}-{$c}-{$ost}.test.invalid";
        if ($c === '9') {
            return null; // milcząca strefa
        }
        if ($c !== '100') {
            return $ptr($q, $host($d));
        }

        return match ($d) {
            '2'     => [3, []],
            '3'     => [2, []],
            '4'     => [0, [$rr($q, 12, $nazwa($host($d))), $rr($q, 12, $nazwa('drugi.test.invalid'))]],
            '5'     => [0, [$rr($q, 5, $nazwa('5.0-25.' . $q)), $rr('5.0-25.' . $q, 12, $nazwa($host($d)))]],
            '6'     => null,
            '7'     => $ptr($q, $host('99')),
            '8'     => $ptr($q, 'servfail.test.invalid'),
            '9'     => $ptr($q, 'cisza.test.invalid'),
            '10'    => $ptr($q, 'brak.test.invalid'),
            default => $ptr($q, $host($d)),
        };
    }
    if ($tryb === 'bez-forward' || $q === 'cisza.test.invalid') {
        return null;
    }
    if ($q === 'servfail.test.invalid') {
        return [2, []];
    }
    if ($typ === 1 && preg_match('/^h-(\d+)-(\d+)-(\d+)-(\d+)\.test\.invalid$/', $q, $m)) {
        return $a($q, "{$m[1]}.{$m[2]}.{$m[3]}.{$m[4]}");
    }

    return [3, []];
};

// Proces kończy się sam, gdy przez 30 s nie ma zapytań (test nie zostawia sierot).
while (true) {
    $czytaj = [$s];
    $puste  = null;
    if (! stream_select($czytaj, $puste, $puste, 30)) {
        break;
    }
    $buf     = (string) stream_socket_recvfrom($s, 512, 0, $od);
    $i       = 12;
    $etykiety = [];
    while (($dl = ord($buf[$i])) !== 0) {
        $etykiety[] = substr($buf, $i + 1, $dl);
        $i += $dl + 1;
    }
    $odp = $odpowiedz(strtolower(implode('.', $etykiety)), unpack('n', $buf, $i + 1)[1]);
    if ($odp !== null) {
        [$rcode, $rekordy] = $odp;
        stream_socket_sendto($s, substr($buf, 0, 2) . pack('nnnnn', 0x8180 | $rcode, 1, count($rekordy), 0, 0)
            . substr($buf, 12, $i + 5 - 12) . implode('', $rekordy), 0, $od);
    }
}
