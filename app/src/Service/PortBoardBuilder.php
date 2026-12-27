<?php

namespace App\Service;

use App\Entity\DepartureStatus;
use App\Entity\Port;
use App\Enum\DepartureDisplayStateEnum;
use App\Enum\OperationStatusEnum;
use App\Enum\RouteDirectionEnum;
use App\View\PortBoard;
use App\View\PortBoardDay;
use App\View\PortBoardDirection;
use App\View\PortBoardEntry;
use App\View\PortBoardRow;

/**
 * 港別ページの組み立て（data-model.md の合成ルール1〜5、FR-010・018・019・021）。
 *
 * DB には依存しない。日付 × 区切り（方向, 終点の港）× 出発港ごとに、全社分の departure_statuses を1行にまとめる。
 *
 * 1. その (date, 区切り, port) の行を全社分集める（行の航路が区切りの routeIds に入っているもの）
 * 2. no_service 以外（status が null の運航予定を含む）の行を、それぞれ1エントリにする
 * 3. 他社運航の目印（operatedByCompany）がある no_service 行があり、その会社の便のエントリが 2 に無ければ、その会社のエントリを作る
 *    （今日以前 → 情報なし、明日以降 → 運航予定。運航予定は時刻がまだ無いので timePending を立てる。21-operator-time-note）
 *    2 に別の会社（奄美海運など）の便があっても作る。同じ区切りに3社が並ぶ名瀬の上りで、目印の会社が消えないように
 * 4. まだ0件で no_service 行があれば「便なし」
 * 5. 行が1件も無ければ「情報なし」
 */
class PortBoardBuilder
{
    /** 港別ページ・トップのボードと通知メールで見る日数（今日〜3日先） */
    public const DAYS = 4;

    /**
     * @param list<array{direction: RouteDirectionEnum, departurePorts: list<Port>, arrivalPort: Port, routeIds: list<int>, boardingPlaces: array<int, array<int, string>>}> $boardStops
     * @param list<DepartureStatus> $statuses
     */
    public function build(array $boardStops, array $statuses, \DateTimeImmutable $today, int $days): PortBoard
    {
        $today = $today->setTime(0, 0);

        // 航路 → 区切りのキー（区切り＝(方向, 終点の港)。specs/20-amami-kaiun-route research R7）と乗り場
        /** @var array<int, string> $sectionOf */
        $sectionOf = [];
        /** @var array<int, array<int, string>> $boardingPlaces */
        $boardingPlaces = [];
        foreach ($boardStops as $stops) {
            foreach ($stops['routeIds'] as $routeId) {
                $sectionOf[$routeId] = $this->sectionKey($stops['direction'], $stops['arrivalPort']);
            }
            $boardingPlaces += $stops['boardingPlaces'];
        }

        /** @var array<string, list<DepartureStatus>> $grouped */
        $grouped = [];

        /** @var array<string, array<string, array{direction: RouteDirectionEnum, arrival: Port, ports: array<int, Port>}>> $additional */
        $additional = [];
        foreach ($statuses as $status) {
            $section = $sectionOf[(int) $status->getRoute()?->getId()] ?? null;
            if ($section === null) {
                continue; // 区切りに入っていない航路（direction が無い・無効など）
            }
            $day       = $status->getDepartureDate()->format('Y-m-d');
            $port      = $status->getPort();
            $arrival   = $status->getActualArrivalPort();
            $direction = $status->getRoute()?->getDirection();
            if ($arrival !== null && $direction !== null && $section !== $this->sectionKey($direction, $arrival)) {
                // 定期航路の終点とは異なる臨時便。実際に出る日・港だけ独立した区切りにする。
                $section                                                   = $this->sectionKey($direction, $arrival) . '-extra';
                $additional[$day][$section]['direction']                   = $direction;
                $additional[$day][$section]['arrival']                     = $arrival;
                $additional[$day][$section]['ports'][(int) $port->getId()] = $port;
            }
            $key             = $this->key($day, $section, (int) $port->getId());
            $grouped[$key][] = $status;
        }

        $boardDays = [];
        for ($i = 0; $i < $days; ++$i) {
            $date       = $today->modify("+{$i} days");
            $directions = [];
            foreach ($boardStops as $stops) {
                $section = $this->sectionKey($stops['direction'], $stops['arrivalPort']);
                $rows    = [];
                foreach ($stops['departurePorts'] as $port) {
                    $key    = $this->key($date->format('Y-m-d'), $section, (int) $port->getId());
                    $rows[] = new PortBoardRow($port, $this->entries($grouped[$key] ?? [], $date, $today, $boardingPlaces));
                }
                $directions[] = new PortBoardDirection($stops['direction'], $stops['arrivalPort']->getName(), $rows, $section);
            }
            foreach ($additional[$date->format('Y-m-d')] ?? [] as $section => $specialStops) {
                $rows = [];
                foreach ($specialStops['ports'] as $port) {
                    $key    = $this->key($date->format('Y-m-d'), $section, (int) $port->getId());
                    $rows[] = new PortBoardRow($port, $this->entries($grouped[$key], $date, $today, $boardingPlaces));
                }
                $directions[] = new PortBoardDirection($specialStops['direction'], $specialStops['arrival']->getName(), $rows, $section);
            }
            $boardDays[] = new PortBoardDay($date, $directions);
        }

        return new PortBoard($boardDays);
    }

    /**
     * @param list<DepartureStatus>          $statuses
     * @param array<int, array<int, string>> $boardingPlaces route id => 港 id => 乗り場
     *
     * @return list<PortBoardEntry>
     */
    private function entries(array $statuses, \DateTimeImmutable $date, \DateTimeImmutable $today, array $boardingPlaces = []): array
    {
        // ルール2: 便がある行（運航予定を含む）
        $services = array_values(array_filter(
            $statuses,
            static fn (DepartureStatus $s) => $s->getStatus() !== OperationStatusEnum::NoService,
        ));
        $entries = [];
        if ($services !== []) {
            usort($services, static function (DepartureStatus $a, DepartureStatus $b): int {
                return [$a->getScheduledDepartureAt()?->format('Y-m-d H:i:s') ?? '9999', $a->getRoute()->getFerryCompany()->getId()]
                    <=> [$b->getScheduledDepartureAt()?->format('Y-m-d H:i:s') ?? '9999', $b->getRoute()->getFerryCompany()->getId()];
            });

            $entries = array_map(static fn (DepartureStatus $s) => new PortBoardEntry(
                state: $s->getStatus() === null ? DepartureDisplayStateEnum::Scheduled : DepartureDisplayStateEnum::Status,
                status: $s->getStatus(),
                companyName: $s->getRoute()->getFerryCompany()->getName(),
                shipName: $s->getShipName() !== '' ? $s->getShipName() : null,
                departureAt: $s->getScheduledDepartureAt(),
                arrivalAt: $s->getScheduledArrivalAt(),
                detail: $s->getStatusDetail(),
                checkedAt: $s->getCheckedAt(),
                companyId: $s->getRoute()->getFerryCompany()->getId(),
                skipsPortsAfter: $s->isSkipsPortsAfter(),
                boardingPlace: $boardingPlaces[(int) $s->getRoute()->getId()][(int) $s->getPort()->getId()] ?? null,
            ), $services);
        }

        // ルール3: 他社運航と分かっていて、その会社の便がまだ無い。
        // 別の会社の便（2 のエントリ）があっても出す（同じ区切りに奄美海運の便がある名瀬の上りなど）。時刻が無いので最後に並べる
        $companiesWithService = array_map(
            static fn (DepartureStatus $s) => (int) $s->getRoute()->getFerryCompany()->getId(),
            $services,
        );
        foreach ($statuses as $s) {
            $operator = $s->getOperatedByCompany();
            // 無効にした会社は「〇〇／運航予定」として出さない（トップ・/ports の対象外なので）
            if ($operator === null || !$operator->isActive() || \in_array((int) $operator->getId(), $companiesWithService, true)) {
                continue;
            }
            $companiesWithService[] = (int) $operator->getId();

            $entries[] = new PortBoardEntry(
                state: $date <= $today ? DepartureDisplayStateEnum::NoInfo : DepartureDisplayStateEnum::Scheduled,
                companyName: $operator->getName(),
                checkedAt: $s->getCheckedAt(),
                companyId: $operator->getId(),
                // 運航会社の行がまだ無い（発表は前日ごろ）。推測の時刻は出さず、テンプレートで一言を出す
                timePending: $date > $today,
            );
        }
        if ($entries !== []) {
            return $entries;
        }

        // ルール4: 全社 no_service
        if ($statuses !== []) {
            $checkedAt = max(array_map(static fn (DepartureStatus $s) => $s->getCheckedAt(), $statuses));

            return [new PortBoardEntry(state: DepartureDisplayStateEnum::NoService, checkedAt: $checkedAt)];
        }

        // ルール5: 行が無い
        return [new PortBoardEntry(state: DepartureDisplayStateEnum::NoInfo)];
    }

    private function key(string $date, string $section, int $portId): string
    {
        return $date . '|' . $section . '|' . $portId;
    }

    /** 区切りのキー（{down|up}-{終点の港 id}） */
    private function sectionKey(RouteDirectionEnum $direction, Port $arrivalPort): string
    {
        return $direction->value . '-' . $arrivalPort->getId();
    }
}
