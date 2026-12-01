<?php

namespace App\Service;

use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\SvgWriter;

final class TicketQrGenerator
{
    private const int SIZE = 200;
    private const int MARGIN = 10;

    /**
     * Generates a self-contained SVG data URI encoding only the opaque ticket code.
     * Keeping user and booking details out of the QR payload avoids leaking PII
     * to anyone who scans or views the ticket.
     */
    public function generateDataUri(string $ticketCode): string
    {
        $ticketCode = trim($ticketCode);
        if ($ticketCode === '') {
            throw new \InvalidArgumentException('Ticket code cannot be empty.');
        }

        $qrCode = new QrCode(
            data: $ticketCode,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: self::SIZE,
            margin: self::MARGIN,
            roundBlockSizeMode: RoundBlockSizeMode::Margin,
        );

        return (new SvgWriter())->write($qrCode)->getDataUri();
    }
}