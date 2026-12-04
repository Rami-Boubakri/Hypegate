<?php

namespace App\Tests\Controller\Admin;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The admin confirm modal is started by assets/admin.js. If that module (or
 * anything it imports) resolves to a data: URL in the import map, the strict
 * CSP (script-src 'self' + nonce) blocks it, the whole module never runs and
 * Disable / Enable / Cancel submit straight away without a modal.
 * The modal stylesheet must therefore come as a normal <link> tag.
 */
class AdminConfirmAssetsTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $connection = $em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $admin = (new User())
            ->setEmail('admin.assets@example.com')
            ->setFirstName('Demo')
            ->setLastName('Admin')
            ->setRoles(['ROLE_ADMIN'])
            ->setIsVerified(true)
            ->setPassword('not-used-in-this-test');
        $em->persist($admin);
        $em->flush();

        $this->client->loginUser($admin);
    }

    public function testAdminImportMapHasNoDataUrlModulesTheCspWouldBlock(): void
    {
        $crawler = $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();

        $importMap = $crawler->filter('script[type="importmap"]');
        self::assertCount(1, $importMap);

        $map = json_decode($importMap->text(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('admin', $map['imports']);

        // Only the admin entry and what it imports are loaded on admin pages.
        $adminGraph = array_filter(
            $map['imports'],
            static fn (string $key): bool => 'admin' === $key
                || '@hotwired/stimulus' === $key
                || str_starts_with($key, '/assets/controllers/confirm')
                || str_contains($key, 'confirm.css'),
            \ARRAY_FILTER_USE_KEY,
        );

        foreach ($adminGraph as $name => $url) {
            self::assertStringStartsNotWith('data:', $url, sprintf('"%s" is a data: URL module, which the CSP blocks.', $name));
        }
        self::assertArrayNotHasKey('/assets/styles/confirm.css', $map['imports']);
    }

    public function testConfirmModalStylesheetIsANormalLinkOnAdminPages(): void
    {
        $crawler = $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();

        $links = $crawler->filter('link[rel="stylesheet"]')->each(
            static fn ($link): string => (string) $link->attr('href'),
        );

        self::assertNotEmpty(array_filter($links, static fn (string $href): bool => str_contains($href, '/styles/confirm')));
        self::assertSelectorExists('script[type="module"]');
    }

    public function testAdminEntryDoesNotImportCss(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 3).'/assets/admin.js');

        self::assertDoesNotMatchRegularExpression('/^\s*import\s+[\'"][^\'"]+\.css[\'"]/m', $source);
        self::assertStringContainsString("application.register('confirm', ConfirmController)", $source);
    }
}
