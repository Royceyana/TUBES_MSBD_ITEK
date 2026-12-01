<?php

use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\RoleDatabaseConnection;
use App\Http\Middleware\SetDatabaseUser;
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
        $middleware->alias(['role' => EnsureRole::class]);
        // Koneksi database per peran; harus sebelum SetDatabaseUser.
        $middleware->appendToGroup('web', RoleDatabaseConnection::class);
        // Catat pelaku perubahan di sisi database (audit_logs) untuk setiap request web.
        $middleware->appendToGroup('web', SetDatabaseUser::class);
        // Pengguna yang belum login diarahkan ke halaman masuk.
        $middleware->redirectGuestsTo(fn () => route('login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
