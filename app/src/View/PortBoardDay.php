<?php

namespace App\View;

use App\Enum\DepartureDisplayStateEnum;
use App\Enum\OperationStatusEnum;
use App\Enum\RouteDirectionEnum;

final readonly class PortBoardDay
{
    /**
     * @param list<PortBoardDirection> $directions 下り → 上り
     */
    public function __construct(
        public \DateTimeImmutable $date,
        public array $directions,
    ) {
    }

    /**
     * その会社の便（発表済み・運航予定）がこの日にあるか。$direction を渡すとその方向だけを見る。
     * 航路単位の no_service（始発港を出る便が無い）でも、前日に始発港を出た便が今日途中の港を出ることがあるので、その判定に使う。
     */
    public function hasDeparturesOf(int $companyId, ?RouteDirectionEnum $direction = null): bool
    {
        foreach ($this->directions as $d) {
            if ($direction !== null && $d->direction !== $direction) {
                continue;
            }
            foreach ($d->rows as $row) {
                foreach ($row->entries as $entry) {
                    if ($entry->companyId === $companyId && $entry->isDeparture()) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * その会社の、その方向に、臨時便（状態が Extra）以外の便（発表済み・運航予定）があるか。始発港の行も見る。
     * 状態が分からない便（船名なしの行など）も数える。「臨時便しか無い日」の判定に使う（13-marix-extra-voyages FR-014）。
     */
    public function hasRegularDeparturesOf(int $companyId, RouteDirectionEnum $direction): bool
    {
        foreach ($this->directions as $d) {
            if ($d->direction !== $direction) {
                continue;
            }
            foreach ($d->rows as $row) {
                foreach ($row->entries as $entry) {
                    if ($entry->companyId === $companyId && $entry->isDeparture() && $entry->status !== OperationStatusEnum::Extra) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * その会社の、その方向の始発港（先頭の行）を除いた港を出る便（発表済み・運航予定）。
     *
     * 区切り（方向, 終点）に複数の会社の航路がまとまると、先頭の行がその会社の始発港とは限らない
     * （上り（鹿児島行き）の先頭は那覇で、奄美海運の始発港の平土野は途中に並ぶ）。それでも使い道
     * （航路単位が便なし＝その会社の始発港を出る便が無い日）では、始発港の行にその会社の便が無いので結果は変わらない。
     *
     * @return list<PortBoardEntry>
     */
    public function midwayDeparturesOf(int $companyId, RouteDirectionEnum $direction): array
    {
        $entries = [];
        foreach ($this->directions as $d) {
            if ($d->direction !== $direction) {
                continue;
            }
            foreach (\array_slice($d->rows, 1) as $row) {
                foreach ($row->entries as $entry) {
                    if ($entry->companyId === $companyId && $entry->isDeparture()) {
                        $entries[] = $entry;
                    }
                }
            }
        }

        return $entries;
    }

    /**
     * その会社の、その方向の臨時便（状態が Extra）のうち、出港時刻がいちばん早いもの。出港済みでも返す。
     * どれかの臨時便の行が「この港を出たあとに抜港あり」なら skipsPorts（「・抜港あり」。16-extra-skip-flag）。
     */
    public function firstExtraDepartureOf(int $companyId, RouteDirectionEnum $direction): ?PortBoardExtraDeparture
    {
        $first      = null;
        $skipsPorts = false;
        foreach ($this->directions as $d) {
            if ($d->direction !== $direction) {
                continue;
            }
            foreach ($d->rows as $row) {
                foreach ($row->entries as $entry) {
                    if (
                        $entry->companyId !== $companyId
                        || $entry->state !== DepartureDisplayStateEnum::Status
                        || $entry->status !== OperationStatusEnum::Extra
                        || $entry->departureAt === null
                    ) {
                        continue;
                    }
                    $skipsPorts = $skipsPorts || $entry->skipsPortsAfter;
                    if ($first === null || $entry->departureAt < $first['at']) {
                        $first = [
                            'port'    => $row->port->getName(),
                            'at'      => $entry->departureAt,
                            'arrival' => str_ends_with($d->sectionKey, '-extra') ? $d->arrivalPortName : null,
                        ];
                    }
                }
            }
        }

        return $first === null ? null : new PortBoardExtraDeparture($first['port'], $first['at'], $skipsPorts, $first['arrival']);
    }
}
