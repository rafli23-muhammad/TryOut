<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * A list of exception types with their corresponding custom log levels.
     *
     * @var array<class-string<\Throwable>, \Psr\Log\LogLevel::*>
     */
    protected $levels = [
        //
    ];

    /**
     * A list of the exception types that are not reported.
     *
     * @var array<int, class-string<\Throwable>>
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            //
        });

        $this->renderable(function (HttpException $e, $request) {
            if ($e->getStatusCode() !== 419) {
                return null;
            }

            if ($request->expectsJson()) {
                return response()->json([
                    'error' => 'Sesi halaman kedaluwarsa. Muat ulang halaman dan coba lagi.',
                ], 419);
            }

            // Redirect cleanly with fresh CSRF token instead of dead white 419 page
            $target = $request->headers->get('referer') ?: url('/');
            if (str_contains($request->path(), 'admin')) {
                $target = session('admin_id') ? ($request->headers->get('referer') ?: url('/admin/dashboard')) : url('/admin/login');
            }

            return redirect($target)->with(
                'error',
                'Halaman telah diperbarui karena sesi kedaluwarsa atau server baru di-update. Silakan kirim ulang formulir Anda.'
            );
        });
    }
}
