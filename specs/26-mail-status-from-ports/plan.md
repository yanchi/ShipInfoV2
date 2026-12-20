# Implementation Plan: 通知メールの「状況」を、航路単位の行が無い日は港の状態から作る

**Branch**: `feat/mail-status-from-ports` | **Date**: 2026-12-20 | **Spec**: [spec.md](spec.md)

## Summary

`IrregularService::statusText()` の最後の分岐（行なし・便なし）を、港の状態から作る `statusTextFromPorts()` に置き換える。全港の判定は `Route::getStops()`（stopOrder 順。終点を除く）の港名と、載っている港名で比べる。データ・スクレイパー・サイトは変えない。

## Technical Context

**Language/Version**: PHP 8.3（Symfony 7.4 LTS）
**Storage**: 変更なし
**Testing**: PHPUnit（`IrregularServiceCollectorTest`）
**Scale/Scope**: View 1 クラス

## Constitution Check

| 原則 | 判定 | メモ |
|------|------|------|
| I〜IV | ✅ | メールの文言だけ |
| V. フェーズごとのコミット | ✅ | 各フェーズでコミット |
