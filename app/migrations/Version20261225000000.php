<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** 折り返し臨時便の実到着港。既存の定期航路・行のキーは変更しない。 */
final class Version20261225000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'departure_statuses に実到着港を追加';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE departure_statuses ADD actual_arrival_port_id INT UNSIGNED DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_DEPARTURE_ACTUAL_ARRIVAL ON departure_statuses (actual_arrival_port_id)');
        $this->addSql('ALTER TABLE departure_statuses ADD CONSTRAINT FK_DEPARTURE_ACTUAL_ARRIVAL FOREIGN KEY (actual_arrival_port_id) REFERENCES ports (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE departure_statuses DROP FOREIGN KEY FK_DEPARTURE_ACTUAL_ARRIVAL');
        $this->addSql('DROP INDEX IDX_DEPARTURE_ACTUAL_ARRIVAL ON departure_statuses');
        $this->addSql('ALTER TABLE departure_statuses DROP actual_arrival_port_id');
    }
}
