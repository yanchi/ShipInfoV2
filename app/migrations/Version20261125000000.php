<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * 奄美海運（鹿児島〜喜界〜知名航路）を足す（specs/20-amami-kaiun-route/data-model.md）。
 *
 * - ferry_companies.parent_company_id（グループ会社の表示）・route_stops.boarding_place（乗り場）を足す
 * - 奄美海運の会社行・下り/上りの航路・寄港地・港コードと、喜界・古仁屋・平土野の 3 港を入れる
 * - 鹿児島の別名に「鹿児島本港」「北埠頭」を足す（奄美海運の詳細ページの書き方）
 *
 * スクレイパーは boarding_place・parent_company_id を読まないので、スクレイパーのモデルは変えない。
 * ID は決め打ちせず名前で引く（会社・航路が無いテスト用の空の DB でも通る。Version20261001000000 と同じ）。
 * 知名には今は寄らない（2025年6月から寄港休止）。また寄るようになったら新しいマイグレーションで足す。
 */
final class Version20261125000000 extends AbstractMigration
{
    private const COMPANY = 'AmamiKaiun';

    /** 港名 => [別名, slug, display_name]（research R10） */
    private const PORTS = [
        '喜界'   => [['喜界島', '喜界港', '湾港', '喜界'], 'kikai', '喜界島（湾港）'],
        '古仁屋' => [['古仁屋港', '古仁屋漁港', '古仁屋'], 'koniya', '奄美大島（古仁屋港）'],
        '平土野' => [['平土野港', '平土野'], 'hetono', '徳之島（平土野港）'],
    ];

    /** 鹿児島に足す別名 */
    private const KAGOSHIMA_ALIASES = ['鹿児島本港', '北埠頭'];

    /** 方向 => [航路名, 始発港, 終点] */
    private const ROUTES = [
        'down' => ['鹿児島〜平土野（下り）', '鹿児島', '平土野'],
        'up'   => ['平土野〜鹿児島（上り）', '平土野', '鹿児島'],
    ];

    /** 方向 => [港名, stop_order, day_offset, boarding_place] */
    private const STOPS = [
        'down' => [
            ['鹿児島', 1, 0, '鹿児島本港北埠頭'], ['喜界', 2, 1, null], ['名瀬', 3, 1, null],
            ['古仁屋', 4, 1, null], ['平土野', 5, 1, null],
        ],
        'up' => [
            ['平土野', 1, 0, null], ['古仁屋', 2, 0, null], ['名瀬', 3, 0, null],
            ['喜界', 4, 0, null], ['鹿児島', 5, 1, null],
        ],
    ];

    /** 奄美海運の便検索の港コード（research R1） */
    private const CODES = [
        '鹿児島' => '50',
        '喜界'   => '75',
        '名瀬'   => '70',
        '古仁屋' => '77',
        '平土野' => '79',
    ];

    public function getDescription(): string
    {
        return '奄美海運（鹿児島〜喜界〜知名航路）: parent_company_id・boarding_place と、会社・航路・3港・寄港地・港コード';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ferry_companies ADD parent_company_id INT UNSIGNED DEFAULT NULL');
        $this->addSql('ALTER TABLE ferry_companies ADD CONSTRAINT FK_48DAA31D0D89E86 FOREIGN KEY (parent_company_id) REFERENCES ferry_companies (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_48DAA31D0D89E86 ON ferry_companies (parent_company_id)');
        $this->addSql('ALTER TABLE route_stops ADD boarding_place VARCHAR(64) DEFAULT NULL');

        // MySQL の NOW() はサーバーの TZ になるので、PHP 側の JST を渡す
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        // 会社（親はマルエーフェリー）。マルエーフェリーがある DB にだけ入れる
        // （会社の無いテスト用の DB に入れると、テストが作る会社・航路と混ざるため）
        $this->addSql(
            "INSERT INTO ferry_companies (name, website_url, scraper_class, active, ship_names, aliases, parent_company_id, created_at, updated_at)
             SELECT ?, ?, ?, 1, ?, ?, m.id, ?, ?
             FROM (SELECT id FROM ferry_companies WHERE scraper_class = 'MarueFerry' ORDER BY id LIMIT 1) m",
            [
                '奄美海運',
                'https://www.aline-ferry.com/amami/',
                self::COMPANY,
                self::json(['フェリーあまみ', 'フェリーきかい']),
                self::json(['Aライン（エーライン）']),
                $now,
                $now,
            ],
        );

        // 港
        foreach (self::PORTS as $name => [$aliases, $slug, $displayName]) {
            $this->addSql(
                'INSERT INTO ports (name, aliases, slug, display_name, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$name, self::json($aliases), $slug, $displayName, $now, $now],
            );
        }
        foreach (self::KAGOSHIMA_ALIASES as $alias) {
            $this->addSql(
                "UPDATE ports SET aliases = JSON_ARRAY_APPEND(aliases, '$', ?) WHERE name = '鹿児島' AND NOT JSON_CONTAINS(aliases, JSON_QUOTE(?))",
                [$alias, $alias],
            );
        }

        // 航路（会社があるときだけ入る）
        foreach (self::ROUTES as $direction => [$routeName, $origin, $destination]) {
            $this->addSql(
                'INSERT INTO routes (ferry_company_id, name, origin_port, destination_port, active, direction, created_at, updated_at)
                 SELECT fc.id, ?, ?, ?, 1, ?, ?, ?
                 FROM ferry_companies fc
                 WHERE fc.scraper_class = ?',
                [$routeName, $origin, $destination, $direction, $now, $now, self::COMPANY],
            );
        }

        // 寄港地
        foreach (self::STOPS as $direction => $stops) {
            foreach ($stops as [$name, $order, $offset, $boardingPlace]) {
                $this->addSql(
                    'INSERT INTO route_stops (route_id, port_id, stop_order, day_offset, boarding_place)
                     SELECT r.id, p.id, ?, ?, ?
                     FROM routes r
                     JOIN ferry_companies fc ON fc.id = r.ferry_company_id AND fc.scraper_class = ?
                     JOIN ports p ON p.name = ?
                     WHERE r.direction = ?',
                    [$order, $offset, $boardingPlace, self::COMPANY, $name, $direction],
                );
            }
        }

        // 便検索の港コード
        foreach (self::CODES as $name => $code) {
            $this->addSql(
                'INSERT INTO port_company_codes (port_id, ferry_company_id, external_code)
                 SELECT p.id, fc.id, ?
                 FROM ports p
                 JOIN ferry_companies fc ON fc.scraper_class = ?
                 WHERE p.name = ?',
                [$code, self::COMPANY, $name],
            );
        }
    }

    public function down(Schema $schema): void
    {
        $company = '(SELECT id FROM (SELECT id FROM ferry_companies WHERE scraper_class = ?) c)';
        $routes  = '(SELECT id FROM (SELECT r.id FROM routes r JOIN ferry_companies fc ON fc.id = r.ferry_company_id WHERE fc.scraper_class = ?) x)';

        // 奄美海運の行（取り込んだ運航状況・ログを含む）を消す
        $this->addSql("DELETE FROM departure_statuses WHERE route_id IN {$routes}", [self::COMPANY]);
        $this->addSql("DELETE FROM operation_statuses WHERE route_id IN {$routes}", [self::COMPANY]);
        $this->addSql("DELETE FROM route_stops WHERE route_id IN {$routes}", [self::COMPANY]);
        $this->addSql("DELETE FROM port_company_codes WHERE ferry_company_id IN {$company}", [self::COMPANY]);
        $this->addSql("DELETE FROM routes WHERE ferry_company_id IN {$company}", [self::COMPANY]);
        $this->addSql("DELETE FROM scraper_logs WHERE ferry_company_id IN {$company}", [self::COMPANY]);
        $this->addSql("UPDATE departure_statuses SET operated_by_company_id = NULL WHERE operated_by_company_id IN {$company}", [self::COMPANY]);
        $this->addSql('DELETE FROM ferry_companies WHERE scraper_class = ?', [self::COMPANY]);

        // 3 港（ほかの会社の行が残っていれば FK で止まる。そのときは手で確かめる）
        foreach (array_keys(self::PORTS) as $name) {
            $this->addSql('DELETE FROM ports WHERE name = ?', [$name]);
        }
        foreach (self::KAGOSHIMA_ALIASES as $alias) {
            $this->addSql(
                "UPDATE ports SET aliases = JSON_REMOVE(aliases, JSON_UNQUOTE(JSON_SEARCH(aliases, 'one', ?))) WHERE name = '鹿児島' AND JSON_SEARCH(aliases, 'one', ?) IS NOT NULL",
                [$alias, $alias],
            );
        }

        $this->addSql('ALTER TABLE ferry_companies DROP FOREIGN KEY FK_48DAA31D0D89E86');
        $this->addSql('DROP INDEX IDX_48DAA31D0D89E86 ON ferry_companies');
        $this->addSql('ALTER TABLE ferry_companies DROP parent_company_id');
        $this->addSql('ALTER TABLE route_stops DROP boarding_place');
    }

    /** @param list<string> $values */
    private static function json(array $values): string
    {
        return json_encode($values, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
