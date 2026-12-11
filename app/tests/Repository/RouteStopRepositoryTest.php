<?php

namespace App\Tests\Repository;

use App\Entity\FerryCompany;
use App\Entity\Port;
use App\Entity\Route;
use App\Entity\RouteStop;
use App\Enum\RouteDirectionEnum;
use App\Repository\RouteStopRepository;
use App\View\ActiveRoute;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * 港ボードの区切り（specs/20-amami-kaiun-route research R7・contracts/board-display.md）。
 */
class RouteStopRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    /** @var list<int> */
    private array $companyIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        $conn = $this->em->getConnection();
        foreach ($this->companyIds as $id) {
            $conn->executeStatement('DELETE s FROM route_stops s JOIN routes r ON r.id = s.route_id WHERE r.ferry_company_id = ?', [$id]);
            $conn->executeStatement('DELETE FROM routes WHERE ferry_company_id = ?', [$id]);
            $conn->executeStatement('DELETE FROM ferry_companies WHERE id = ?', [$id]);
        }
        parent::tearDown();
    }

    /** 上り（鹿児島行き）：マルエーと奄美海運の寄港順を崩さずにつなぐ */
    public function testMergeSequencesKeepsEachOrder(): void
    {
        $p = $this->fakePorts(['那覇', '本部', '与論', '和泊', '亀徳', '名瀬', '平土野', '古仁屋', '喜界']);

        $merged = RouteStopRepository::mergeSequences([
            [$p['那覇'], $p['本部'], $p['与論'], $p['和泊'], $p['亀徳'], $p['名瀬']],
            [$p['平土野'], $p['古仁屋'], $p['名瀬'], $p['喜界']],
        ]);

        $this->assertSame(
            ['那覇', '本部', '与論', '和泊', '亀徳', '平土野', '古仁屋', '名瀬', '喜界'],
            array_map(static fn (Port $port) => $port->getName(), $merged),
        );
    }

    public function testMergeSequencesSameOrderIsUnchanged(): void
    {
        $p     = $this->fakePorts(['鹿児島', '名瀬', '亀徳']);
        $order = [$p['鹿児島'], $p['名瀬'], $p['亀徳']];

        $this->assertSame($order, RouteStopRepository::mergeSequences([$order, $order]));
    }

    /** 航路どうしで前後が逆（閉路）でも全部の港を1回ずつ出す。最初の航路の順を優先する */
    public function testMergeSequencesWithCycleUsesFirstSequence(): void
    {
        $p = $this->fakePorts(['A', 'B', 'C']);

        $merged = RouteStopRepository::mergeSequences([
            [$p['A'], $p['B'], $p['C']],
            [$p['C'], $p['B']],
        ]);

        $this->assertSame(['A', 'B', 'C'], array_map(static fn (Port $port) => $port->getName(), $merged));
    }

    /** (方向, 終点) で区切る。同じ方向でも終点が違えば別の区切り。乗り場は route id => 港 id */
    public function testFindBoardStopsSectionsByArrival(): void
    {
        [$marueDown, $marueUp] = $this->createCompany('区切りテスト本線', [
            'down' => ['鹿児島', '名瀬', '亀徳', '和泊', '与論', '本部', '那覇'],
            'up'   => ['那覇', '本部', '与論', '和泊', '亀徳', '名瀬', '鹿児島'],
        ]);
        [$amamiDown, $amamiUp] = $this->createCompany('区切りテスト支線', [
            'down' => ['鹿児島', '喜界', '名瀬', '古仁屋', '平土野'],
            'up'   => ['平土野', '古仁屋', '名瀬', '喜界', '鹿児島'],
        ], ['down' => ['鹿児島' => '鹿児島本港北埠頭']]);

        $sections = array_values(array_filter(
            static::getContainer()->get(RouteStopRepository::class)->findBoardStops(),
            static fn (array $s) => array_intersect($s['routeIds'], [$marueDown, $marueUp, $amamiDown, $amamiUp]) !== [],
        ));

        $summary = array_map(static fn (array $s) => [
            $s['direction'],
            $s['arrivalPort']->getName(),
            array_map(static fn (Port $p) => $p->getName(), $s['departurePorts']),
            $s['routeIds'],
        ], $sections);

        $this->assertSame([
            [RouteDirectionEnum::Down, '那覇', ['鹿児島', '名瀬', '亀徳', '和泊', '与論', '本部'], [$marueDown]],
            [RouteDirectionEnum::Down, '平土野', ['鹿児島', '喜界', '名瀬', '古仁屋'], [$amamiDown]],
            [RouteDirectionEnum::Up, '鹿児島', ['那覇', '本部', '与論', '和泊', '亀徳', '平土野', '古仁屋', '名瀬', '喜界'], [$marueUp, $amamiUp]],
        ], $summary);

        $kagoshima = $this->em->getRepository(Port::class)->findOneBy(['name' => '鹿児島']);
        $this->assertSame([$amamiDown => [$kagoshima->getId() => '鹿児島本港北埠頭']], $sections[1]['boardingPlaces']);
        $this->assertSame([], $sections[0]['boardingPlaces']);
    }

    /** 航路ごとの寄港順・会社・方向・乗り場（specs/22-port-search-ranking research R1） */
    public function testFindActiveRoutesReturnsStopsCompanyAndBoarding(): void
    {
        [$down, $up] = $this->createCompany('有効航路テスト', [
            'down' => ['鹿児島', '喜界', '名瀬'],
            'up'   => ['名瀬', '喜界', '鹿児島'],
        ], ['down' => ['鹿児島' => '鹿児島本港北埠頭']]);

        $routes = array_values(array_filter(
            static::getContainer()->get(RouteStopRepository::class)->findActiveRoutes(),
            static fn (ActiveRoute $r) => \in_array($r->routeId, [$down, $up], true),
        ));

        $this->assertCount(2, $routes);
        $this->assertSame([$down, $up], array_map(static fn (ActiveRoute $r) => $r->routeId, $routes));
        $this->assertSame(RouteDirectionEnum::Down, $routes[0]->direction);
        $this->assertSame(RouteDirectionEnum::Up, $routes[1]->direction);
        $this->assertSame('有効航路テスト', $routes[0]->company->getName());
        $this->assertSame(['鹿児島', '喜界', '名瀬'], array_map(static fn (Port $p) => $p->getName(), $routes[0]->ports));
        $kagoshima = $this->em->getRepository(Port::class)->findOneBy(['name' => '鹿児島']);
        $this->assertSame([$kagoshima->getId() => '鹿児島本港北埠頭'], $routes[0]->boardingPlaces);
        $this->assertSame([], $routes[1]->boardingPlaces);
    }

    /** 無効な航路・無効な会社・direction の無い航路・寄港地 1 つの航路は返さない */
    public function testFindActiveRoutesSkipsInactiveAndIncomplete(): void
    {
        $active = $this->createRoute('対象外テスト有効', true, true, RouteDirectionEnum::Down, ['鹿児島', '名瀬']);
        $ids    = [
            $this->createRoute('対象外テスト航路無効', true, false, RouteDirectionEnum::Down, ['鹿児島', '名瀬']),
            $this->createRoute('対象外テスト会社無効', false, true, RouteDirectionEnum::Down, ['鹿児島', '名瀬']),
            $this->createRoute('対象外テスト方向なし', true, true, null, ['鹿児島', '名瀬']),
            $this->createRoute('対象外テスト寄港地1つ', true, true, RouteDirectionEnum::Down, ['鹿児島']),
        ];

        $found = array_map(
            static fn (ActiveRoute $r) => $r->routeId,
            static::getContainer()->get(RouteStopRepository::class)->findActiveRoutes(),
        );

        $this->assertContains($active, $found);
        foreach ($ids as $id) {
            $this->assertNotContains($id, $found);
        }
    }

    /**
     * @param list<string> $portNames
     */
    private function createRoute(string $name, bool $companyActive, bool $routeActive, ?RouteDirectionEnum $direction, array $portNames): int
    {
        $company = (new FerryCompany())->setName($name)->setActive($companyActive);
        $this->em->persist($company);
        $route = (new Route())
            ->setFerryCompany($company)
            ->setName($name)
            ->setDestinationPort(end($portNames) ?: null)
            ->setDirection($direction)
            ->setActive($routeActive);
        $this->em->persist($route);
        foreach ($portNames as $i => $portName) {
            $port = $this->em->getRepository(Port::class)->findOneBy(['name' => $portName]);
            $this->assertNotNull($port);
            $this->em->persist((new RouteStop())->setRoute($route)->setPort($port)->setStopOrder($i + 1));
        }
        $this->em->flush();
        $this->companyIds[] = (int) $company->getId();
        $id                 = (int) $route->getId();
        $this->em->clear();

        return $id;
    }

    /**
     * @param array<string, list<string>>          $stops
     * @param array<string, array<string, string>> $boarding 方向 => 港名 => 乗り場
     *
     * @return array{0: int, 1: int} [下りの route id, 上りの route id]
     */
    private function createCompany(string $name, array $stops, array $boarding = []): array
    {
        $company = (new FerryCompany())->setName($name)->setActive(true);
        $this->em->persist($company);
        $routes = [];
        foreach (['down' => RouteDirectionEnum::Down, 'up' => RouteDirectionEnum::Up] as $key => $direction) {
            $route = (new Route())
                ->setFerryCompany($company)
                ->setName("{$name} {$key}")
                ->setDestinationPort(end($stops[$key]) ?: null)
                ->setDirection($direction)
                ->setActive(true);
            $this->em->persist($route);
            foreach ($stops[$key] as $i => $portName) {
                $port = $this->em->getRepository(Port::class)->findOneBy(['name' => $portName]);
                $this->assertNotNull($port, "ports に {$portName} がありません（マイグレーションを確認）");
                $this->em->persist((new RouteStop())
                    ->setRoute($route)
                    ->setPort($port)
                    ->setStopOrder($i + 1)
                    ->setBoardingPlace($boarding[$key][$portName] ?? null));
            }
            $routes[] = $route;
        }
        $this->em->flush();
        $this->companyIds[] = (int) $company->getId();
        $ids                = [(int) $routes[0]->getId(), (int) $routes[1]->getId()];
        $this->em->clear();

        return $ids;
    }

    /**
     * @param list<string> $names
     *
     * @return array<string, Port>
     */
    private function fakePorts(array $names): array
    {
        $ports = [];
        foreach ($names as $i => $name) {
            $port = (new Port())->setName($name);
            (new \ReflectionProperty($port, 'id'))->setValue($port, $i + 1);
            $ports[$name] = $port;
        }

        return $ports;
    }
}
