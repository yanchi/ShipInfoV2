<?php

namespace App\Tests\Service;

use App\Entity\FerryCompany;
use App\Entity\Port;
use App\Enum\RouteDirectionEnum;
use App\Service\PortGuideBuilder;
use App\View\ActiveRoute;
use App\View\PortGuide;
use App\View\PortNeighbor;
use PHPUnit\Framework\TestCase;

/**
 * 港のページの案内文の材料（specs/22-port-search-ranking research R3〜R7・contracts/port-page.md）。
 * 本番と同じ港・寄港順（マルエー・マリックス：鹿児島〜那覇、奄美海運：鹿児島〜平土野）で確かめる。
 */
class PortGuideBuilderTest extends TestCase
{
    /** 港名 => [別名, 呼び名]（マイグレーションと同じ） */
    private const PORTS = [
        '鹿児島' => [['鹿児島新港', '鹿児島', '鹿児島本港', '北埠頭'], null],
        '名瀬'   => [['名瀬港', '名瀬'], '奄美大島（名瀬港）'],
        '亀徳'   => [['亀徳新港', '亀徳港', '亀徳'], '徳之島（亀徳港）'],
        '和泊'   => [['和泊港', '和泊'], '沖永良部島（和泊港）'],
        '与論'   => [['与論港', '与論'], '与論島（与論港）'],
        '本部'   => [['本部港', '本部'], '沖縄（本部港）'],
        '那覇'   => [['那覇港', '那覇'], '沖縄（那覇港）'],
        '喜界'   => [['喜界島', '喜界港', '湾港', '喜界'], '喜界島（湾港）'],
        '古仁屋' => [['古仁屋港', '古仁屋漁港', '古仁屋'], '奄美大島（古仁屋港）'],
        '平土野' => [['平土野港', '平土野'], '徳之島（平土野港）'],
        '宇検'   => [[], null],
    ];

    private const MAIN  = ['鹿児島', '名瀬', '亀徳', '和泊', '与論', '本部', '那覇'];
    private const AMAMI = ['鹿児島', '喜界', '名瀬', '古仁屋', '平土野'];

    /** @var array<string, Port> */
    private array $ports = [];
    /** @var list<ActiveRoute> */
    private array $routes = [];

    protected function setUp(): void
    {
        $id = 0;
        foreach (self::PORTS as $name => [$aliases, $displayName]) {
            $port = (new Port())->setName($name)->setAliases($aliases)->setDisplayName($displayName);
            (new \ReflectionProperty($port, 'id'))->setValue($port, ++$id);
            $this->ports[$name] = $port;
        }
        $marue = $this->company(1, 'マルエーフェリー');
        $marix = $this->company(2, 'マリックスライン');
        $amami = $this->company(3, '奄美海運');

        // route id はマルエー下り・上り、マリックス下り・上り、奄美海運下り・上りの順（本番と同じ）
        $this->routes = [
            $this->route(1, RouteDirectionEnum::Down, $marue, self::MAIN, ['鹿児島' => '鹿児島新港']),
            $this->route(2, RouteDirectionEnum::Up, $marue, array_reverse(self::MAIN)),
            $this->route(3, RouteDirectionEnum::Down, $marix, self::MAIN, ['鹿児島' => '鹿児島新港']),
            $this->route(4, RouteDirectionEnum::Up, $marix, array_reverse(self::MAIN)),
            $this->route(5, RouteDirectionEnum::Down, $amami, self::AMAMI, ['鹿児島' => '鹿児島本港北埠頭']),
            $this->route(6, RouteDirectionEnum::Up, $amami, array_reverse(self::AMAMI)),
        ];
    }

    public function testKagoshima(): void
    {
        $guide = $this->build('鹿児島');

        $this->assertSame(['down' => ['喜界島', '奄美大島', '徳之島', '沖永良部島', '与論島', '沖縄']], $guide->destinations);
        $this->assertSame(['マルエーフェリー', 'マリックスライン', '奄美海運'], $guide->companies);
        $this->assertSame([
            ['place' => '鹿児島新港', 'companies' => ['マルエーフェリー', 'マリックスライン']],
            ['place' => '鹿児島本港北埠頭', 'companies' => ['奄美海運']],
        ], $guide->boardingPlaces);
        $this->assertFalse($guide->hasSingleSharedBoardingPlace());
        $this->assertSame([], $guide->aliases);
    }

    /** 同じ島の古仁屋は行き先に入れない。呼び名に入っている「名瀬港」は別名に出さない */
    public function testNaze(): void
    {
        $guide = $this->build('名瀬');

        $this->assertSame([
            'down' => ['徳之島', '沖永良部島', '与論島', '沖縄'],
            'up'   => ['喜界島', '鹿児島'],
        ], $guide->destinations);
        $this->assertSame(['徳之島', '沖永良部島', '与論島', '沖縄', '喜界島', '鹿児島'], $guide->allDestinations());
        $this->assertSame([], $guide->boardingPlaces);
        $this->assertSame([], $guide->aliases);
    }

    public function testKametokuAlias(): void
    {
        $guide = $this->build('亀徳');

        $this->assertSame(['down' => ['沖永良部島', '与論島', '沖縄'], 'up' => ['奄美大島', '鹿児島']], $guide->destinations);
        $this->assertSame(['マルエーフェリー', 'マリックスライン'], $guide->companies);
        $this->assertSame(['亀徳新港'], $guide->aliases);
    }

    public function testKikaiAlias(): void
    {
        $this->assertSame(['喜界港'], $this->build('喜界')->aliases);
    }

    /** 1 社だけの港。終点の港は下りの行き先が無い */
    public function testHetonoSingleCompany(): void
    {
        $guide = $this->build('平土野');

        $this->assertSame(['奄美海運'], $guide->companies);
        $this->assertSame(['up' => ['奄美大島', '喜界島', '鹿児島']], $guide->destinations);
    }

    public function testPortWithoutRoutes(): void
    {
        $guide = $this->build('宇検');

        $this->assertSame([], $guide->destinations);
        $this->assertSame([], $guide->companies);
        $this->assertSame([], $guide->allDestinations());
    }

    public function testSingleSharedBoardingPlace(): void
    {
        $guide = (new PortGuideBuilder())->build($this->ports['鹿児島'], [$this->routes[0], $this->routes[2]], array_values($this->ports));

        $this->assertTrue($guide->hasSingleSharedBoardingPlace());
    }

    public function testNeighborsKametoku(): void
    {
        $this->assertSame([
            ['down', '名瀬', '和泊'],
            ['up', '和泊', '名瀬'],
        ], $this->neighborSummary($this->build('亀徳')));
    }

    /** 名瀬は航路ごとに前後が違う。マルエーとマリックスの同じ寄港順は 1 つにまとまる */
    public function testNeighborsNaze(): void
    {
        $this->assertSame([
            ['down', '鹿児島', '亀徳'],
            ['down', '喜界', '古仁屋'],
            ['up', '亀徳', '鹿児島'],
            ['up', '古仁屋', '喜界'],
        ], $this->neighborSummary($this->build('名瀬')));
    }

    /** 始発の航路は次だけ。終点の航路（鹿児島の上り）は出さない */
    public function testNeighborsKagoshima(): void
    {
        $this->assertSame([
            ['down', null, '名瀬'],
            ['down', null, '喜界'],
        ], $this->neighborSummary($this->build('鹿児島')));
    }

    /** 下りの終点（那覇・平土野）は下りを出さず、上りの次だけ */
    public function testNeighborsDownTerminals(): void
    {
        $this->assertSame([['up', null, '本部']], $this->neighborSummary($this->build('那覇')));
        $this->assertSame([['up', null, '古仁屋']], $this->neighborSummary($this->build('平土野')));
    }

    /** 出発港の一覧に無い港は HasPage が false */
    public function testNeighborHasPage(): void
    {
        $departures = array_values(array_filter($this->ports, static fn (Port $p) => $p->getName() !== '那覇'));
        $neighbors  = (new PortGuideBuilder())->build($this->ports['本部'], $this->routes, $departures)->neighbors;

        $this->assertSame('那覇', $neighbors[0]->next?->getName());
        $this->assertFalse($neighbors[0]->nextHasPage);
        $this->assertTrue($neighbors[0]->previousHasPage);
    }

    /** 前と次が同じ港になるデータでも、その港は 1 回だけ（次の側を出さない） */
    public function testNeighborSamePortOnBothSides(): void
    {
        $route = $this->route(9, RouteDirectionEnum::Down, $this->company(9, '往復テスト'), ['名瀬', '喜界', '名瀬']);
        $guide = (new PortGuideBuilder())->build($this->ports['喜界'], [$route], array_values($this->ports));

        $this->assertSame([['down', '名瀬', null]], $this->neighborSummary($guide));
    }

    public function testIslandName(): void
    {
        $this->assertSame('奄美大島', PortGuideBuilder::islandName($this->ports['名瀬']));
        $this->assertSame('鹿児島', PortGuideBuilder::islandName($this->ports['鹿児島']));
    }

    private function build(string $name): PortGuide
    {
        return (new PortGuideBuilder())->build($this->ports[$name], $this->routes, array_values($this->ports));
    }

    /**
     * @return list<array{0: string, 1: ?string, 2: ?string}>
     */
    private function neighborSummary(PortGuide $guide): array
    {
        return array_map(
            static fn (PortNeighbor $n) => [$n->direction->value, $n->previous?->getName(), $n->next?->getName()],
            $guide->neighbors,
        );
    }

    private function company(int $id, string $name): FerryCompany
    {
        $company = (new FerryCompany())->setName($name);
        (new \ReflectionProperty($company, 'id'))->setValue($company, $id);

        return $company;
    }

    /**
     * @param list<string>          $names
     * @param array<string, string> $boarding 港名 => 乗り場
     */
    private function route(int $id, RouteDirectionEnum $direction, FerryCompany $company, array $names, array $boarding = []): ActiveRoute
    {
        $places = [];
        foreach ($boarding as $name => $place) {
            $places[(int) $this->ports[$name]->getId()] = $place;
        }

        return new ActiveRoute($id, $direction, $company, array_map(fn (string $n) => $this->ports[$n], $names), $places);
    }
}
