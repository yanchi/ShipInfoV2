<?php

namespace App\View;

use App\Enum\RouteDirectionEnum;

final readonly class PortBoardDirection
{
    /**
     * 区切り＝(方向, 終点の港)（specs/20-amami-kaiun-route research R7）。
     *
     * @param list<PortBoardRow> $rows       出発港の行（寄港順。終点は含まない）
     * @param string             $sectionKey 区切りのキー（{down|up}-{終点の港 id}）。行の id に使う。空なら方向だけ
     */
    public function __construct(
        public RouteDirectionEnum $direction,
        public string $arrivalPortName,
        public array $rows,
        public string $sectionKey = '',
    ) {
    }

    /** 見出し（「下り（那覇行き）」） */
    public function label(): string
    {
        return $this->direction->labelWithArrival($this->arrivalPortName);
    }

    /** 行の id・まとめに使うキー（sectionKey が無ければ方向） */
    public function key(): string
    {
        return $this->sectionKey !== '' ? $this->sectionKey : $this->direction->value;
    }

    /**
     * 同じ方向・終点・キーで、行だけ差し替えたもの
     *
     * @param list<PortBoardRow> $rows
     */
    public function withRows(array $rows): self
    {
        return new self($this->direction, $this->arrivalPortName, $rows, $this->sectionKey);
    }

    /**
     * 確認時刻を持つエントリーが全部同じ分（Y-m-d H:i）ならその時刻（最初のもの）。無いか違えば null。
     */
    public function commonCheckedAt(): ?\DateTimeInterface
    {
        $common = null;
        foreach ($this->rows as $row) {
            foreach ($row->entries as $entry) {
                if ($entry->checkedAt === null) {
                    continue;
                }
                if ($common === null) {
                    $common = $entry->checkedAt;
                } elseif ($entry->checkedAt->format('Y-m-d H:i') !== $common->format('Y-m-d H:i')) {
                    return null;
                }
            }
        }

        return $common;
    }
}
