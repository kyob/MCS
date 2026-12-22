<?php

namespace McsPluginy\ptr_check;

/**
 * Resolver DNS nie odpowiedział dla zapytania PTR (timeout, SERVFAIL, REFUSED,
 * błąd gniazda). Odróżnia „brak rekordu PTR” (poprawna odpowiedź DNS) od sytuacji,
 * w której nie ma wiarygodnej odpowiedzi — wtedy nie wolno zgłaszać incydentu
 * „brak_ptr” ani zmieniać zapisanego stanu IP.
 */
final class BladDns extends \RuntimeException
{
}
