<?php

namespace App\Tests\Service;

use App\Service\TicketQrGenerator;
use PHPUnit\Framework\TestCase;

class TicketQrGeneratorTest extends TestCase
{
    private TicketQrGenerator $generator;

    protected function setUp(): void
    {
        $this->generator = new TicketQrGenerator();
    }

    public function testGeneratesValidSvgDataUri(): void
    {
        $ticketCode = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
        $dataUri = $this->generator->generateDataUri($ticketCode);

        $this->assertStringStartsWith('data:image/svg+xml;base64,', $dataUri);

        $encoded = substr($dataUri, strlen('data:image/svg+xml;base64,'));
        $svg = base64_decode($encoded, true);
        $this->assertIsString($svg);

        $xml = @simplexml_load_string($svg);
        $this->assertInstanceOf(\SimpleXMLElement::class, $xml);
        $this->assertSame('svg', $xml->getName());
        $this->assertSame('220px', (string) $xml['width']);
        $this->assertSame('220px', (string) $xml['height']);
        $this->assertNotEmpty((string) $xml->path['d']);
        $this->assertStringNotContainsString($ticketCode, $svg);
    }

    public function testOutputIsDeterministicAndDistinctPerTicketCode(): void
    {
        $first = $this->generator->generateDataUri('11111111111111111111111111111111');
        $firstAgain = $this->generator->generateDataUri('11111111111111111111111111111111');
        $second = $this->generator->generateDataUri('22222222222222222222222222222222');

        $this->assertSame($first, $firstAgain);
        $this->assertNotSame($first, $second);
    }

    public function testRejectsEmptyTicketCode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->generator->generateDataUri('   ');
    }
}