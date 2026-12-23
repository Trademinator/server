<?php

namespace App\Http\Middleware;

use App\Domain\Operations\ActionContext;
use App\Domain\Operations\PlatformMetrics;
use App\Domain\Operations\PlatformNode;
use App\Domain\Operations\PlatformRelease;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ObserveRequest
{
    public function __construct(private ActionContext $context) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $node = app(PlatformNode::class);
        $api = $request->is('api', 'api/*');
        $health = $request->is('up');
        $webHost = parse_url(config('app.url'), PHP_URL_HOST);
        $apiHost = config('platform.api_host');
        if ((! $health && ! $node->has($api ? 'api' : 'web')) ||
            ($node->distributed() && $request->getHost() !== $webHost && (! $apiHost || $request->getHost() !== $apiHost || (! $api && ! $health)))) {
            return response()->json(['message' => 'Not found'], 404);
        }
        $start = hrtime(true);
        if ($node->distributed()) {
            try {
                $release = app(PlatformRelease::class);
                if ($health) {
                    $release->ready();
                } else {
                    $release->guard();
                }
            } catch (Throwable) {
                return response()->json(['message' => 'Service unavailable'], 503, ['Cache-Control' => 'no-store', 'Retry-After' => '30']);
            }
        }
        $request->attributes->set('trademinator_trace', $this->context->begin());

        $response = $next($request);
        if (! $health && $node->distributed()) {
            app(PlatformMetrics::class)->record($api ? 'api' : 'web', (hrtime(true) - $start) / 1e6);
        }

        return $response;
    }
}
