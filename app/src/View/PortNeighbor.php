<?php

namespace App\View;

use App\Entity\Port;
use App\Enum\RouteDirectionEnum;

/**
 * 港のページの「同じ航路のひとつ前・ひとつ先の港」（specs/22-port-search-ranking research R7）。
 * *HasPage は、その港に港のページがある（出発港の一覧にある）か。
 */
final readonly class PortNeighbor
{
    public function __construct(
        public RouteDirectionEnum $direction,
        public ?Port $previous,
        public ?Port $next,
        public bool $previousHasPage,
        public bool $nextHasPage,
    ) {
    }
}
