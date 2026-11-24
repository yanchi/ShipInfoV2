<?php

namespace App\Enum;

enum RouteDirectionEnum: string
{
    case Down = 'down';
    case Up   = 'up';

    /** 方向だけ（「下り」「上り」）。終点は区切り（PortBoardDirection::label()）や航路から付ける */
    public function label(): string
    {
        return match ($this) {
            self::Down => '下り',
            self::Up   => '上り',
        };
    }

    /** 「下り（那覇行き）」の形。終点が分からなければ方向だけ */
    public function labelWithArrival(?string $arrivalPortName): string
    {
        $arrivalPortName = trim((string) $arrivalPortName);

        return $arrivalPortName === '' ? $this->label() : sprintf('%s（%s行き）', $this->label(), $arrivalPortName);
    }
}
