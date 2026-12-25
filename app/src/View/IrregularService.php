<?php

namespace App\View;

use App\Entity\FerryCompany;
use App\Entity\OperationStatus;
use App\Entity\Route;
use App\Enum\OperationStatusEnum;

/**
 * 通知メールの1件。(航路, 日付) ごとに、航路×日付の状態と通常運航以外の港をまとめたもの。
 */
final readonly class IrregularService
{
    /** 「途中の港に変更あり（…）」に並べる順（重いものから） */
    private const array ORDER = [
        'cancelled'  => 0,
        'suspended'  => 1,
        'delayed'    => 2,
        'skipped'    => 3,
        'extra'      => 4,
        'unknown'    => 5,
        'operating'  => 6,
        'no_service' => 7,
    ];

    /**
     * @param list<IrregularPort> $ports 出港予定時刻順（時刻なしは最後）
     */
    public function __construct(
        public FerryCompany $company,
        public Route $route,
        public \DateTimeImmutable $date,
        public ?OperationStatus $routeStatus,
        public array $ports,
        public ?string $actualArrivalPortName = null,
    ) {
    }

    /** 航路×日付の状態が通常運航以外か */
    public function isRouteIrregular(): bool
    {
        return $this->routeStatus !== null && $this->routeStatus->getStatus()->isIrregular();
    }

    public function directionLabel(): string
    {
        return $this->route->getDirection()?->labelWithArrival($this->actualArrivalPortName ?? $this->route->getDestinationPort()) ?? $this->route->getName();
    }

    public function statusText(): string
    {
        if ($this->routeStatus !== null && $this->isRouteIrregular()) {
            return $this->routeStatus->getStatus()->label();
        }

        $operating = $this->routeStatus?->getStatus() === OperationStatusEnum::Operating;

        $hasExtra    = false;
        $hasNonExtra = false;
        foreach ($this->ports as $port) {
            if ($port->status === OperationStatusEnum::Extra) {
                $hasExtra = true;
            } else {
                $hasNonExtra = true;
            }
        }

        // 航路が通常運航で臨時便がある日は、通常運航と書かずトップのバッジと同じ「スケジュール変更」にする（15-extra-voyage-badge）。
        // 条件はトップと同じではない：航路×日付が便なし・行なしの日は、途中の港の定期便が分からないので変えない（research R4）
        $head = $operating && $hasExtra ? 'スケジュール変更' : OperationStatusEnum::Operating->label();

        // 臨時便だけの日は、定期便に変更があるとは書かない（臨時便まるごとを「途中の港の変更」と読まれないため）
        if ($hasExtra && !$hasNonExtra) {
            return $operating ? $head . '（臨時便あり）' : '臨時便あり';
        }

        if ($operating) {
            return $head . '（途中の港に変更あり）';
        }

        return $this->statusTextFromPorts();
    }

    /**
     * 航路×日付の行が無い・便なしの日（明日以降、前日に始発港を出た便が途中の港を出る日）は、港の状態から作る（26-mail-status-from-ports）。
     * 航路の出発港（終点を除く寄港地）が全部載っていて全部同じ状態ならその状態、それ以外は「途中の港に変更あり（状態、状態）」
     */
    private function statusTextFromPorts(): string
    {
        $statuses = [];
        foreach ($this->ports as $port) {
            $statuses[$port->status->value] = $port->status;
        }
        usort($statuses, static fn (OperationStatusEnum $a, OperationStatusEnum $b): int => self::ORDER[$a->value] <=> self::ORDER[$b->value]);

        if (\count($statuses) === 1 && $statuses[0] !== OperationStatusEnum::Extra && $this->coversAllDeparturePorts()) {
            return $statuses[0]->label();
        }

        return '途中の港に変更あり（' . implode('、', array_map(static fn (OperationStatusEnum $s): string => $s->label(), $statuses)) . '）';
    }

    /** 航路の出発港（寄港地のうち終点を除く）が全部、載っている港にあるか。寄港地が無ければ false */
    private function coversAllDeparturePorts(): bool
    {
        $stops = $this->route->getStops()->toArray();
        array_pop($stops);
        if ($stops === []) {
            return false;
        }
        $listed = array_map(static fn (IrregularPort $p): string => $p->portName, $this->ports);
        foreach ($stops as $stop) {
            if (!\in_array($stop->getPort()?->getName(), $listed, true)) {
                return false;
            }
        }

        return true;
    }

    /** 航路×日付が通常運航以外のときの備考 */
    public function detail(): ?string
    {
        if (!$this->isRouteIrregular()) {
            return null;
        }

        $detail = trim((string) $this->routeStatus?->getStatusDetail());

        return $detail === '' ? null : $detail;
    }
}
