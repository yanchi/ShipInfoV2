# Implementation Plan: 抜港の行に時刻を出さない

**Branch**: `feat/skipped-no-times` | **Date**: 2026-12-20 | **Spec**: [spec.md](spec.md)

## Summary

`OperationStatusEnum::showsTimes()`（抜港だけ false）を足し、`PortBoardEntry::showsTimes()` から使う。便の1件分の部品（`status/_port_entry.html.twig`）と通知メールのテンプレート（`email/irregular_statuses.txt.twig`）で、時刻を出す条件に加える。データ・並び順・スクレイパーは変えない。

## Technical Context

**Language/Version**: PHP 8.3（Symfony 7.4 LTS + Twig）
**Storage**: 変更なし
**Testing**: PHPUnit（`OperationStatusEnumTest`・`PortBoardEntryTest`・`StatusControllerTest`・`IrregularStatusMailerTest`）
**Scale/Scope**: Enum 1 メソッド・View 1 メソッド・テンプレート 2 つ

## Constitution Check

| 原則 | 判定 | メモ |
|------|------|------|
| I. スクレイパー優先設計 | ✅ | スクレイパーは触らない（時刻を消すと出港済みの確定・便の見分けに響くため表示で隠す） |
| II. Webサイト優先（MVP） | ✅ | Twig + View のまま |
| III. データ品質保証 | ✅ | データは変えない |
| IV. Docker完結 | ✅ | 変化なし |
| V. フェーズごとのコミット | ✅ | 各フェーズでコミット |

## Project Structure

```text
app/src/Enum/OperationStatusEnum.php
app/src/View/PortBoardEntry.php
app/templates/status/_port_entry.html.twig
app/templates/email/irregular_statuses.txt.twig
app/tests/...
```
