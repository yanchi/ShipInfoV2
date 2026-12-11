<?php

namespace App\View;

use App\Entity\FerryCompany;
use App\Entity\Port;
use App\Enum\RouteDirectionEnum;

/**
 * 有効な航路 1 本の寄港順と乗り場。`RouteStopRepository::findActiveRoutes()` の 1 要素
 * （specs/22-port-search-ranking data-model.md）。
 */
final readonly class ActiveRoute
{
    /**
     * @param list<Port>         $ports          寄港順の港（始発〜終点）
     * @param array<int, string> $boardingPlaces 港 id => 乗り場（値がある寄港地だけ）
     */
    public function __construct(
        public int $routeId,
        public RouteDirectionEnum $direction,
        public FerryCompany $company,
        public array $ports,
        public array $boardingPlaces,
    ) {
    }
}
