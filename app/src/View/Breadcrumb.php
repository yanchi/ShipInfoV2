<?php

namespace App\View;

/**
 * パンくずの 1 段（specs/22-port-search-ranking research R8）。
 * 画面のパンくずと BreadcrumbList の JSON-LD は同じ配列から出す（FR-015・FR-018）。
 * url は canonical と同じ形の絶対 URL。current はいま見ているページ（画面ではリンクにしない）。
 */
final readonly class Breadcrumb
{
    public function __construct(
        public string $name,
        public string $url,
        public bool $current = false,
    ) {
    }
}
