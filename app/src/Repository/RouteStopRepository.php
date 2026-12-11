<?php

namespace App\Repository;

use App\Entity\FerryCompany;
use App\Entity\Port;
use App\Entity\RouteStop;
use App\Enum\RouteDirectionEnum;
use App\View\ActiveRoute;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RouteStop>
 */
class RouteStopRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RouteStop::class);
    }

    /**
     * 港ボードの区切り（specs/20-amami-kaiun-route research R7）。
     *
     * 有効な航路を (方向, 終点の港) でまとめ、区切りごとに出発港（終点を除く）を返す。同じ区切りの航路が
     * 2本以上あれば、それぞれの寄港順を崩さないように出発港をつなぐ（トポロジカル順。どちらが先でもよい港は、
     * route.id の小さい航路で先に出てくる港を先にする）。
     * 区切りの順は 下り → 上り、同じ方向の中は区切りに入る一番小さい route.id の順。
     * direction が null の航路と、無効な航路・無効な会社の航路は対象外。
     * routeIds はその区切りの航路、boardingPlaces は route id => 港 id => 乗り場（値がある寄港地だけ）。
     *
     * $routes を渡せばそれを使い、渡さなければ中で findActiveRoutes() を呼ぶ（港のページで航路のクエリを 1 回にするため。
     * specs/22-port-search-ranking research R1）。
     *
     * @param list<ActiveRoute>|null $routes
     *
     * @return list<array{direction: RouteDirectionEnum, departurePorts: list<Port>, arrivalPort: Port, routeIds: list<int>, boardingPlaces: array<int, array<int, string>>}>
     */
    public function findBoardStops(?array $routes = null): array
    {
        /** @var array<string, array{direction: RouteDirectionEnum, arrivalPort: Port, sequences: list<list<Port>>, routeIds: list<int>, boardingPlaces: array<int, array<int, string>>}> $sections */
        $sections = [];
        foreach ($routes ?? $this->findActiveRoutes() as $route) {
            $ports   = $route->ports;
            $arrival = array_pop($ports);
            $key     = $route->direction->value . '-' . $arrival->getId();
            $sections[$key] ??= [
                'direction'      => $route->direction,
                'arrivalPort'    => $arrival,
                'sequences'      => [],
                'routeIds'       => [],
                'boardingPlaces' => [],
            ];
            $sections[$key]['sequences'][] = $ports;
            $sections[$key]['routeIds'][]  = $route->routeId;
            if ($route->boardingPlaces !== []) {
                $sections[$key]['boardingPlaces'][$route->routeId] = $route->boardingPlaces;
            }
        }

        $result = [];
        foreach (RouteDirectionEnum::cases() as $direction) {
            foreach ($sections as $section) {
                if ($section['direction'] !== $direction) {
                    continue;
                }
                $result[] = [
                    'direction'      => $direction,
                    'departurePorts' => self::mergeSequences($section['sequences']),
                    'arrivalPort'    => $section['arrivalPort'],
                    'routeIds'       => $section['routeIds'],
                    'boardingPlaces' => $section['boardingPlaces'],
                ];
            }
        }

        return $result;
    }

    /**
     * 有効な航路・有効な会社の、direction のある航路ごとの寄港順・会社・乗り場（specs/22-port-search-ranking research R1）。
     * 並びは route.id の順。寄港地が 2 つ未満の航路は返さない。
     *
     * @return list<ActiveRoute>
     */
    public function findActiveRoutes(): array
    {
        /** @var RouteStop[] $stops */
        $stops = $this->createQueryBuilder('s')
            ->select('s', 'r', 'p', 'fc')
            ->join('s.route', 'r')
            ->join('r.ferryCompany', 'fc')
            ->join('s.port', 'p')
            ->where('r.active = :active')
            ->andWhere('fc.active = :active')
            ->andWhere('r.direction IS NOT NULL')
            ->setParameter('active', true)
            ->orderBy('r.id', 'ASC')
            ->addOrderBy('s.stopOrder', 'ASC')
            ->getQuery()
            ->getResult();

        /** @var array<int, array{direction: RouteDirectionEnum, company: FerryCompany, ports: list<Port>, boarding: array<int, string>}> $routes */
        $routes = [];
        foreach ($stops as $stop) {
            $route     = $stop->getRoute();
            $port      = $stop->getPort();
            $direction = $route?->getDirection();
            $company   = $route?->getFerryCompany();
            if ($route === null || $port === null || $direction === null || $company === null) {
                continue;
            }
            $routeId = (int) $route->getId();
            $routes[$routeId] ??= ['direction' => $direction, 'company' => $company, 'ports' => [], 'boarding' => []];
            $routes[$routeId]['ports'][] = $port;
            $boardingPlace               = $stop->getBoardingPlace();
            if ($boardingPlace !== null) {
                $routes[$routeId]['boarding'][(int) $port->getId()] = $boardingPlace;
            }
        }

        $result = [];
        foreach ($routes as $routeId => $route) {
            if (\count($route['ports']) < 2) {
                continue;
            }
            $result[] = new ActiveRoute($routeId, $route['direction'], $route['company'], $route['ports'], $route['boarding']);
        }

        return $result;
    }

    /**
     * 寄港順の並び（航路ごと）を、どの並びの前後も崩さないように1本につなぐ（トポロジカル順）。
     * 先に出せる港が複数あれば、最初の並びで先に出てくる港から。並びどうしで前後が逆（閉路）なら、
     * 残りのうち最初の並びで先に出てくる港から出す。
     *
     * @param list<list<Port>> $sequences
     *
     * @return list<Port>
     */
    public static function mergeSequences(array $sequences): array
    {
        /** @var array<int, Port> $ports */
        $ports = [];
        /** @var array<int, int> $rank 港 id => 最初に出てきた順 */
        $rank = [];
        /** @var array<int, array<int, true>> $edges */
        $edges = [];
        /** @var array<int, int> $inDegree */
        $inDegree = [];
        foreach ($sequences as $sequence) {
            foreach ($sequence as $port) {
                $id = (int) $port->getId();
                if (!isset($ports[$id])) {
                    $ports[$id]    = $port;
                    $rank[$id]     = \count($rank);
                    $edges[$id]    = [];
                    $inDegree[$id] = 0;
                }
            }
            for ($i = 0, $n = \count($sequence) - 1; $i < $n; ++$i) {
                $from = (int) $sequence[$i]->getId();
                $to   = (int) $sequence[$i + 1]->getId();
                if ($from !== $to && !isset($edges[$from][$to])) {
                    $edges[$from][$to] = true;
                    ++$inDegree[$to];
                }
            }
        }

        $result = [];
        while ($inDegree !== []) {
            $ready      = array_keys(array_filter($inDegree, static fn (int $d) => $d === 0));
            $candidates = $ready !== [] ? $ready : array_keys($inDegree);
            usort($candidates, static fn (int $a, int $b) => $rank[$a] <=> $rank[$b]);
            $id = $candidates[0];
            unset($inDegree[$id]);
            $result[] = $ports[$id];
            foreach (array_keys($edges[$id]) as $to) {
                if (isset($inDegree[$to])) {
                    --$inDegree[$to];
                }
            }
        }

        return $result;
    }
}
