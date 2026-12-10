<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Throwable;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class Handler extends ExceptionHandler
{
    /** Host that serves the Voyager admin panel (see Route::domain() in routes/web.php). */
    private const ADMIN_HOST = 'admin.ezestimater.com';

    /**
     * A list of the exception types that are not reported.
     *
     * @var array
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed for validation exceptions.
     *
     * @var array
     */
    protected $dontFlash = [
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     *
     * @return void
     */
    public function register()
    {
        $this->reportable(function (Throwable $e) {
            //
        });

        $this->renderable(function (ModelNotFoundException $exception, $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'data' => [],
                    'message' => 'Resource not found.',
                    'status' => false,
                ], 404);
            }
        });
    }

    protected function unauthenticated($request, AuthenticationException $ex){
        if( $request->is('api/*') ) { // for routes starting with `/api`
            return response()->json(['data' => [], 'message' => "Unauthorized", 'status' => false], 401);
        }

        // Admin panel host: there is no /login here (Auth::routes() only exists on the api host), the Voyager
        // login is /dashboard/login. A dead session must not send the browser to a 404.
        if ($request->getHost() === self::ADMIN_HOST) {
            // Dashboard AJAX calls (revenue / subscription / contractor charts) get a 401 instead of a redirect.
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
            return redirect(route('voyager.login'));
        }

        return redirect('/login'); // for normal routes
    }
}
