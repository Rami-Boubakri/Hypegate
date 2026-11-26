<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ticket types for checkout:
 * - ticket_type.price goes from DECIMAL(10,2) in TND to INT in millimes
 *   (25.00 -> 25000), the same unit as event.price;
 * - reservation_item gets an optional ticket_type_id.
 */
final class Version20261126193000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store ticket_type.price in millimes (INT) and link reservation_item to ticket_type';
    }

    public function up(Schema $schema): void
    {
        // A plain "CHANGE price price INT" would turn 25.00 into 25 (TND, not
        // millimes). So: add a new INT column, copy the converted value, drop
        // the old column and rename the new one.
        $this->addSql('ALTER TABLE ticket_type ADD price_millimes INT DEFAULT NULL');
        $this->addSql('UPDATE ticket_type SET price_millimes = ROUND(price * 1000)');
        $this->addSql('ALTER TABLE ticket_type DROP price');
        $this->addSql('ALTER TABLE ticket_type CHANGE price_millimes price INT NOT NULL');

        // Nullable: items booked before ticket types existed have none.
        // ON DELETE SET NULL keeps the booking if a ticket type is deleted.
        $this->addSql('ALTER TABLE reservation_item ADD ticket_type_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE reservation_item ADD CONSTRAINT FK_922E876C980D5C1 FOREIGN KEY (ticket_type_id) REFERENCES ticket_type (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_922E876C980D5C1 ON reservation_item (ticket_type_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE reservation_item DROP FOREIGN KEY FK_922E876C980D5C1');
        $this->addSql('DROP INDEX IDX_922E876C980D5C1 ON reservation_item');
        $this->addSql('ALTER TABLE reservation_item DROP ticket_type_id');

        // Back to TND with 2 decimals (a price such as 12.345 TND becomes 12.35).
        $this->addSql('ALTER TABLE ticket_type ADD price_decimal NUMERIC(10, 2) DEFAULT NULL');
        $this->addSql('UPDATE ticket_type SET price_decimal = ROUND(price / 1000, 2)');
        $this->addSql('ALTER TABLE ticket_type DROP price');
        $this->addSql('ALTER TABLE ticket_type CHANGE price_decimal price NUMERIC(10, 2) NOT NULL');
    }
}