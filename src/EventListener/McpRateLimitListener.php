<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Throttles the MCP endpoint before the firewall, so rejected tokens count too.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 9)]
final readonly class McpRateLimitListener
{
    public function __construct(
        #[Target('mcp_token')]
        private RateLimiterFactoryInterface $tokenLimiter,
        #[Target('mcp_ip')]
        private RateLimiterFactoryInterface $ipLimiter,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !str_starts_with($request->getPathInfo(), '/mcp')) {
            return;
        }

        $limits = [$this->ipLimiter->create($request->getClientIp())->consume()];
        if ('' !== $authorization = $request->headers->get('Authorization', '')) {
            // hashed so that no token ends up in the cache in plain text
            $limits[] = $this->tokenLimiter->create(hash('sha256', $authorization))->consume();
        }
        foreach ($limits as $limit) {
            if (!$limit->isAccepted()) {
                $event->setResponse(new JsonResponse(
                    ['error' => 'Too many requests.'],
                    JsonResponse::HTTP_TOO_MANY_REQUESTS,
                    ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())],
                ));

                return;
            }
        }
    }
}
