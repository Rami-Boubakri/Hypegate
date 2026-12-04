<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class SecurityHeadersSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['createCspNonce', 128],
            KernelEvents::RESPONSE => 'addSecurityHeaders',
        ];
    }

    public function createCspNonce(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $event->getRequest()->attributes->set('csp_nonce', bin2hex(random_bytes(16)));

            return;
        }

        // Error pages are rendered in a sub-request whose attributes are replaced,
        // so reuse the main request nonce: it is the one sent in the CSP header.
        $nonce = $this->requestStack->getMainRequest()?->attributes->get('csp_nonce');
        if (is_string($nonce)) {
            $event->getRequest()->attributes->set('csp_nonce', $nonce);
        }
    }

    public function addSecurityHeaders(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $nonce = $request->attributes->get('csp_nonce');
        $scriptSource = "script-src 'self'";
        $styleSource = "style-src 'self'";

        if (is_string($nonce)) {
            $scriptSource .= " 'nonce-{$nonce}'";
            $styleSource .= " 'nonce-{$nonce}'";
        }

        $headers = $event->getResponse()->headers;
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        $headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'self'",
            $scriptSource,
            $styleSource,
            "img-src 'self' data:",
            "object-src 'none'",
            "base-uri 'self'",
            "frame-ancestors 'none'",
            "form-action 'self'",
        ]));
    }
}