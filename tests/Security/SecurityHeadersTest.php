<?php

namespace App\Tests\Security;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SecurityHeadersTest extends WebTestCase
{
    public function testHomeResponseIncludesSecurityHeaders(): void
    {
        $client = static::createClient();
        $client->request('GET', '/');

        $response = $client->getResponse();
        $headers = $response->headers;

        self::assertResponseIsSuccessful();
        self::assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        self::assertSame('DENY', $headers->get('X-Frame-Options'));
        self::assertSame('strict-origin-when-cross-origin', $headers->get('Referrer-Policy'));
        self::assertSame('same-origin', $headers->get('Cross-Origin-Opener-Policy'));
        self::assertSame('camera=(), microphone=(), geolocation=()', $headers->get('Permissions-Policy'));
        self::assertFalse($headers->has('Strict-Transport-Security'));
        self::assertFalse($headers->has('Content-Security-Policy-Report-Only'));

        $csp = (string) $headers->get('Content-Security-Policy');
        self::assertStringContainsString("default-src 'self'", $csp);
        self::assertStringContainsString("object-src 'none'", $csp);
        self::assertStringContainsString("base-uri 'self'", $csp);
        self::assertStringContainsString("frame-ancestors 'none'", $csp);
        self::assertStringContainsString("form-action 'self'", $csp);
        self::assertMatchesRegularExpression("/script-src 'self' 'nonce-[0-9a-f]{32}'/", $csp);
        self::assertMatchesRegularExpression("/style-src 'self' 'nonce-[0-9a-f]{32}'/", $csp);
    }

    public function testCspNonceRotatesAcrossRequests(): void
    {
        $client = static::createClient();

        $client->request('GET', '/');
        $firstCsp = (string) $client->getResponse()->headers->get('Content-Security-Policy');

        $client->request('GET', '/');
        $secondCsp = (string) $client->getResponse()->headers->get('Content-Security-Policy');

        preg_match("/'nonce-([0-9a-f]{32})'/", $firstCsp, $firstMatch);
        preg_match("/'nonce-([0-9a-f]{32})'/", $secondCsp, $secondMatch);

        self::assertNotEmpty($firstMatch[1] ?? '');
        self::assertNotEmpty($secondMatch[1] ?? '');
        self::assertNotSame($firstMatch[1], $secondMatch[1]);
    }

    public function testHstsHeaderIsSentOverHttpsOnly(): void
    {
        $client = static::createClient();
        $client->request('GET', 'https://localhost/');

        self::assertSame(
            'max-age=31536000; includeSubDomains',
            $client->getResponse()->headers->get('Strict-Transport-Security')
        );
    }
}