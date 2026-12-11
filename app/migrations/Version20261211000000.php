<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * マルエーフェリー・マリックスラインの鹿児島の乗り場「鹿児島新港」を入れる（specs/22-port-search-ranking FR-004a・data-model.md）。
 *
 * - 港のページの案内文で、会社ごとの乗り場（鹿児島新港／奄美海運の鹿児島本港北埠頭）を出すため
 * - 港ボードの便の行にも「乗り場：鹿児島新港」が出る（clarify で了承済み）
 * - 鹿児島を出る側（下り）の寄港地だけに入れる。奄美海運の「鹿児島本港北埠頭」と同じ（上りの鹿児島は終点で、便の行が無い）
 *
 * スクレイパーは boarding_place を読まないので、スクレイパーのモデルは変えない。
 * ID は決め打ちせず名前で引く（航路が無いテスト用の空の DB では 0 行で終わる。Version20261001000000 と同じ）。
 */
final class Version20261211000000 extends AbstractMigration
{
    private const PLACE = '鹿児島新港';

    public function getDescription(): string
    {
        return 'マルエーフェリー・マリックスラインの鹿児島の乗り場（鹿児島新港）を入れる';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            "UPDATE route_stops rs
             JOIN routes r ON r.id = rs.route_id
             JOIN ferry_companies fc ON fc.id = r.ferry_company_id
             JOIN ports p ON p.id = rs.port_id
             SET rs.boarding_place = ?
             WHERE fc.scraper_class IN ('MarueFerry', 'MarixLine') AND p.name = '鹿児島' AND r.direction = 'down' AND rs.boarding_place IS NULL",
            [self::PLACE]
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            "UPDATE route_stops rs
             JOIN routes r ON r.id = rs.route_id
             JOIN ferry_companies fc ON fc.id = r.ferry_company_id
             JOIN ports p ON p.id = rs.port_id
             SET rs.boarding_place = NULL
             WHERE fc.scraper_class IN ('MarueFerry', 'MarixLine') AND p.name = '鹿児島' AND r.direction = 'down' AND rs.boarding_place = ?",
            [self::PLACE]
        );
    }
}
