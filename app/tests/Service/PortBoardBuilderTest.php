<?php

namespace App\Tests\Service;

use App\Entity\DepartureStatus;
use App\Entity\FerryCompany;
use App\Entity\Port;
use App\Entity\Route;
use App\Enum\DepartureDisplayStateEnum;
use App\Enum\OperationStatusEnum;
use App\Enum\RouteDirectionEnum;
use App\Service\PortBoardBuilder;
use App\View\PortBoardEntry;
use App\View\PortBoardRow;
use PHPUnit\Framework\TestCase;

/**
 * data-model.md の合成ルール1〜5 と US1 のシナリオ。
 */
class PortBoardBuilderTest extends TestCase
{
    private PortBoardBuilder $builder;
    private \DateTimeImmutable $today;

    /** @var array<string, Port> */
    private array $ports = [];
    private FerryCompany $marue;
    private FerryCompany $marix;
    /** @var array<string, Route> */
    private array $routes = [];

    protected function setUp(): void
    {
        $this->builder = new PortBoardBuilder();
        $this->today   = new \DateTimeImmutable('2026-10-01');

        foreach (['鹿児島', '名瀬', '亀徳', '和泊', '与論', '本部', '那覇'] as $i => $name) {
            $port = (new Port())->setName($name);
            $this->setId($port, $i + 1);
            $this->ports[$name] = $port;
        }

        $this->marue = (new FerryCompany())->setName('マルエーフェリー');
        $this->setId($this->marue, 1);
        $this->marix = (new FerryCompany())->setName('マリックスライン');
        $this->setId($this->marix, 2);

        foreach ([[$this->marue, 'marue'], [$this->marix, 'marix']] as [$company, $key]) {
            foreach (RouteDirectionEnum::cases() as $direction) {
                $route = (new Route())
                    ->setFerryCompany($company)
                    ->setDirection($direction);
                $this->setId($route, \count($this->routes) + 1);
                $this->routes[$key . '_' . $direction->value] = $route;
            }
        }
    }

    public function testOnlyOperatingCompanyEntryIsShown(): void
    {
        // シナリオ1: マルエー運航、マリックスは便なし → マルエーの1行だけ
        $board = $this->build([
            $this->departure('marue_down', '名瀬', '2026-10-01', OperationStatusEnum::Operating, 'フェリーあけぼの', '2026-10-01 05:50'),
            $this->departure('marix_down', '名瀬', '2026-10-01', OperationStatusEnum::NoService),
        ]);

        $entries = $this->row($board, 0, RouteDirectionEnum::Down, '名瀬')->entries;
        $this->assertCount(1, $entries);
        $this->assertSame(DepartureDisplayStateEnum::Status, $entries[0]->state);
        $this->assertSame(OperationStatusEnum::Operating, $entries[0]->status);
        $this->assertSame('マルエーフェリー', $entries[0]->companyName);
        $this->assertSame('フェリーあけぼの', $entries[0]->shipName);
        $this->assertSame('05:50', $entries[0]->departureAt->format('H:i'));
    }

    /** 臨時便の行の抜港のフラグはエントリーに渡る（16-extra-skip-flag） */
    public function testSkipsPortsAfterIsPassedToEntry(): void
    {
        $board = $this->build([
            $this->departure('marue_down', '名瀬', '2026-10-01', OperationStatusEnum::Extra, '波之上', '2026-10-01 03:50')->setSkipsPortsAfter(true),
            $this->departure('marix_down', '名瀬', '2026-10-01', OperationStatusEnum::Operating, 'クイーンコーラルプラス', '2026-10-01 05:50'),
        ]);
        $entries = $this->row($board, 0, RouteDirectionEnum::Down, '名瀬')->entries;
        $this->assertCount(2, $entries);
        $this->assertTrue($entries[0]->skipsPortsAfter);
        $this->assertFalse($entries[1]->skipsPortsAfter);
    }

    public function testRoundtripExtraUsesActualArrivalSeparateFromRegularRoute(): void
    {
        $extra = $this->departure('marue_down', '鹿児島', '2026-10-01', OperationStatusEnum::Extra, '波之上', '2026-10-01 09:00')
            ->setActualArrivalPort($this->ports['名瀬'])
            ->setScheduledArrivalAt(new \DateTime('2026-10-01 20:30'));
        $board = $this->build([
            $extra,
            $this->departure('marue_down', '鹿児島', '2026-10-01', OperationStatusEnum::Operating, 'あけぼの', '2026-10-01 18:00'),
        ]);

        $regular = $this->row($board, 0, RouteDirectionEnum::Down, '鹿児島')->entries;
        $this->assertCount(1, $regular);
        $this->assertSame('あけぼの', $regular[0]->shipName);
        $short = array_values(array_filter($board->days[0]->directions, static fn ($d) => $d->arrivalPortName === '名瀬'));
        $this->assertCount(1, $short);
        $this->assertSame('下り（名瀬行き）', $short[0]->label());
        $this->assertCount(1, $short[0]->rows);
        $this->assertSame(OperationStatusEnum::Extra, $short[0]->rows[0]->entries[0]->status);
        $this->assertSame('20:30', $short[0]->rows[0]->entries[0]->arrivalAt->format('H:i'));
        $this->assertSame('名瀬', $board->days[0]->firstExtraDepartureOf(1, RouteDirectionEnum::Down)->actualArrivalPortName);
        $this->assertCount(2, $board->days[1]->directions);
    }

    public function testBothNoServiceShowsNoService(): void
    {
        // シナリオ2
        $board = $this->build([
            $this->departure('marue_down', '名瀬', '2026-10-01', OperationStatusEnum::NoService),
            $this->departure('marix_down', '名瀬', '2026-10-01', OperationStatusEnum::NoService),
        ]);

        $entries = $this->row($board, 0, RouteDirectionEnum::Down, '名瀬')->entries;
        $this->assertCount(1, $entries);
        $this->assertSame(DepartureDisplayStateEnum::NoService, $entries[0]->state);
        $this->assertNull($entries[0]->companyName);
    }

    public function testBothCompaniesWithServiceShowTwoEntries(): void
    {
        // シナリオ3（FR-019）
        $board = $this->build([
            $this->departure('marix_down', '名瀬', '2026-10-01', OperationStatusEnum::Delayed, 'クイーンコーラルプラス', '2026-10-01 07:00'),
            $this->departure('marue_down', '名瀬', '2026-10-01', OperationStatusEnum::Operating, 'フェリーあけぼの', '2026-10-01 05:50'),
        ]);

        $entries = $this->row($board, 0, RouteDirectionEnum::Down, '名瀬')->entries;
        $this->assertCount(2, $entries);
        $this->assertSame(['マルエーフェリー', 'マリックスライン'], array_map(static fn (PortBoardEntry $e) => $e->companyName, $entries));
    }

    public function testOperatedByOtherCompanyTodayIsNoInfo(): void
    {
        // シナリオ4（FR-018）: 当日、マリックス運航と分かっているがマリックスの行が無い
        $board = $this->build([
            $this->departure('marue_down', '名瀬', '2026-10-01', OperationStatusEnum::NoService, operatedBy: $this->marix),
        ]);

        $entries = $this->row($board, 0, RouteDirectionEnum::Down, '名瀬')->entries;
        $this->assertCount(1, $entries);
        $this->assertSame(DepartureDisplayStateEnum::NoInfo, $entries[0]->state);
        $this->assertSame('マリックスライン', $entries[0]->companyName);
        // 今日は「前日ごろ」を過ぎているので、時刻の発表待ちの一言は出さない（21-operator-time-note）
        $this->assertFalse($entries[0]->timePending);
    }

    public function testOperatedByOtherCompanyFutureIsScheduled(): void
    {
        // シナリオ7（FR-021）
        $board = $this->build([
            $this->departure('marue_down', '名瀬', '2026-10-03', OperationStatusEnum::NoService, operatedBy: $this->marix),
        ]);

        $entries = $this->row($board, 2, RouteDirectionEnum::Down, '名瀬')->entries;
        $this->assertSame(DepartureDisplayStateEnum::Scheduled, $entries[0]->state);
        $this->assertSame('マリックスライン', $entries[0]->companyName);
        // 時刻はマリックスの発表待ち（21-operator-time-note FR-001）
        $this->assertTrue($entries[0]->timePending);
        $this->assertNull($entries[0]->departureAt);
    }

    public function testInactiveOperatorIsTreatedAsNoService(): void
    {
        $this->marix->setActive(false);
        $board = $this->build([
            $this->departure('marue_down', '名瀬', '2026-10-03', OperationStatusEnum::NoService, operatedBy: $this->marix),
        ]);

        $entries = $this->row($board, 2, RouteDirectionEnum::Down, '名瀬')->entries;
        $this->assertSame(DepartureDisplayStateEnum::NoService, $entries[0]->state);
        $this->assertNull($entries[0]->companyName);
        $this->assertFalse($entries[0]->timePending);
    }

    public function testOperatedByIsIgnoredWhenOperatorRowExists(): void
    {
        $board = $this->build([
            $this->departure('marue_down', '名瀬', '2026-10-01', OperationStatusEnum::NoService, operatedBy: $this->marix),
            $this->departure('marix_down', '名瀬', '2026-10-01', OperationStatusEnum::Cancelled, 'クイーンコーラルクロス'),
        ]);

        $entries = $this->row($board, 0, RouteDirectionEnum::Down, '名瀬')->entries;
        $this->assertCount(1, $entries);
        $this->assertSame(OperationStatusEnum::Cancelled, $entries[0]->status);
        $this->assertFalse($entries[0]->timePending);
    }

    /**
     * 名瀬の上りは奄美海運と同じ区切り（鹿児島行き）。奄美海運の便があっても、マリックス運航の目印は消さない
     * （12/30 の名瀬の上りで、マリックスの行が出なかった）。
     */
    public function testOperatedByIsShownBesideOtherCompanyService(): void
    {
        $amami = (new FerryCompany())->setName('奄美海運');
        $this->setId($amami, 3);
        $amamiUp = (new Route())->setFerryCompany($amami)->setDirection(RouteDirectionEnum::Up);
        $this->setId($amamiUp, 5);
        $this->routes['amami_up'] = $amamiUp;

        $board = $this->build([
            $this->departure('marue_up', '名瀬', '2026-10-03', OperationStatusEnum::NoService, operatedBy: $this->marix),
            $this->departure('amami_up', '名瀬', '2026-10-03', null, 'フェリーきかい', '2026-10-03 18:20'),
            // 当日: マリックスの行がまだ無ければ「情報なし」を奄美海運の便と並べる
            $this->departure('marue_up', '名瀬', '2026-10-01', OperationStatusEnum::NoService, operatedBy: $this->marix),
            $this->departure('amami_up', '名瀬', '2026-10-01', OperationStatusEnum::Operating, 'フェリーあまみ', '2026-10-01 18:20'),
            // マリックスの行があれば目印は使わない
            $this->departure('marue_up', '名瀬', '2026-10-02', OperationStatusEnum::NoService, operatedBy: $this->marix),
            $this->departure('amami_up', '名瀬', '2026-10-02', null, 'フェリーきかい', '2026-10-02 18:20'),
            $this->departure('marix_up', '名瀬', '2026-10-02', OperationStatusEnum::Cancelled, 'クイーンコーラルプラス', '2026-10-02 21:20'),
        ]);

        $entries = $this->row($board, 2, RouteDirectionEnum::Up, '名瀬')->entries;
        $this->assertSame(['奄美海運', 'マリックスライン'], array_map(static fn (PortBoardEntry $e) => $e->companyName, $entries));
        $this->assertSame(DepartureDisplayStateEnum::Scheduled, $entries[0]->state);
        $this->assertFalse($entries[0]->timePending);
        $this->assertSame(DepartureDisplayStateEnum::Scheduled, $entries[1]->state);
        $this->assertSame(2, $entries[1]->companyId);
        $this->assertTrue($entries[1]->timePending);
        $this->assertNull($entries[1]->departureAt);

        $today = $this->row($board, 0, RouteDirectionEnum::Up, '名瀬')->entries;
        $this->assertSame(['奄美海運', 'マリックスライン'], array_map(static fn (PortBoardEntry $e) => $e->companyName, $today));
        $this->assertSame(DepartureDisplayStateEnum::NoInfo, $today[1]->state);
        $this->assertFalse($today[1]->timePending);

        $withMarix = $this->row($board, 1, RouteDirectionEnum::Up, '名瀬')->entries;
        $this->assertSame(['フェリーきかい', 'クイーンコーラルプラス'], array_map(static fn (PortBoardEntry $e) => $e->shipName, $withMarix));

        // マリックスの会社ページにも名瀬の行が出る
        $marixEntries = $this->row($board->forCompany(2), 2, RouteDirectionEnum::Up, '名瀬')->entries;
        $this->assertCount(1, $marixEntries);
        $this->assertTrue($marixEntries[0]->timePending);
    }

    public function testNullStatusIsScheduled(): void
    {
        // シナリオ6
        $board = $this->build([
            $this->departure('marue_down', '名瀬', '2026-10-04', null, 'フェリーあけぼの', '2026-10-04 05:50'),
        ]);

        $entries = $this->row($board, 3, RouteDirectionEnum::Down, '名瀬')->entries;
        $this->assertSame(DepartureDisplayStateEnum::Scheduled, $entries[0]->state);
        $this->assertSame('フェリーあけぼの', $entries[0]->shipName);
        // 自社の便（ルール2）は時刻があるので一言は出さない
        $this->assertFalse($entries[0]->timePending);
    }

    public function testNoRowsIsNoInfo(): void
    {
        $board   = $this->build([]);
        $entries = $this->row($board, 0, RouteDirectionEnum::Up, '那覇')->entries;
        $this->assertCount(1, $entries);
        $this->assertSame(DepartureDisplayStateEnum::NoInfo, $entries[0]->state);
        $this->assertNull($entries[0]->companyName);
    }

    public function testPortsAreInStopOrderWithoutTerminal(): void
    {
        $board = $this->build([]);
        $day   = $board->days[0];

        $this->assertSame([RouteDirectionEnum::Down, RouteDirectionEnum::Up], array_map(static fn ($d) => $d->direction, $day->directions));
        $this->assertSame(['鹿児島', '名瀬', '亀徳', '和泊', '与論', '本部'], $this->portNames($day->directions[0]->rows));
        $this->assertSame('那覇', $day->directions[0]->arrivalPortName);
        $this->assertSame(['那覇', '本部', '与論', '和泊', '亀徳', '名瀬'], $this->portNames($day->directions[1]->rows));
        $this->assertSame('鹿児島', $day->directions[1]->arrivalPortName);
    }

    public function testOnlyTodayToThreeDaysAhead(): void
    {
        // シナリオ5
        $board = $this->build([
            $this->departure('marue_down', '名瀬', '2026-09-30', OperationStatusEnum::Cancelled, 'フェリーあけぼの'),
        ]);

        $this->assertSame(
            ['2026-10-01', '2026-10-02', '2026-10-03', '2026-10-04'],
            array_map(static fn ($d) => $d->date->format('Y-m-d'), $board->days),
        );
        // 前日の行は今日に混ざらない
        $entries = $this->row($board, 0, RouteDirectionEnum::Down, '名瀬')->entries;
        $this->assertSame(DepartureDisplayStateEnum::NoInfo, $entries[0]->state);
    }

    public function testDirectionsAreNotMixed(): void
    {
        $board = $this->build([
            $this->departure('marue_up', '名瀬', '2026-10-01', OperationStatusEnum::Operating, 'フェリー波之上'),
        ]);

        $this->assertSame(DepartureDisplayStateEnum::NoInfo, $this->row($board, 0, RouteDirectionEnum::Down, '名瀬')->entries[0]->state);
        $this->assertSame(DepartureDisplayStateEnum::Status, $this->row($board, 0, RouteDirectionEnum::Up, '名瀬')->entries[0]->state);
    }

    public function testEmptyStopsGivesEmptyBoard(): void
    {
        $board = $this->builder->build([], [], $this->today, 4);
        $this->assertTrue($board->isEmpty());
    }

    public function testArrivalText(): void
    {
        $day   = new \DateTimeImmutable('2026-10-01');
        $entry = fn (string $dep, string $arr) => new PortBoardEntry(
            state: DepartureDisplayStateEnum::Status,
            departureAt: new \DateTimeImmutable($dep),
            arrivalAt: new \DateTimeImmutable($arr),
        );

        $this->assertSame('19:00着', $entry('2026-10-01 05:50', '2026-10-01 19:00')->arrivalText($day));
        $this->assertSame('翌19:00着', $entry('2026-10-01 18:00', '2026-10-02 19:00')->arrivalText($day));
        $this->assertSame('10/3 08:00着', $entry('2026-10-01 18:00', '2026-10-03 08:00')->arrivalText($day));
    }

    public function testCompanyIdIsSetForServiceAndOperatedByEntries(): void
    {
        $board = $this->build([
            // ルール2
            $this->departure('marix_down', '名瀬', '2026-10-01', OperationStatusEnum::Operating, 'クイーンコーラルプラス'),
            // ルール3
            $this->departure('marue_down', '和泊', '2026-10-02', OperationStatusEnum::NoService, operatedBy: $this->marix),
            // ルール4
            $this->departure('marue_down', '与論', '2026-10-01', OperationStatusEnum::NoService),
        ]);

        $this->assertSame(2, $this->row($board, 0, RouteDirectionEnum::Down, '名瀬')->entries[0]->companyId);
        $this->assertSame(2, $this->row($board, 1, RouteDirectionEnum::Down, '和泊')->entries[0]->companyId);
        $this->assertNull($this->row($board, 0, RouteDirectionEnum::Down, '与論')->entries[0]->companyId);
        // ルール5
        $this->assertNull($this->row($board, 0, RouteDirectionEnum::Up, '那覇')->entries[0]->companyId);
    }

    /**
     * 区切り＝(方向, 終点)（20-amami-kaiun-route）。下りの名瀬は那覇行きと平土野行きで別の区切り、
     * 上りの名瀬は1つの区切りに本線と支線の便が時刻順に並ぶ。乗り場は航路 × 港で付く。
     */
    public function testSectionsByArrivalPort(): void
    {
        $p = $this->ports;
        foreach (['喜界', '古仁屋', '平土野'] as $i => $name) {
            $port = (new Port())->setName($name);
            $this->setId($port, 10 + $i);
            $p[$name] = $port;
        }
        $amami = (new FerryCompany())->setName('奄美海運');
        $this->setId($amami, 3);
        $amamiDown = (new Route())->setFerryCompany($amami)->setDirection(RouteDirectionEnum::Down);
        $amamiUp   = (new Route())->setFerryCompany($amami)->setDirection(RouteDirectionEnum::Up);
        $this->setId($amamiDown, 5);
        $this->setId($amamiUp, 6);

        $stops = [
            ['direction' => RouteDirectionEnum::Down, 'departurePorts' => [$p['鹿児島'], $p['名瀬']], 'arrivalPort' => $p['那覇'], 'routeIds' => $this->routeIds(RouteDirectionEnum::Down), 'boardingPlaces' => []],
            ['direction' => RouteDirectionEnum::Down, 'departurePorts' => [$p['鹿児島'], $p['喜界'], $p['名瀬'], $p['古仁屋']], 'arrivalPort' => $p['平土野'], 'routeIds' => [5], 'boardingPlaces' => [5 => [(int) $p['鹿児島']->getId() => '鹿児島本港北埠頭']]],
            ['direction' => RouteDirectionEnum::Up, 'departurePorts' => [$p['那覇'], $p['平土野'], $p['古仁屋'], $p['名瀬'], $p['喜界']], 'arrivalPort' => $p['鹿児島'], 'routeIds' => [...$this->routeIds(RouteDirectionEnum::Up), 6], 'boardingPlaces' => []],
        ];
        $departure = fn (Route $route, string $port, string $ship, string $at) => (new DepartureStatus())
            ->setRoute($route)->setPort($p[$port])->setDepartureDate(new \DateTime('2026-10-01'))->setShipName($ship)
            ->setStatus(OperationStatusEnum::Operating)->setScheduledDepartureAt(new \DateTime("2026-10-01 {$at}"))
            ->setCheckedAt(new \DateTime('2026-10-01 06:00'));

        $board = $this->builder->build($stops, [
            $departure($this->routes['marue_down'], '名瀬', '本線丸', '05:50'),
            $departure($amamiDown, '名瀬', '支線丸', '07:30'),
            $departure($this->routes['marue_down'], '鹿児島', '本線丸', '18:00'),
            $departure($amamiDown, '鹿児島', '支線丸', '17:30'),
            $departure($amamiUp, '名瀬', '支線丸', '18:20'),
            $departure($this->routes['marue_up'], '名瀬', '本線丸', '17:50'),
        ], $this->today, 1);

        $directions = $board->days[0]->directions;
        $this->assertSame(['下り（那覇行き）', '下り（平土野行き）', '上り（鹿児島行き）'], array_map(static fn ($d) => $d->label(), $directions));
        $this->assertSame(['down-7', 'down-12', 'up-1'], array_map(static fn ($d) => $d->sectionKey, $directions));

        $ships = static fn ($direction, string $port) => array_map(
            static fn (PortBoardEntry $e) => $e->shipName,
            array_values(array_filter($direction->rows, static fn ($r) => $r->port->getName() === $port))[0]->entries,
        );
        $this->assertSame(['本線丸'], $ships($directions[0], '名瀬'));
        $this->assertSame(['支線丸'], $ships($directions[1], '名瀬'));
        $this->assertSame(['本線丸', '支線丸'], $ships($directions[2], '名瀬'));

        // 乗り場は支線の鹿児島だけ
        $kagoshimaDown = array_values(array_filter($directions[1]->rows, static fn ($r) => $r->port->getName() === '鹿児島'))[0];
        $this->assertSame('鹿児島本港北埠頭', $kagoshimaDown->entries[0]->boardingPlace);
        $this->assertNull(array_values(array_filter($directions[0]->rows, static fn ($r) => $r->port->getName() === '鹿児島'))[0]->entries[0]->boardingPlace);

        // 会社で絞っても区切りのキーは残る
        $amamiBoard = $board->forCompany(3);
        $this->assertSame(['down-12', 'up-1'], array_map(static fn ($d) => $d->sectionKey, $amamiBoard->days[0]->directions));
    }

    // ------------------------------------------------------------------

    /** @param list<DepartureStatus> $statuses */
    private function build(array $statuses): \App\View\PortBoard
    {
        $p     = $this->ports;
        $stops = [
            [
                'direction'      => RouteDirectionEnum::Down,
                'departurePorts' => [$p['鹿児島'], $p['名瀬'], $p['亀徳'], $p['和泊'], $p['与論'], $p['本部']],
                'arrivalPort'    => $p['那覇'],
                'routeIds'       => $this->routeIds(RouteDirectionEnum::Down),
                'boardingPlaces' => [],
            ],
            [
                'direction'      => RouteDirectionEnum::Up,
                'departurePorts' => [$p['那覇'], $p['本部'], $p['与論'], $p['和泊'], $p['亀徳'], $p['名瀬']],
                'arrivalPort'    => $p['鹿児島'],
                'routeIds'       => $this->routeIds(RouteDirectionEnum::Up),
                'boardingPlaces' => [],
            ],
        ];

        return $this->builder->build($stops, $statuses, $this->today, 4);
    }

    private function departure(
        string $routeKey,
        string $portName,
        string $date,
        ?OperationStatusEnum $status,
        string $shipName = '',
        ?string $departureAt = null,
        ?FerryCompany $operatedBy = null,
    ): DepartureStatus {
        return (new DepartureStatus())
            ->setRoute($this->routes[$routeKey])
            ->setPort($this->ports[$portName])
            ->setDepartureDate(new \DateTime($date))
            ->setShipName($shipName)
            ->setStatus($status)
            ->setScheduledDepartureAt($departureAt !== null ? new \DateTime($departureAt) : null)
            ->setOperatedByCompany($operatedBy)
            ->setCheckedAt(new \DateTime('2026-10-01 06:00'));
    }

    private function row(\App\View\PortBoard $board, int $dayIndex, RouteDirectionEnum $direction, string $portName): PortBoardRow
    {
        foreach ($board->days[$dayIndex]->directions as $d) {
            if ($d->direction !== $direction) {
                continue;
            }
            foreach ($d->rows as $row) {
                if ($row->port->getName() === $portName) {
                    return $row;
                }
            }
        }
        $this->fail("row not found: {$dayIndex} {$direction->value} {$portName}");
    }

    /**
     * @param list<PortBoardRow> $rows
     *
     * @return list<string>
     */
    private function portNames(array $rows): array
    {
        return array_map(static fn (PortBoardRow $r) => $r->port->getName(), $rows);
    }

    /** @return list<int> */
    private function routeIds(RouteDirectionEnum $direction): array
    {
        return array_values(array_map(
            static fn (Route $r) => (int) $r->getId(),
            array_filter($this->routes, static fn (Route $r) => $r->getDirection() === $direction),
        ));
    }

    private function setId(object $entity, int $id): void
    {
        (new \ReflectionProperty($entity, 'id'))->setValue($entity, $id);
    }
}
