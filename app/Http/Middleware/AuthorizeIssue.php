<?php

namespace App\Http\Middleware;

use App\Models\Issue;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

class AuthorizeIssue
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Issue $issue */
        $issue = $request->route('issue');
        abort_unless($issue->is_published, 404);
        abort_if($issue->password === null, 403);

        $cookieName = 'issue_access_'.$issue->id;
        $cookie = $request->cookie($cookieName);
        $access = is_string($cookie)
            ? json_decode($cookie, true)
            : $request->session()->get('issue_access.'.$issue->id);

        if (! is_array($access)
            || ($access['expires_at'] ?? 0) <= now()->getTimestamp()
            || ! hash_equals(hash('sha256', $issue->password), $access['password_hash'] ?? '')) {
            $request->session()->forget('issue_access.'.$issue->id);
            $response = redirect()->route('issues.login', $issue->slug)
                ->withCookie(Cookie::forget($cookieName));
        } else {
            $response = $next($request);
        }

        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
