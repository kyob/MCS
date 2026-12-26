<?php

namespace App\Controllers;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * BaseController provides a convenient place for loading components
 * and performing functions that are needed by all your controllers.
 *
 * Extend this class in any new controllers:
 * ```
 *     class Home extends BaseController
 * ```
 *
 * For security, be sure to declare any new methods as protected or private.
 */
abstract class BaseController extends Controller
{
    /**
     * Be sure to declare properties for any property fetch you initialized.
     * The creation of dynamic property is deprecated in PHP 8.2.
     */

    protected $session;

    /**
     * @return void
     */
    public function initController(RequestInterface $request, ResponseInterface $response, LoggerInterface $logger)
    {
        // Load here all helpers you want to be available in your controllers that extend BaseController.
        // Caution: Do not put the this below the parent::initController() call below.
        $this->helpers = ['form', 'url'];

        // Caution: Do not edit this line.
        parent::initController($request, $response, $logger);

        // Preload any models, libraries, etc, here.
        $this->session = service('session');
    }

    /**
     * Zapisuje sesję i zdejmuje blokadę jej pliku przed wolną pracą (SQL, sieć),
     * żeby inne karty tego samego użytkownika nie czekały. Dane sesji można dalej czytać.
     * Zapisy (set, remove, flashdata, redirect()->with()) po tym wywołaniu przepadają po cichu:
     * przed nimi trzeba wywołać otworzSesje().
     *
     * @param bool $strona false dla odpowiedzi innych niż HTML (CSV, JSON)
     */
    protected function zwolnijSesje(bool $strona = true): void
    {
        // Framework zapisuje _ci_previous_url (redirect()->back(), np. po błędzie CSRF)
        // dopiero po kontrolerze, czyli już po zamknięciu.
        if ($strona && $this->request->is('get') && ! $this->request->isAJAX()) {
            session()->set('_ci_previous_url', (string) current_url(true));
        }

        session()->close();
    }

    /**
     * Ponownie blokuje i wczytuje sesję po zwolnijSesje(), gdy trzeba zapisać komunikat.
     */
    protected function otworzSesje(): void
    {
        // session_start() zamiast Session::start(): to drugie postarzyłoby flashdata drugi raz.
        if (ENVIRONMENT !== 'testing' && session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }

    /**
     * API z tokenem: 429, gdy wyczerpany łączny limit force=1 (płatne API). Null = można iść dalej.
     */
    protected function odmowaLimituForceApi(): ?ResponseInterface
    {
        if ((new \App\Libraries\LimitForce())->pozwolApi()) {
            return null;
        }

        return $this->response
            ->setStatusCode(429)
            ->setHeader('Retry-After', (string) \App\Libraries\LimitForce::retryAfter(\App\Libraries\OpcjeMcs::int('mcs.force.limitApi')))
            ->setJSON([
                'ok'   => false,
                'blad' => 'Za dużo odświeżeń (force=1). Spróbuj później.',
                'tryb' => 'limit_force',
            ]);
    }
}
