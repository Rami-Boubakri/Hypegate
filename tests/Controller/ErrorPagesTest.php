<?php

namespace App\Tests\Controller;

use App\Form\ResetPasswordFormType;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;

/**
 * Themed error pages must render for anonymous visitors, use the site layout
 * and keep the CSP nonce, and the flash map must style every error type as danger.
 */
class ErrorPagesTest extends WebTestCase
{
    public function testUnknownUrlRendersThemedNotFoundPageForAnonymous(): void
    {
        // debug: false so Symfony renders our Twig error pages, not the developer exception page.
        $client = static::createClient(['debug' => false]);
        $crawler = $client->request('GET', '/this-page-does-not-exist');

        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('h1', 'This page left the venue.');
        self::assertSelectorExists('.navbar.hg-navbar');
        self::assertSelectorExists('a[href="/"]');
        self::assertCount(0, $crawler->filter('[style]'));
    }

    public function testErrorPageKeepsCspNonce(): void
    {
        $client = static::createClient(['debug' => false]);
        $client->request('GET', '/this-page-does-not-exist');

        $csp = (string) $client->getResponse()->headers->get('Content-Security-Policy');
        self::assertMatchesRegularExpression("/script-src 'self' 'nonce-([0-9a-f]{32})'/", $csp);
        preg_match("/'nonce-([0-9a-f]{32})'/", $csp, $m);
        self::assertStringContainsString('nonce="'.$m[1].'"', (string) $client->getResponse()->getContent());
    }

    public function testInvalidResetTokenShowsDangerFlashOnRequestPage(): void
    {
        $client = static::createClient();
        $client->followRedirects();
        $crawler = $client->request('GET', '/reset-password/reset/not-a-real-token');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Reset your password');
        self::assertCount(1, $crawler->filter('.flash-reset_password_error.alert-danger'));
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function errorTemplates(): iterable
    {
        yield '403' => ['@Twig/Exception/error403.html.twig', 403, 'This area is backstage.'];
        yield '500' => ['@Twig/Exception/error500.html.twig', 500, 'We hit a wrong note.'];
        yield 'generic' => ['@Twig/Exception/error.html.twig', 429, 'Something is not right.'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('errorTemplates')]
    public function testErrorTemplateRendersForAnonymousWithoutExtraData(string $template, int $statusCode, string $heading): void
    {
        static::bootKernel();
        $container = static::getContainer();

        $request = Request::create('/');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $request->attributes->set('csp_nonce', str_repeat('a', 32));
        $container->get(RequestStack::class)->push($request);

        $html = $container->get(Environment::class)->render($template, [
            'status_code' => $statusCode,
            'status_text' => 'Error',
        ]);

        self::assertStringContainsString($heading, $html);
        self::assertStringContainsString('Back to home', $html);
        self::assertStringNotContainsString(' style="', $html);
    }

    public function testCheckEmailPageRendersWithHgAuthLayoutForAnonymous(): void
    {
        $client = static::createClient();
        $client->request('GET', '/reset-password/check-email');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.hg-auth .hg-auth-aside');
        self::assertSelectorTextContains('h1', 'Check your inbox');
    }

    public function testResetFormUsesPasswordVisibilityToggle(): void
    {
        static::bootKernel();
        $container = static::getContainer();

        $request = Request::create('/reset-password/reset');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $request->attributes->set('csp_nonce', str_repeat('b', 32));
        $container->get(RequestStack::class)->push($request);

        $form = $container->get(FormFactoryInterface::class)->create(ResetPasswordFormType::class);
        $html = $container->get(Environment::class)->render('reset_password/reset.html.twig', ['resetForm' => $form->createView()]);

        self::assertStringContainsString('data-controller="password-visibility"', $html);
        self::assertStringContainsString('data-action="password-visibility#toggle"', $html);
        self::assertStringContainsString('hg-auth', $html);
        self::assertStringContainsString('name="reset_password_form[plainPassword][first]"', $html);
    }
}