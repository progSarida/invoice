<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
        $middleware->trustProxies(at: '*', 
            headers: Request::HEADER_X_FORWARDED_FOR |
             Request::HEADER_X_FORWARDED_HOST |
             Request::HEADER_X_FORWARDED_PORT |
             Request::HEADER_X_FORWARDED_PROTO |
             Request::HEADER_X_FORWARDED_AWS_ELB);

        // utenti non autenticati al login SSO (app login) da qualunque pannello: senza questa riga il pannello aziende
        // cerca la rotta 'login', che non esiste, e va in errore 500 invece di rimandare al login [Ticket 236]
        $middleware->redirectGuestsTo(fn () => route('sso.login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
