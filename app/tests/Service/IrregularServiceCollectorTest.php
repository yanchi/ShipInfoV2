<?php

namespace App\Tests\Service;

use App\Entity\DepartureStatus;
use App\Entity\FerryCompany;
use App\Entity\OperationStatus;
use App\Entity\Port;
use App\Entity\Route;
use App\Entity\RouteStop;
use App\Enum\OperationStatusEnum;
use App\Enum\RouteDirectionEnum;
use App\Repository\DepartureStatusRepository;
use App\Repository\OperationStatusRepository;
use App\Service\IrregularServiceCollector;
use PHPUnit\Framework\TestCase;

class IrregularServiceCollectorTest extends TestCase
{
    private IrregularServiceCollector $collector;
    private FerryCompany $company;
    private Route $route;

    protected function setUp(): void
    {
        $this->collector = new IrregularServiceCollector(
            $this->createStub(OperationStatusRepository::class),
            $this->createStub(DepartureStatusRepository::class),
        );
        $this->company = $this->company(1, 'A社');
        $this->route   = $this->route(10, $this->company, RouteDirectionEnum::Down);
    }

    private function company(int $id, string $name): FerryCompany
    {
        $company = (new FerryCompany())->setName($name);
        $this->setId($company, $id);

        return $company;
    }

    private function route(int $id, FerryCompany $company, ?RouteDirectionEnum $direction, string $name = '航路'): Route
    {
        $route = (new Route())->setFerryCompany($company)->setName($name)->setDirection($direction)
            ->setDestinationPort(match ($direction) {
                RouteDirectionEnum::Down => '那覇',
                RouteDirectionEnum::Up   => '鹿児島',
                null                     => null,
            });
        $this->setId($route, $id);

        return $route;
    }

    private function setId(object $entity, int $id): void
    {
        (new \ReflectionProperty($entity, 'id'))->setValue($entity, $id);
    }

    private function operation(Route $route, string $date, OperationStatusEnum $status, ?string $detail = null): OperationStatus
    {
        return (new OperationStatus())
            ->setRoute($route)
            ->setStatus($status)
            ->setStatusDetail($detail)
            ->setValidDate(new \DateTime($date));
    }

    private function departure(
        Route $route,
        string $date,
        string $portName,
        ?OperationStatusEnum $status,
        ?string $time = null,
        string $ship = '',
        ?string $detail = null,
    ): DepartureStatus {
        return (new DepartureStatus())
            ->setRoute($route)
            ->setPort((new Port())->setName($portName))
            ->setDepartureDate(new \DateTime($date))
            ->setShipName($ship)
            ->setStatus($status)
            ->setStatusDetail($detail)
            ->setScheduledDepartureAt($time === null ? null : new \DateTime("$date $time"));
    }

    public function testRoundtripExtraHasActualDestinationInMail(): void
    {
        $extra = $this->departure($this->route, '2026-10-07', '鹿児島', OperationStatusEnum::Extra, '09:00', '波之上')
            ->setActualArrivalPort((new Port())->setName('名瀬'));
        $items = $this->collector->build(
            [$this->operation($this->route, '2026-10-07', OperationStatusEnum::Cancelled)],
            [$extra],
        );
        $this->assertCount(2, $items);
        $this->assertSame('下り（那覇行き）', $items[0]->directionLabel());
        $this->assertSame('欠航', $items[0]->statusText());
        $this->assertSame('下り（名瀬行き）', $items[1]->directionLabel());
        $this->assertSame('臨時便あり', $items[1]->statusText());
    }

    public function testRouteCancelledWithoutPorts(): void
    {
        $items = $this->collector->build([$this->operation($this->route, '2026-10-07', OperationStatusEnum::Cancelled, '台風接近のため')], []);

        $this->assertCount(1, $items);
        $this->assertSame('欠航', $items[0]->statusText());
        $this->assertSame('台風接近のため', $items[0]->detail());
        $this->assertSame([], $items[0]->ports);
    }

    public function testPortsAreGroupedUnderRouteAndSortedByTimeWithNullLast(): void
    {
        $items = $this->collector->build(
            [$this->operation($this->route, '2026-10-07', OperationStatusEnum::Cancelled)],
            [
                $this->departure($this->route, '2026-10-07', '時刻なし', OperationStatusEnum::Cancelled),
                $this->departure($this->route, '2026-10-07', '与論', OperationStatusEnum::Cancelled, '13:10:00', '船'),
                $this->departure($this->route, '2026-10-07', '名瀬', OperationStatusEnum::Cancelled, '07:00:00', '船', '備考'),
            ],
        );

        $this->assertCount(1, $items);
        $this->assertSame(['名瀬', '与論', '時刻なし'], array_map(static fn ($p) => $p->portName, $items[0]->ports));
        $this->assertSame('備考', $items[0]->ports[0]->detail);
        $this->assertNull($items[0]->ports[2]->shipName);
    }

    public function testNormalRouteWithIrregularPort(): void
    {
        $items = $this->collector->build(
            [$this->operation($this->route, '2026-10-07', OperationStatusEnum::Operating, '無視される備考')],
            [$this->departure($this->route, '2026-10-07', '名瀬', OperationStatusEnum::Cancelled)],
        );

        $this->assertCount(1, $items);
        $this->assertSame('通常運航（途中の港に変更あり）', $items[0]->statusText());
        $this->assertNull($items[0]->detail());
    }

    /** 航路単位が通常運航で港の行だけ抜港 → 通知の対象に入り、港の状態は Skipped（US2 シナリオ1） */
    public function testNormalRouteWithSkippedPort(): void
    {
        $items = $this->collector->build(
            [$this->operation($this->route, '2026-10-07', OperationStatusEnum::Operating)],
            [$this->departure($this->route, '2026-10-07', '与論', OperationStatusEnum::Skipped, null, 'フェリー波之上', '10月7日(水)与論港 抜港')],
        );

        $this->assertCount(1, $items);
        $this->assertSame('通常運航（途中の港に変更あり）', $items[0]->statusText());
        $this->assertSame(OperationStatusEnum::Skipped, $items[0]->ports[0]->status);
    }

    public function testPortOnlyWhenRouteRowMissingOrNoService(): void
    {
        $port = $this->departure($this->route, '2026-10-07', '名瀬', OperationStatusEnum::Cancelled);

        $missing   = $this->collector->build([], [$port]);
        $noService = $this->collector->build([$this->operation($this->route, '2026-10-07', OperationStatusEnum::NoService)], [$port]);

        // 寄港地が分からないので、全港とは言えない（26-mail-status-from-ports）
        $this->assertSame('途中の港に変更あり（欠航）', $missing[0]->statusText());
        $this->assertSame('途中の港に変更あり（欠航）', $noService[0]->statusText());
    }

    /** 行なし・便なしの日は港の状態から作る。出発港が全部同じ状態ならその状態（26-mail-status-from-ports） */
    public function testStatusTextFromPortsWhenRouteRowMissing(): void
    {
        foreach (['鹿児島', '名瀬', '那覇'] as $i => $name) {
            $this->route->getStops()->add((new RouteStop())->setRoute($this->route)->setPort((new Port())->setName($name))->setStopOrder($i + 1));
        }
        $d = fn (string $port, OperationStatusEnum $status) => $this->departure($this->route, '2026-12-21', $port, $status);

        $cases = [
            '出発港が全部欠航'       => [[$d('鹿児島', OperationStatusEnum::Cancelled), $d('名瀬', OperationStatusEnum::Cancelled)], '欠航'],
            '一部の港だけ欠航'       => [[$d('名瀬', OperationStatusEnum::Cancelled)], '途中の港に変更あり（欠航）'],
            '条件付と抜港（重い順）' => [[$d('名瀬', OperationStatusEnum::Skipped), $d('鹿児島', OperationStatusEnum::Delayed)], '途中の港に変更あり（条件付・遅延、抜港）'],
            '欠航と臨時便'           => [[$d('名瀬', OperationStatusEnum::Extra), $d('鹿児島', OperationStatusEnum::Cancelled)], '途中の港に変更あり（欠航、臨時便）'],
        ];
        foreach ($cases as $label => [$departures, $expected]) {
            $items = $this->collector->build([], $departures);
            $this->assertCount(1, $items, $label);
            $this->assertSame($expected, $items[0]->statusText(), $label);
        }
    }

    /** 臨時便の行（Extra）だけの日も通知の対象に入る（12-marue-extra-voyages US4） */
    public function testExtraOnlyDayIsCollected(): void
    {
        $items = $this->collector->build(
            [],
            [$this->departure($this->route, '2026-10-28', '那覇', OperationStatusEnum::Extra, '05:00', 'フェリー波之上')],
        );

        $this->assertCount(1, $items);
        $this->assertSame(OperationStatusEnum::Extra, $items[0]->ports[0]->status);
        $this->assertSame('臨時便あり', $items[0]->statusText());
    }

    /** 「状況」の文言：臨時便だけの日は、定期便に変更があるとは書かない。航路が通常運航で臨時便がある日は「スケジュール変更」（15-extra-voyage-badge） */
    public function testStatusTextForExtraPorts(): void
    {
        $extra = fn (string $port) => $this->departure($this->route, '2026-10-28', $port, OperationStatusEnum::Extra, '05:00', 'フェリー波之上');
        $cases = [
            '行なし・全部 Extra'       => [[], [$extra('那覇'), $extra('本部')], '臨時便あり'],
            '便なし・全部 Extra'       => [[$this->operation($this->route, '2026-10-28', OperationStatusEnum::NoService)], [$extra('那覇')], '臨時便あり'],
            '通常運航・全部 Extra'     => [[$this->operation($this->route, '2026-10-28', OperationStatusEnum::Operating)], [$extra('那覇')], 'スケジュール変更（臨時便あり）'],
            '欠航は今までどおり'       => [[$this->operation($this->route, '2026-10-28', OperationStatusEnum::Cancelled)], [$extra('那覇')], '欠航'],
            'Extra と条件付が混ざる'   => [[$this->operation($this->route, '2026-10-28', OperationStatusEnum::Operating)], [$extra('那覇'), $this->departure($this->route, '2026-10-28', '名瀬', OperationStatusEnum::Delayed)], 'スケジュール変更（途中の港に変更あり）'],
            '通常運航・Extra と欠航'   => [[$this->operation($this->route, '2026-10-28', OperationStatusEnum::Operating)], [$extra('那覇'), $this->departure($this->route, '2026-10-28', '名瀬', OperationStatusEnum::Cancelled)], 'スケジュール変更（途中の港に変更あり）'],
            '通常運航・Cancelled だけ' => [[$this->operation($this->route, '2026-10-28', OperationStatusEnum::Operating)], [$this->departure($this->route, '2026-10-28', '名瀬', OperationStatusEnum::Cancelled)], '通常運航（途中の港に変更あり）'],
            '行なし・Extra と欠航'     => [[], [$extra('那覇'), $this->departure($this->route, '2026-10-28', '名瀬', OperationStatusEnum::Cancelled)], '途中の港に変更あり（欠航、臨時便）'],
        ];

        foreach ($cases as $label => [$operations, $departures, $expected]) {
            $items = $this->collector->build($operations, $departures);
            $this->assertCount(1, $items, $label);
            $this->assertSame($expected, $items[0]->statusText(), $label);
        }
    }

    public function testNothingIrregularYieldsNoItems(): void
    {
        $items = $this->collector->build(
            [
                $this->operation($this->route, '2026-10-07', OperationStatusEnum::Operating),
                $this->operation($this->route, '2026-10-08', OperationStatusEnum::NoService),
            ],
            [
                $this->departure($this->route, '2026-10-07', '名瀬', OperationStatusEnum::Operating),
                $this->departure($this->route, '2026-10-07', '与論', null),
                $this->departure($this->route, '2026-10-07', '本部', OperationStatusEnum::NoService),
            ],
        );

        $this->assertSame([], $items);
    }

    public function testUnknownAndSuspendedLabels(): void
    {
        $other = $this->route(11, $this->company, RouteDirectionEnum::Up);
        $items = $this->collector->build([
            $this->operation($this->route, '2026-10-07', OperationStatusEnum::Unknown),
            $this->operation($other, '2026-10-07', OperationStatusEnum::Suspended),
        ], []);

        $this->assertSame(['不明', '運休'], array_map(static fn ($i) => $i->statusText(), $items));
    }

    public function testSortedByCompanyThenDateThenRoute(): void
    {
        $company2 = $this->company(2, 'B社');
        $route20  = $this->route(20, $company2, RouteDirectionEnum::Down);
        $route11  = $this->route(11, $this->company, RouteDirectionEnum::Up);

        $cancelled = OperationStatusEnum::Cancelled;
        $items     = $this->collector->build([
            $this->operation($route20, '2026-10-06', $cancelled),
            $this->operation($route11, '2026-10-08', $cancelled),
            $this->operation($this->route, '2026-10-08', $cancelled),
            $this->operation($this->route, '2026-10-07', $cancelled),
        ], []);

        $this->assertSame(
            ['1|2026-10-07|10', '1|2026-10-08|10', '1|2026-10-08|11', '2|2026-10-06|20'],
            array_map(static fn ($i) => sprintf('%d|%s|%d', $i->company->getId(), $i->date->format('Y-m-d'), $i->route->getId()), $items),
        );
    }

    public function testDirectionLabelFallsBackToRouteName(): void
    {
        $noDirection = $this->route(12, $this->company, null, '直行便');
        $items       = $this->collector->build([
            $this->operation($this->route, '2026-10-07', OperationStatusEnum::Cancelled),
            $this->operation($noDirection, '2026-10-07', OperationStatusEnum::Cancelled),
        ], []);

        $this->assertSame(['下り（那覇行き）', '直行便'], array_map(static fn ($i) => $i->directionLabel(), $items));
    }

    /** 方向の見出しは航路の終点から作る（20-amami-kaiun-route。奄美海運の下りは平土野行き） */
    public function testDirectionLabelUsesRouteDestination(): void
    {
        $down  = $this->route(13, $this->company, RouteDirectionEnum::Down)->setDestinationPort('平土野');
        $up    = $this->route(14, $this->company, RouteDirectionEnum::Up);
        $items = $this->collector->build([
            $this->operation($down, '2026-10-07', OperationStatusEnum::Cancelled),
            $this->operation($up, '2026-10-07', OperationStatusEnum::Cancelled),
        ], []);

        $this->assertSame(['下り（平土野行き）', '上り（鹿児島行き）'], array_map(static fn ($i) => $i->directionLabel(), $items));
    }
}
