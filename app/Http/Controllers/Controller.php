<?php

namespace App\Http\Controllers;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * A refusal in words, never an error page: back to the page (or to $to) with its message, which an "Are you
     * sure?" sheet shows in itself and the toaster shows otherwise; or {message} with $status to a request that asked
     * for JSON.
     *
     * After anything but a read the redirect is a 303, so the page follows it with a read. (A route binding's
     * ->missing() answers before Inertia's middleware, which would otherwise turn a 302 after DELETE into a 303; a
     * browser follows a 302 with the same DELETE.)
     */
    public static function refuse(Request $request, string $words, int $status = 409, ?string $to = null): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $words], $status);
        }
        $code = $request->isMethodSafe() ? 302 : 303;

        return ($to === null ? back($code) : redirect($to, $code))->with('error', $words);
    }

    /**
     * For a route's ->missing(): what the page was showing has gone since it loaded (deleted meanwhile, or by an
     * earlier press), said in words rather than as a "not found" page. $to is where to go when the page it came from
     * was that thing's own page.
     */
    public static function gone(string $words, ?string $to = null): Closure
    {
        return fn (Request $request) => self::refuse($request, $words, 404, $to);
    }
}
