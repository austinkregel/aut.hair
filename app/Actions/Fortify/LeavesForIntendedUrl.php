<?php

namespace App\Actions\Fortify;

use Inertia\Inertia;

/**
 * Finishes an Inertia sign-in by loading the intended page as a full page.
 *
 * The sign-in forms post through Inertia, which follows a redirect inside its own
 * background request. That only works when the target is another Inertia page. A
 * forward-auth app on another domain is refused by the browser's CORS check, and the
 * OAuth consent and ChromeOS setup pages open in Inertia's error frame instead of
 * the window. Inertia::location() makes the browser leave for the page itself.
 */
trait LeavesForIntendedUrl
{
    public function toResponse($request)
    {
        if ($request->inertia() && $request->session()->has('url.intended')) {
            return Inertia::location($request->session()->pull('url.intended'));
        }

        return parent::toResponse($request);
    }
}
