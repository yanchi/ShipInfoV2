<?php

namespace App\View;

use App\Entity\Port;

/**
 * 港のページの案内文の材料（specs/22-port-search-ranking data-model.md・contracts/port-page.md）。
 * 文の組み立ては status/_port_guide.html.twig で行う。
 */
final readonly class PortGuide
{
    /**
     * @param array<string, list<string>>                              $destinations   方向の値（down・up）=> 行き先の島の名前（寄港順）
     * @param list<string>                                             $companies      寄る会社の名前（会社 id の順）
     * @param list<array{place: string, companies: list<string>}> $boardingPlaces 乗り場ごとの会社
     * @param list<string>                                             $aliases        画面に出す別名
     * @param list<PortNeighbor>                                       $neighbors      同じ航路の前後の港
     */
    public function __construct(
        public Port $port,
        public array $destinations,
        public array $companies,
        public array $boardingPlaces,
        public array $aliases,
        public array $neighbors = [],
    ) {
    }

    /**
     * 下り・上りの行き先の島を合わせて重なりなく（説明文用。FR-006）。
     *
     * @return list<string>
     */
    public function allDestinations(): array
    {
        return array_values(array_unique(array_merge(...array_values($this->destinations))));
    }

    /** 乗り場が 1 つで、寄る会社すべてがそこから出る（会社名を省いてよい） */
    public function hasSingleSharedBoardingPlace(): bool
    {
        return \count($this->boardingPlaces) === 1 && $this->boardingPlaces[0]['companies'] === $this->companies;
    }
}
