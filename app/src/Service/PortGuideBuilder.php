<?php

namespace App\Service;

use App\Entity\FerryCompany;
use App\Entity\Port;
use App\Enum\RouteDirectionEnum;
use App\Repository\RouteStopRepository;
use App\View\ActiveRoute;
use App\View\PortGuide;
use App\View\PortNeighbor;

/**
 * 港のページの案内文の材料を、航路・寄港地・港のデータから作る（specs/22-port-search-ranking research R2〜R7）。
 * 港ごとの文を手で書かないので、航路や会社が変わっても事実と食い違わない（FR-005）。
 */
class PortGuideBuilder
{
    /**
     * @param list<ActiveRoute> $routes         RouteStopRepository::findActiveRoutes() の結果
     * @param list<Port>        $departurePorts 港のページがある港（出発港の一覧）
     */
    public function build(Port $port, array $routes, array $departurePorts): PortGuide
    {
        $portId         = (int) $port->getId();
        $own            = array_values(array_filter($routes, static fn (ActiveRoute $r) => self::indexOf($r, $portId) !== null));
        $boardingPlaces = $this->boardingPlaces($portId, $own);

        return new PortGuide(
            port: $port,
            destinations: $this->destinations($port, $own),
            companies: array_map(static fn (FerryCompany $c) => $c->getName(), $this->companies($own)),
            boardingPlaces: $boardingPlaces,
            aliases: $this->aliases($port, array_column($boardingPlaces, 'place')),
            neighbors: $this->neighbors($portId, $own, $departurePorts),
        );
    }

    /** 港の呼び名から島の名前を取る（「奄美大島（名瀬港）」→「奄美大島」。括弧が無ければ港の名前。research R3） */
    public static function islandName(Port $port): string
    {
        $displayName = $port->getDisplayName();
        $paren       = mb_strpos($displayName, '（');

        return $paren === false ? $displayName : mb_substr($displayName, 0, $paren);
    }

    /**
     * 方向ごとに、その港より寄港順があとの港を寄港順を崩さずにつなぎ、島の名前にまとめる（自分の島と重なりは除く）。
     *
     * @param list<ActiveRoute> $routes
     *
     * @return array<string, list<string>>
     */
    private function destinations(Port $port, array $routes): array
    {
        $portId = (int) $port->getId();
        /** @var array<string, list<list<Port>>> $sequences */
        $sequences = [];
        foreach ($routes as $route) {
            $after = \array_slice($route->ports, (int) self::indexOf($route, $portId) + 1);
            if ($after !== []) {
                $sequences[$route->direction->value][] = $after;
            }
        }

        $ownIsland = self::islandName($port);
        $result    = [];
        foreach (RouteDirectionEnum::cases() as $direction) {
            $list    = $sequences[$direction->value] ?? [];
            $islands = [];
            foreach (RouteStopRepository::mergeSequences($list) as $next) {
                $island = self::islandName($next);
                if ($island !== $ownIsland && !\in_array($island, $islands, true)) {
                    $islands[] = $island;
                }
            }
            if ($islands !== []) {
                $result[$direction->value] = $islands;
            }
        }

        return $result;
    }

    /**
     * @param list<ActiveRoute> $routes
     *
     * @return list<FerryCompany>
     */
    private function companies(array $routes): array
    {
        $companies = [];
        foreach ($routes as $route) {
            $companies[(int) $route->company->getId()] = $route->company;
        }
        ksort($companies);

        return array_values($companies);
    }

    /**
     * 乗り場 => 会社名の並び（乗り場の最初に出てきた順、会社は id の順）。
     *
     * @param list<ActiveRoute> $routes
     *
     * @return list<array{place: string, companies: list<string>}>
     */
    private function boardingPlaces(int $portId, array $routes): array
    {
        /** @var array<string, array<int, string>> $places */
        $places = [];
        foreach ($routes as $route) {
            $place = $route->boardingPlaces[$portId] ?? null;
            if ($place !== null) {
                $places[$place][(int) $route->company->getId()] = $route->company->getName();
            }
        }

        $result = [];
        foreach ($places as $place => $companies) {
            ksort($companies);
            $result[] = ['place' => (string) $place, 'companies' => array_values($companies)];
        }

        return $result;
    }

    /**
     * 別名のうち、港の名前・呼び名・乗り場の中にすでに含まれるものを除く（research R6・FR-003）。
     *
     * @param list<string> $boardingPlaces
     *
     * @return list<string>
     */
    private function aliases(Port $port, array $boardingPlaces): array
    {
        $shown  = [$port->getName(), $port->getDisplayName(), ...$boardingPlaces];
        $result = [];
        foreach ($port->getAliases() as $alias) {
            $alias = trim($alias);
            if ($alias === '' || \in_array($alias, $result, true)) {
                continue;
            }
            foreach ($shown as $text) {
                if (str_contains($text, $alias)) {
                    continue 2;
                }
            }
            $result[] = $alias;
        }

        return $result;
    }

    /**
     * 航路ごとのひとつ前・ひとつ先の港。その港が終点の航路は出さない（始発なら次だけ）。
     * 同じ (方向, 前, 次) は 1 つに、並びは 下り → 上り、同じ方向は route id の順（research R7）。
     *
     * @param list<ActiveRoute> $routes
     * @param list<Port>        $departurePorts
     *
     * @return list<PortNeighbor>
     */
    private function neighbors(int $portId, array $routes, array $departurePorts): array
    {
        $pageIds = array_map(static fn (Port $p) => (int) $p->getId(), $departurePorts);
        $result  = [];
        foreach (RouteDirectionEnum::cases() as $direction) {
            $seen = [];
            foreach ($routes as $route) {
                if ($route->direction !== $direction) {
                    continue;
                }
                $i = (int) self::indexOf($route, $portId);
                // 終点の航路は出さない（その港からその方向には出ないので、着く側の前の港だけを出すと紛らわしい）
                if ($i === \count($route->ports) - 1) {
                    continue;
                }
                $previous = $route->ports[$i - 1] ?? null;
                $next     = $route->ports[$i + 1] ?? null;
                // 前と次が同じ港になるデータでも 1 回だけ（spec の Edge Cases）
                if ($previous !== null && $next !== null && $previous->getId() === $next->getId()) {
                    $next = null;
                }
                if ($previous === null && $next === null) {
                    continue;
                }
                $key = ($previous?->getId() ?? 0) . '-' . ($next?->getId() ?? 0);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $result[]   = new PortNeighbor(
                    $direction,
                    $previous,
                    $next,
                    $previous !== null && \in_array((int) $previous->getId(), $pageIds, true),
                    $next !== null && \in_array((int) $next->getId(), $pageIds, true),
                );
            }
        }

        return $result;
    }

    private static function indexOf(ActiveRoute $route, int $portId): ?int
    {
        foreach ($route->ports as $i => $port) {
            if ((int) $port->getId() === $portId) {
                return $i;
            }
        }

        return null;
    }
}
