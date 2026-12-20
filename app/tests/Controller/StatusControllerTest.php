<?php

namespace App\Tests\Controller;

use App\Entity\DepartureStatus;
use App\Entity\FerryCompany;
use App\Entity\OperationStatus;
use App\Entity\Port;
use App\Entity\Route;
use App\Entity\RouteStop;
use App\Enum\OperationStatusEnum;
use App\Enum\RouteDirectionEnum;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserCookie;
use Symfony\Component\DomCrawler\Crawler;

class StatusControllerTest extends WebTestCase
{
    /** ブラウザが同じサイトのフォームから送るときに付けるヘッダー（stateless の CSRF トークンの確認に使われる） */
    private const SAME_ORIGIN = ['HTTP_SEC_FETCH_SITE' => 'same-origin'];

    private KernelBrowser $client;

    /** @var int[] テスト内で作成した会社ID（tearDown で関連データごと削除する） */
    private array $createdCompanyIds = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    protected function tearDown(): void
    {
        if ($this->createdCompanyIds !== []) {
            // リクエスト後に EntityManager がリセットされている可能性があるため、
            // 管理対象エンティティではなく ID 指定の DQL で消す
            $em = $this->entityManager();
            // routes を参照している departure_statuses・route_stops を先に消す
            $em->createQuery('DELETE FROM App\Entity\DepartureStatus d WHERE d.route IN (SELECT r.id FROM App\Entity\Route r WHERE r.ferryCompany IN (:ids)) OR d.operatedByCompany IN (:ids)')
                ->setParameter('ids', $this->createdCompanyIds)
                ->execute();
            $em->createQuery('DELETE FROM App\Entity\RouteStop s WHERE s.route IN (SELECT r.id FROM App\Entity\Route r WHERE r.ferryCompany IN (:ids))')
                ->setParameter('ids', $this->createdCompanyIds)
                ->execute();
            $em->createQuery('DELETE FROM App\Entity\OperationStatus s WHERE s.route IN (SELECT r.id FROM App\Entity\Route r WHERE r.ferryCompany IN (:ids))')
                ->setParameter('ids', $this->createdCompanyIds)
                ->execute();
            $em->createQuery('DELETE FROM App\Entity\Route r WHERE r.ferryCompany IN (:ids)')
                ->setParameter('ids', $this->createdCompanyIds)
                ->execute();
            $em->createQuery('DELETE FROM App\Entity\FerryCompany c WHERE c.id IN (:ids)')
                ->setParameter('ids', $this->createdCompanyIds)
                ->execute();
            $this->createdCompanyIds = [];
        }

        parent::tearDown();
    }

    public function testIndexReturns200(): void
    {
        $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('body');
    }

    public function testIndexContainsTitle(): void
    {
        $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', '現在の運航状況');
    }

    public function testIndexRendersCompanyGrid(): void
    {
        $this->createCompanyWithRoute();

        $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.row.row-cols-1.row-cols-md-2.row-cols-lg-3');
    }

    public function testCompanyCardsAreGridColumns(): void
    {
        $this->createCompanyWithRoute();

        $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.row > .col > .card.h-100');
    }

    /**
     * レイアウト変更によるデグレード検知（FR-005）。
     * カード内部の会社名リンク・公式サイトリンク・航路一覧・ステータスバッジが残っていること。
     */
    public function testIndexKeepsCardContent(): void
    {
        $this->createCompanyWithRoute();

        $crawler = $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $card = $this->findCard($crawler, 'グリッドテスト会社');
        $this->assertCount(1, $card->filter('.card-header a[href^="/company/"]'));
        $this->assertCount(1, $card->filter('.card-header a[target="_blank"][rel="noopener noreferrer"]'));
        $this->assertStringContainsString('グリッドテスト航路', $card->filter('.list-group')->text());
        $this->assertCount(1, $card->filter('.list-group .list-group-item .status-badge--operating'));
    }

    /**
     * 航路0件の会社もカードとして描画され、「航路情報がありません。」が表示されること（spec Edge Cases）。
     */
    public function testIndexShowsNoRouteMessageForCompanyWithoutRoutes(): void
    {
        $company = (new FerryCompany())
            ->setName('グリッドテスト航路なし会社')
            ->setActive(true);
        $this->persistCompany($company);

        $crawler = $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $card = $this->findCard($crawler, 'グリッドテスト航路なし会社');
        $this->assertStringContainsString('航路情報がありません。', $card->text());
    }

    public function testCompanyPageReturns200WhenCompanyExists(): void
    {
        $this->client->request('GET', '/company/1');

        // ID 1 が存在すれば 200、存在しなければ 404（どちらも正常）
        $this->assertContains(
            $this->client->getResponse()->getStatusCode(),
            [200, 404],
            'Expected 200 or 404'
        );
    }

    // ------------------------------------------------------------------
    // 共通ヘッダー・最終確認時刻（US6）
    // ------------------------------------------------------------------

    /** 3画面すべてに同じヘッダーがあり、今いるページに aria-current="page" */
    public function testSharedHeaderOnAllPages(): void
    {
        $this->createPortBoardData();
        $companyId = $this->companyId('港別テスト運航会社');

        foreach (['/' => 'a[href="/"]', '/ports' => 'a[href="/ports"]', "/company/{$companyId}" => "a[href=\"/company/{$companyId}\"]"] as $url => $current) {
            $crawler = $this->client->request('GET', $url);
            $this->assertResponseIsSuccessful($url);

            $nav = $crawler->filter('header.site-header nav');
            $this->assertCount(1, $nav, $url);
            $this->assertCount(1, $nav->filter('a[href="/"]'), $url);
            $this->assertCount(1, $nav->filter('a[href="/ports"]'), $url);
            $this->assertCount(1, $nav->filter("a[href=\"/company/{$companyId}\"]"), $url);
            $this->assertCount(1, $nav->filter('[aria-current="page"]'), $url);
            $this->assertCount(1, $nav->filter($current . '[aria-current="page"]'), $url);
            $this->assertStringNotContainsString('トップへ戻る', $crawler->filter('body')->text(), $url);
        }
    }

    // ------------------------------------------------------------------
    // V1 の見た目・<head>（specs/7-v1-branding）
    // ------------------------------------------------------------------

    /** @return array<string, string> URL => 説明 */
    private function threePages(): array
    {
        $this->createPortBoardData();
        $companyId = $this->companyId('港別テスト運航会社');

        return ['/' => 'top', '/ports' => 'ports', "/company/{$companyId}" => 'company'];
    }

    public function testSiteChromeOnAllPages(): void
    {
        foreach (array_keys($this->threePages()) as $url) {
            $crawler = $this->client->request('GET', $url);
            $this->assertResponseIsSuccessful($url);

            $name = $crawler->filter('.site-header .site-name');
            $this->assertCount(1, $name, $url);
            $this->assertSame('/', $name->attr('href'), $url);
            $this->assertStringContainsString('鹿児島〜沖縄・奄美大島', $name->text(), $url);
            $this->assertStringContainsString('フェリー運航情報', $name->text(), $url);

            $nav = $crawler->filter('.site-header nav')->text();
            foreach (['トップ', '港別', '各社'] as $label) {
                $this->assertStringContainsString($label, $nav, $url);
            }
            $this->assertSame(
                '© 2025 鹿児島〜沖縄・奄美大島 フェリー運航情報サービス',
                trim($crawler->filter('footer.site-footer')->text()),
                $url,
            );
            $this->assertSame('/favicon.svg', $crawler->filter('link[rel="icon"]')->attr('href'), $url);
            $this->assertSame('light', $crawler->filter('html')->attr('data-bs-theme'), $url);
            $this->assertCount(1, $crawler->filter('footer'), $url);
            $this->assertCount(1, $crawler->filter('p.page-note'), $url);
        }
    }

    public function testCurrentPageIsMarkedInNav(): void
    {
        $crawler = $this->client->request('GET', '/ports');
        $this->assertSame('港別', trim($crawler->filter('.site-header nav [aria-current="page"]')->text()));

        $crawler = $this->client->request('GET', '/');
        $this->assertSame('トップ', trim($crawler->filter('.site-header nav [aria-current="page"]')->text()));
    }

    /** 欠航・条件付・遅延の便にだけ V1 の注意書き（FR-016） */
    public function testStatusWarningShownForCancelledAndDelayed(): void
    {
        $this->createPortBoardData(OperationStatusEnum::Cancelled);

        $crawler = $this->client->request('GET', '/ports');
        $this->assertCount(1, $this->findPortRow($crawler, 1, '名瀬')->filter('.port-entry .status-warning'));
        $this->assertStringContainsString('出港時間・寄港地が変更になってる可能性があるので公式サイトをご確認ください', $this->findPortRow($crawler, 1, '名瀬')->filter('.status-warning')->text());
        $this->assertCount(0, $this->findPortRow($crawler, 0, '名瀬')->filter('.status-warning'));

        $this->updateTestDeparture(1, 'status', OperationStatusEnum::Delayed);
        $crawler = $this->client->request('GET', '/ports');
        $this->assertCount(1, $this->findPortRow($crawler, 1, '名瀬')->filter('.status-warning'));

        $this->updateTestDeparture(1, 'status', OperationStatusEnum::Suspended);
        $crawler = $this->client->request('GET', '/ports');
        $this->assertCount(0, $this->findPortRow($crawler, 1, '名瀬')->filter('.status-warning'));
    }

    /** 抜港は港別ページに ≫ 抜港 で出て、注意書きも付く。異常の要約にも入る（US1・FR-002） */
    public function testPortsShowsSkippedBadgeAndWarning(): void
    {
        $this->createPortBoardData(OperationStatusEnum::Skipped);
        $anchor = sprintf('r-%s-down-%d-%d', (new \DateTimeImmutable('tomorrow'))->format('Y-m-d'), $this->portId('那覇'), $this->portId('名瀬'));

        $crawler = $this->client->request('GET', '/ports');

        $this->assertResponseIsSuccessful();
        $row = $this->findPortRow($crawler, 1, '名瀬');
        $this->assertStringContainsString('≫ 抜港', $row->text());
        $this->assertCount(1, $row->filter('.port-entry.port-entry--alert.port-entry--skipped'));
        $this->assertCount(1, $row->filter('.status-warning'));
        $this->assertCount(1, $crawler->filter(".alert-summary a[href=\"#{$anchor}\"]"));
        $this->assertStringContainsString('≫ 抜港', $crawler->filter(".alert-summary a[href=\"#{$anchor}\"]")->text());
        // 船は寄らないので時刻は出さない（25-skipped-no-times）
        $entry = $row->filter('.port-entry--skipped');
        $this->assertStringNotContainsString('05:50発', $entry->text());
        $this->assertStringNotContainsString('着', $entry->text());
        $this->assertStringContainsString('港別テスト丸', $entry->text());
    }

    /** 臨時便は港別ページに ◆ 臨時便 で出て、注意書きも付く。異常の要約にも入る（12-marue-extra-voyages US1・FR-005） */
    public function testPortsShowsExtraBadgeAndWarning(): void
    {
        $this->createPortBoardData(OperationStatusEnum::Extra);
        $anchor = sprintf('r-%s-down-%d-%d', (new \DateTimeImmutable('tomorrow'))->format('Y-m-d'), $this->portId('那覇'), $this->portId('名瀬'));

        $crawler = $this->client->request('GET', '/ports');

        $this->assertResponseIsSuccessful();
        $row = $this->findPortRow($crawler, 1, '名瀬');
        $this->assertStringContainsString('◆ 臨時便', $row->text());
        $this->assertCount(1, $row->filter('.port-entry.port-entry--alert.port-entry--extra'));
        $this->assertCount(1, $row->filter('.status-warning'));
        $this->assertCount(1, $crawler->filter(".alert-summary a[href=\"#{$anchor}\"]"));
        $this->assertStringContainsString('便検索に無い臨時の便', $crawler->filter('details.status-legend')->text());
    }

    /** 今日その方向に臨時便があれば、会社カードの航路の下に「◆ 臨時便 鹿児島 16:00発」。航路のバッジは変えない（FR-016） */
    public function testIndexCardShowsExtraDepartureUnderRouteBadge(): void
    {
        $this->createPortBoardData();
        $this->setRouteStatus(OperationStatusEnum::Cancelled);
        $this->addTodayDeparture('鹿児島', '臨時丸', OperationStatusEnum::Extra, '16:00');

        $card = $this->findCard($this->client->request('GET', '/'), '港別テスト運航会社');

        $this->assertStringContainsString('✗ 欠航', $card->text());
        $extra = $card->filter('.route-extra');
        $this->assertCount(1, $extra);
        $this->assertSame('◆ 臨時便 鹿児島 16:00発', trim($extra->text()));
        $this->assertMatchesRegularExpression('#^/company/\d+$#', $extra->attr('href'));
    }

    public function testIndexCardWithoutExtraHasNoExtraLine(): void
    {
        $this->createPortBoardData();
        $this->setRouteStatus(OperationStatusEnum::Cancelled);

        $card = $this->findCard($this->client->request('GET', '/'), '港別テスト運航会社');

        $this->assertCount(0, $card->filter('.route-extra'));
    }

    /** 航路が便なしで途中の港が臨時便だけなら、バッジは「臨時便」。下に出港する港と時刻 */
    public function testIndexCardMidwayExtraOnlyShowsExtraBadge(): void
    {
        $this->createPortBoardData();
        $this->updateTestDeparture(0, 'status', OperationStatusEnum::Extra);
        $this->setRouteStatus(OperationStatusEnum::NoService);

        $card = $this->findCard($this->client->request('GET', '/'), '港別テスト運航会社');

        $this->assertStringContainsString('◆ 臨時便', $card->filter('.status-badge')->text());
        $this->assertSame('◆ 臨時便 名瀬 05:50発', trim($card->filter('.route-extra')->text()));
    }

    /** 航路が便なしで、今日の便が始発港の臨時便だけなら、バッジは「臨時便」（13-marix-extra-voyages FR-014・SC-007） */
    public function testIndexCardOriginExtraOnlyShowsExtraBadge(): void
    {
        $this->createPortBoardData();
        $this->deleteTestDepartures(0);
        $this->addTodayDeparture('鹿児島', '臨時丸', OperationStatusEnum::Extra, '10:00');
        $this->setRouteStatus(OperationStatusEnum::NoService);

        $card = $this->findCard($this->client->request('GET', '/'), '港別テスト運航会社');

        $this->assertStringContainsString('◆ 臨時便', $card->filter('.status-badge')->text());
        $this->assertSame('◆ 臨時便 鹿児島 10:00発', trim($card->filter('.route-extra')->text()));
        $this->assertStringNotContainsString('便なし', $card->text());
    }

    /** 始発港に臨時便と状態が不明の定期便があれば、「便なし」のまま（臨時便のバッジで隠さない。PR #89 レビュー） */
    public function testIndexCardOriginExtraWithOriginRegularKeepsNoService(): void
    {
        $this->createPortBoardData();
        $this->deleteTestDepartures(0);
        $this->addTodayDeparture('鹿児島', '臨時丸', OperationStatusEnum::Extra, '10:00');
        $this->addTodayDeparture('鹿児島', '', OperationStatusEnum::Unknown, '18:00');
        $this->setRouteStatus(OperationStatusEnum::NoService);

        $card = $this->findCard($this->client->request('GET', '/'), '港別テスト運航会社');

        $this->assertCount(0, $card->filter('.status-badge'));
        $this->assertStringContainsString('便なし', $card->filter('.status-none')->text());
    }

    /** 始発港が臨時便で途中の港に定期便の通常運航があっても、臨時便がある日は「スケジュール変更」（15-extra-voyage-badge で、通常運航にしない決まりに変えた） */
    public function testIndexCardOriginExtraWithMidwayRegularShowsScheduleChange(): void
    {
        $this->createPortBoardData();
        $this->addTodayDeparture('鹿児島', '臨時丸', OperationStatusEnum::Extra, '10:00');
        $this->setRouteStatus(OperationStatusEnum::NoService);

        $card = $this->findCard($this->client->request('GET', '/'), '港別テスト運航会社');

        $this->assertSame('▲ スケジュール変更', trim($card->filter('.status-badge')->text()));
        $this->assertSame('◆ 臨時便 鹿児島 10:00発', trim($card->filter('.route-extra')->text()));
    }

    /** 航路が欠航なら、始発港が臨時便でもバッジは欠航のまま */
    public function testIndexCardOriginExtraKeepsCancelledBadge(): void
    {
        $this->createPortBoardData();
        $this->deleteTestDepartures(0);
        $this->addTodayDeparture('鹿児島', '臨時丸', OperationStatusEnum::Extra, '10:00');
        $this->setRouteStatus(OperationStatusEnum::Cancelled);

        $card = $this->findCard($this->client->request('GET', '/'), '港別テスト運航会社');

        $this->assertStringContainsString('✗ 欠航', $card->filter('.status-badge')->text());
        $this->assertSame('◆ 臨時便 鹿児島 10:00発', trim($card->filter('.route-extra')->text()));
    }

    /** 定期便の通常運航と臨時便が混ざる日は「スケジュール変更」（PR #87 レビューの決まりを 15-extra-voyage-badge で変えた） */
    public function testIndexCardMidwayRegularPlusExtraShowsScheduleChange(): void
    {
        $this->createPortBoardData();
        $this->addTodayDeparture('名瀬', '臨時丸', OperationStatusEnum::Extra, '13:00');
        $this->setRouteStatus(OperationStatusEnum::NoService);

        $card = $this->findCard($this->client->request('GET', '/'), '港別テスト運航会社');

        $this->assertSame('▲ スケジュール変更', trim($card->filter('.status-badge')->text()));
        $this->assertStringNotContainsString('通常運航', $card->text());
        $this->assertSame('◆ 臨時便 名瀬 13:00発', trim($card->filter('.route-extra')->text()));
    }

    public function testIndexCardMidwayCancelledPlusExtraShowsCancelled(): void
    {
        $this->createPortBoardData(OperationStatusEnum::Cancelled);
        $this->updateTestDeparture(0, 'status', OperationStatusEnum::Cancelled);
        $this->addTodayDeparture('名瀬', '臨時丸', OperationStatusEnum::Extra, '13:00');
        $this->setRouteStatus(OperationStatusEnum::NoService);

        $card = $this->findCard($this->client->request('GET', '/'), '港別テスト運航会社');

        $this->assertStringContainsString('✗ 欠航', $card->filter('.status-badge')->text());
        $this->assertStringNotContainsString('スケジュール変更', $card->text());
    }

    /** 航路単位が通常運航でも、今日その方向に臨時便があれば「▲ スケジュール変更」（15-extra-voyage-badge SC-001） */
    public function testIndexCardExtraOnOperatingRouteShowsScheduleChange(): void
    {
        $this->createPortBoardData();
        $this->useFullDownStops();
        $this->setRouteStatus(OperationStatusEnum::Operating);
        $this->addTodayDeparture('名瀬', '臨時丸', OperationStatusEnum::Extra, '03:50');
        $this->addTodayDeparture('本部', '臨時丸', OperationStatusEnum::Extra, '12:00');

        $card = $this->findCard($this->client->request('GET', '/'), '港別テスト運航会社');

        $badge = $card->filter('.status-badge');
        $this->assertCount(1, $badge);
        $this->assertSame('▲ スケジュール変更', trim($badge->text()));
        $this->assertMatchesRegularExpression('#^/company/\d+$#', $badge->attr('href'));
        $this->assertCount(0, $card->filter('.status-warning'));
        $this->assertStringNotContainsString('通常運航', $card->text());
        $this->assertSame('◆ 臨時便 名瀬 03:50発', trim($card->filter('.route-extra')->text()));
    }

    /** 臨時便が全部出港済みでも「スケジュール変更」に戻さない（Clarifications）。0:00 は必ず実行時刻以前 */
    public function testIndexCardKeepsScheduleChangeAfterExtraDeparted(): void
    {
        $this->createPortBoardData();
        $this->useFullDownStops();
        $this->setRouteStatus(OperationStatusEnum::Operating);
        $this->addTodayDeparture('名瀬', '臨時丸', OperationStatusEnum::Extra, '00:00');
        $this->addTodayDeparture('本部', '臨時丸', OperationStatusEnum::Extra, '00:00');

        $card = $this->findCard($this->client->request('GET', '/'), '港別テスト運航会社');

        $this->assertSame('▲ スケジュール変更', trim($card->filter('.status-badge')->text()));
        $this->assertSame('◆ 臨時便 名瀬 00:00発', trim($card->filter('.route-extra')->text()));
    }

    /** 航路が便なしで、途中の港の定期便が運航予定でも、臨時便があれば「スケジュール変更」（US1-2） */
    public function testIndexCardNoServiceRouteScheduledMidwayPlusExtraShowsScheduleChange(): void
    {
        $this->createPortBoardData();
        $this->useFullDownStops();
        $this->setRouteStatus(OperationStatusEnum::NoService);
        $this->updateTestDeparture(0, 'status', null);
        $this->addTodayDeparture('本部', '臨時丸', OperationStatusEnum::Extra, '12:00');

        $card = $this->findCard($this->client->request('GET', '/'), '港別テスト運航会社');

        $this->assertSame('▲ スケジュール変更', trim($card->filter('.status-badge')->text()));
        $this->assertStringNotContainsString('運航予定', $card->text());
    }

    /** 臨時便の行が抜粋で欠航なら、臨時便として数えない */
    public function testIndexCardCancelledExtraRowDoesNotCountAsExtra(): void
    {
        $this->createPortBoardData();
        $this->useFullDownStops();
        $this->setRouteStatus(OperationStatusEnum::Operating);
        $this->addTodayDeparture('本部', '臨時丸', OperationStatusEnum::Cancelled, '12:00');

        $card = $this->findCard($this->client->request('GET', '/'), '港別テスト運航会社');

        $this->assertSame('✓ 通常運航', trim($card->filter('.status-badge')->text()));
        $this->assertCount(0, $card->filter('.route-extra'));
    }

    /** 条件付・遅延は臨時便があっても変えない */
    public function testIndexCardExtraDoesNotChangeDelayedBadge(): void
    {
        $this->createPortBoardData();
        $this->useFullDownStops();
        $this->setRouteStatus(OperationStatusEnum::Delayed);
        $this->addTodayDeparture('本部', '臨時丸', OperationStatusEnum::Extra, '12:00');

        $card = $this->findCard($this->client->request('GET', '/'), '港別テスト運航会社');

        $this->assertSame('▲ 条件付・遅延', trim($card->filter('.status-badge')->text()));
        $this->assertCount(1, $card->filter('.status-warning'));
    }

    /** 不明は臨時便があっても変えない */
    public function testIndexCardExtraDoesNotChangeUnknownBadge(): void
    {
        $this->createPortBoardData();
        $this->useFullDownStops();
        $this->setRouteStatus(OperationStatusEnum::Unknown);
        $this->addTodayDeparture('本部', '臨時丸', OperationStatusEnum::Extra, '12:00');

        $card = $this->findCard($this->client->request('GET', '/'), '港別テスト運航会社');

        $this->assertSame('？ 不明', trim($card->filter('.status-badge')->text()));
        $this->assertCount(1, $card->filter('.route-extra'));
    }

    /** 今日の臨時便の行のどれかに抜港のフラグがあれば、1行の後ろに「・抜港あり」（15-extra-voyage-badge SC-004、16-extra-skip-flag FR-006） */
    public function testIndexCardExtraLineShowsSkippedPorts(): void
    {
        $this->createPortBoardData();
        $this->useFullDownStops();
        $this->setRouteStatus(OperationStatusEnum::Operating);
        $this->addTodayDeparture('名瀬', '臨時丸', OperationStatusEnum::Extra, '03:50', '13:50', skipsPortsAfter: true);
        $this->addTodayDeparture('本部', '臨時丸', OperationStatusEnum::Extra, '12:00', '13:50');

        $card = $this->findCard($this->client->request('GET', '/'), '港別テスト運航会社');

        $this->assertSame('◆ 臨時便 名瀬 03:50発・抜港あり', trim($card->filter('.route-extra')->text()));
    }

    /** フラグが無ければ、あいだの港に行が無くても「・抜港あり」は出さない（ボードから逆算しない。16-extra-skip-flag FR-006） */
    public function testIndexCardExtraLineWithoutSkippedPorts(): void
    {
        $this->createPortBoardData();
        $this->useFullDownStops();
        $this->setRouteStatus(OperationStatusEnum::Operating);
        $this->addTodayDeparture('名瀬', '臨時丸', OperationStatusEnum::Extra, '03:50', '13:50');
        $this->addTodayDeparture('本部', '臨時丸', OperationStatusEnum::Extra, '12:00', '13:50');

        $card = $this->findCard($this->client->request('GET', '/'), '港別テスト運航会社');

        $this->assertSame('◆ 臨時便 名瀬 03:50発', trim($card->filter('.route-extra')->text()));
    }

    /** トップの「欠航・条件付などの便」に臨時便が入る（FR-017） */
    public function testIndexAlertSummaryIncludesExtra(): void
    {
        $this->createPortBoardData(OperationStatusEnum::Extra);

        $crawler = $this->client->request('GET', '/');

        $this->assertStringContainsString('◆ 臨時便', $crawler->filter('.alert-summary')->text());
    }

    public function testStatusWarningOnIndexCardAndCompanySummary(): void
    {
        $companyId = $this->createCompanyWithRoute('注意書きテスト会社', OperationStatusEnum::Cancelled);
        $crawler   = $this->client->request('GET', '/');
        $this->assertCount(1, $this->findCard($crawler, '注意書きテスト会社')->filter('.list-group-item .status-warning'));

        $crawler = $this->client->request('GET', "/company/{$companyId}");
        $this->assertCount(1, $crawler->filter('.route-summaries li .status-warning'));

        $operatingId = $this->createCompanyWithRoute('注意書きなし会社', OperationStatusEnum::Operating);
        $crawler     = $this->client->request('GET', '/');
        $this->assertCount(0, $this->findCard($crawler, '注意書きなし会社')->filter('.status-warning'));
        $crawler = $this->client->request('GET', "/company/{$operatingId}");
        $this->assertCount(0, $crawler->filter('.route-summaries .status-warning'));
    }

    public function testPageHeadingsHaveClass(): void
    {
        foreach ($this->threePages() as $url => $kind) {
            $crawler = $this->client->request('GET', $url);
            if ($kind === 'company') {
                $this->assertCount(1, $crawler->filter('div.page-heading > h1'), $url);
            } else {
                $this->assertCount(1, $crawler->filter('h1.page-heading'), $url);
            }
            if ($kind !== 'top') {
                $this->assertGreaterThan(0, $crawler->filter('h2.page-heading')->count(), $url);
            }
        }
    }

    public function testNoDataMessagesUseV1Style(): void
    {
        $crawler = $this->client->request('GET', '/ports');
        $this->assertResponseIsSuccessful();
        // 既存データの有無に依存するので、あるときは .alert-secondary で出さないことだけを確かめる
        $this->assertCount(0, $crawler->filter('.alert-secondary'));
        foreach (['/' => '現在情報がありません。', '/ports' => '港別の情報がありません。'] as $url => $message) {
            $crawler = $this->client->request('GET', $url);
            $noData  = $crawler->filter('.no-data');
            if ($noData->count() > 0) {
                $this->assertStringContainsString($message, $noData->text(), $url);
            }
        }
    }

    // ------------------------------------------------------------------
    // <head>（US2）
    // ------------------------------------------------------------------

    public function testHeadMetaOnAllPages(): void
    {
        foreach (array_keys($this->threePages()) as $url) {
            $crawler = $this->client->request('GET', $url);
            $this->assertResponseIsSuccessful($url);

            $title       = $crawler->filter('title')->text();
            $description = $crawler->filter('meta[name="description"]')->attr('content');
            $canonical   = $crawler->filter('link[rel="canonical"]')->attr('href');
            $this->assertNotSame('', $description, $url);
            $this->assertSame($title, $crawler->filter('meta[property="og:title"]')->attr('content'), $url);
            $this->assertSame($description, $crawler->filter('meta[property="og:description"]')->attr('content'), $url);
            $this->assertSame($canonical, $crawler->filter('meta[property="og:url"]')->attr('content'), $url);
            $this->assertSame('website', $crawler->filter('meta[property="og:type"]')->attr('content'), $url);
            $this->assertSame('鹿児島〜沖縄フェリー運航情報サービス', $crawler->filter('meta[property="og:site_name"]')->attr('content'), $url);
            $this->assertSame('summary_large_image', $crawler->filter('meta[name="twitter:card"]')->attr('content'), $url);
            // og:image は og:url・canonical と同じくリクエストのスキーム＋ホスト（specs/10-og-image/contracts/head-meta.md）
            $this->assertSame('http://localhost/og-image.png', $crawler->filter('meta[property="og:image"]')->attr('content'), $url);
            $this->assertSame('image/png', $crawler->filter('meta[property="og:image:type"]')->attr('content'), $url);
            $this->assertSame('1200', $crawler->filter('meta[property="og:image:width"]')->attr('content'), $url);
            $this->assertSame('630', $crawler->filter('meta[property="og:image:height"]')->attr('content'), $url);
            $this->assertSame('鹿児島〜沖縄フェリー運航情報 - 青地にフェリーの絵とサイト名', $crawler->filter('meta[property="og:image:alt"]')->attr('content'), $url);
        }
    }

    /** OG 画像は 1200×630 の PNG で 300KB 以下（specs/10-og-image SC-002） */
    public function testOgImageFile(): void
    {
        $path = static::getContainer()->getParameter('kernel.project_dir') . '/public/og-image.png';

        $size = getimagesize($path);
        $this->assertNotFalse($size);
        $this->assertSame([1200, 630, IMAGETYPE_PNG], [$size[0], $size[1], $size[2]]);
        $this->assertLessThanOrEqual(300 * 1024, filesize($path));
    }

    public function testTopTitleAndDescription(): void
    {
        $crawler = $this->client->request('GET', '/');

        $this->assertSame('鹿児島〜奄美・沖縄 フェリー運航状況（今日・明日）| 欠航・遅延をリアルタイム確認', $crawler->filter('title')->text());
        $this->assertSame(
            '鹿児島〜奄美大島・徳之島・沖永良部・与論・沖縄（奄美航路）のフェリー運航（運行）状況。マルエーフェリー・マリックスラインの今日・明日の欠航・遅延を毎時更新し、リアルタイムで確認できます。',
            $crawler->filter('meta[name="description"]')->attr('content'),
        );
    }

    public function testPageTitleFormat(): void
    {
        $crawler = $this->client->request('GET', '/ports');
        $this->assertSame('港別 フェリー運航状況（今日・明日） | 鹿児島〜奄美・沖縄フェリー運航情報', $crawler->filter('title')->text());

        $this->createPortBoardData();
        $id      = $this->companyId('港別テスト運航会社');
        $crawler = $this->client->request('GET', "/company/{$id}");
        $this->assertSame('港別テスト運航会社 運航状況 リアルタイム（今日・明日） | 鹿児島〜奄美・沖縄フェリー運航情報', $crawler->filter('title')->text());
        $this->assertStringContainsString('港別テスト運航会社', $crawler->filter('meta[name="description"]')->attr('content'));
    }

    /**
     * 「運行」は説明文（meta description・og:description）にだけ「運航（運行）状況」の形で 1 回出す。
     * title・h1・本文には出さない（19-search-query-wording FR-003・FR-004。18-port-seo-pages SC-005 を置き換え）
     */
    public function testUnkoSpellingOnlyInDescription(): void
    {
        $this->createPortBoardData();
        $id = $this->companyId('港別テスト運航会社');
        foreach (['/', '/ports', '/ports/naze', "/company/{$id}"] as $url) {
            $crawler = $this->client->request('GET', $url);
            $this->assertResponseIsSuccessful($url);

            $description = (string) $crawler->filter('meta[name="description"]')->attr('content');
            $this->assertSame(1, substr_count($description, '運航（運行）状況'), $url);
            $this->assertSame(1, substr_count($description, '運行'), $url);
            $this->assertSame($description, $crawler->filter('meta[property="og:description"]')->attr('content'), $url);

            $html = (string) $this->client->getResponse()->getContent();
            $rest = preg_replace('#<meta (?:name="description"|property="og:description") content="[^"]*">#u', '', $html, -1, $removed);
            $this->assertSame(2, $removed, $url);
            $this->assertStringNotContainsString('運行', (string) $rest, $url);
        }
    }

    /** 港のページの見出しのすぐ下・日付ボタンの前に案内文（specs/22-port-search-ranking FR-001・FR-002・FR-006） */
    public function testPortGuideOnPortPage(): void
    {
        $this->createPortBoardData();
        $crawler = $this->client->request('GET', '/ports/naze');

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('section.port-guide'));
        $this->assertSame(
            '奄美大島（名瀬港）からは沖縄へフェリーが出ています（港別テスト運航会社・港別テスト非運航会社）。',
            trim($crawler->filter('section.port-guide p')->text()),
        );
        $html = (string) $this->client->getResponse()->getContent();
        $this->assertLessThan(strpos($html, 'class="port-guide'), strpos($html, '<h1'));
        $this->assertLessThan(strpos($html, 'class="date-nav'), strpos($html, 'class="port-guide'));

        $description = (string) $crawler->filter('meta[name="description"]')->attr('content');
        $this->assertStringStartsWith('奄美大島（名瀬港）を出るフェリー', $description);
        $this->assertStringContainsString('沖縄へ向かう港別テスト運航会社・港別テスト非運航会社の欠航・遅延', $description);
        $this->assertSame(1, substr_count($description, '運航（運行）状況'));

        // 方向の指定があっても案内文は同じ（spec の Edge Cases）
        $up = $this->client->request('GET', '/ports/naze?dir=up');
        $this->assertSame($crawler->filter('section.port-guide')->html(), $up->filter('section.port-guide')->html());
    }

    /** 同じ航路の前後の港へのリンク。港のページが無い港（終点だけの那覇）は文字だけ。全港のリンクは残る（FR-008〜FR-012） */
    public function testPortNeighborLinks(): void
    {
        $this->createPortBoardData();
        $crawler = $this->client->request('GET', '/ports/naze');

        $items = $crawler->filter('ul.port-neighbors li');
        $this->assertCount(1, $items, '2 社の同じ寄港順は 1 行にまとまる');
        $this->assertSame('下り：← 鹿児島｜沖縄（那覇港） →', trim($items->text()));
        $links = $items->filter('a');
        $this->assertCount(1, $links);
        $this->assertSame('/ports/kagoshima', $links->attr('href'));
        $this->assertSame('← 鹿児島', trim($links->text()));
        $this->assertGreaterThan(0, $crawler->filter('nav.port-links a')->count());

        // 始発の港は「←」側が無い
        $kagoshima = $this->client->request('GET', '/ports/kagoshima');
        $this->assertSame('下り：奄美大島（名瀬港） →', trim($kagoshima->filter('ul.port-neighbors li')->text()));
        $this->assertSame('/ports/naze', $kagoshima->filter('ul.port-neighbors a')->attr('href'));
    }

    /** 終点の航路は前後の港を出さない（鹿児島に上り、平土野に下りの行が無い） */
    public function testPortNeighborsSkipTerminalRoutes(): void
    {
        $this->createAmamiData();

        $kagoshima = $this->client->request('GET', '/ports/kagoshima');
        $this->assertSame(['下り：喜界島（湾港） →'], $kagoshima->filter('ul.port-neighbors li')->each(static fn (Crawler $n) => trim($n->text())));

        $hetono = $this->client->request('GET', '/ports/hetono');
        $this->assertSame(['上り：奄美大島（古仁屋港） →'], $hetono->filter('ul.port-neighbors li')->each(static fn (Crawler $n) => trim($n->text())));
    }

    /** 港の一覧・港のページ・会社ページのパンくず。画面と BreadcrumbList が同じ並び・文字・URL（specs/22-port-search-ranking FR-013〜FR-015） */
    public function testBreadcrumbsMatchStructuredData(): void
    {
        $this->createPortBoardData();
        $id = $this->companyId('港別テスト運航会社');
        foreach ([
            '/ports'             => [['ホーム', '/'], ['港別', '/ports']],
            '/ports/naze'        => [['ホーム', '/'], ['港別', '/ports'], ['奄美大島（名瀬港）', '/ports/naze']],
            '/ports/naze?dir=up' => [['ホーム', '/'], ['港別', '/ports'], ['奄美大島（名瀬港）', '/ports/naze']],
            "/company/{$id}"     => [['ホーム', '/'], ['港別テスト運航会社', "/company/{$id}"]],
        ] as $url => $expected) {
            $crawler = $this->client->request('GET', $url);
            $this->assertResponseIsSuccessful($url);
            $base = 'http://localhost';

            $lists = array_values(array_filter($this->jsonLd(), static fn (array $d) => ($d['@type'] ?? null) === 'BreadcrumbList'));
            $this->assertCount(1, $lists, $url);
            $items = $lists[0]['itemListElement'];
            $this->assertSame(
                array_map(static fn (array $e, int $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $e[0], 'item' => $base . $e[1]], $expected, array_keys($expected)),
                $items,
                $url,
            );
            $this->assertSame($crawler->filter('link[rel="canonical"]')->attr('href'), end($items)['item'], $url);

            // 画面のパンくず：最後の段はリンクにしない。前の段は同じ URL へのリンク
            $lis = $crawler->filter('nav.breadcrumbs li');
            $this->assertCount(\count($expected), $lis, $url);
            foreach ($expected as $i => [$name, $path]) {
                $li = $lis->eq($i);
                $this->assertSame(($i === 0 ? '' : '› ') . $name, trim($li->text()), $url);
                if ($i === \count($expected) - 1) {
                    $this->assertSame('page', $li->attr('aria-current'), $url);
                    $this->assertCount(0, $li->filter('a'), $url);
                } else {
                    $this->assertSame($base . $path, $li->filter('a')->attr('href'), $url);
                }
            }
        }
    }

    /** トップは WebSite だけ（パンくずは出さない）。名前はヘッダーのサイト名、別名は og:site_name（FR-016・FR-017） */
    public function testTopHasWebSiteStructuredData(): void
    {
        $crawler = $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertSame([[
            '@context'      => 'https://schema.org',
            '@type'         => 'WebSite',
            'name'          => '鹿児島〜沖縄・奄美大島 フェリー運航情報',
            'alternateName' => (string) $crawler->filter('meta[property="og:site_name"]')->attr('content'),
            'url'           => 'http://localhost/',
        ]], $this->jsonLd());
        $this->assertCount(0, $crawler->filter('nav.breadcrumbs'));
    }

    /** 会社名に </script> や & が入っても JSON-LD が壊れない */
    public function testStructuredDataEscapesScriptTag(): void
    {
        $id = $this->persistCompany((new FerryCompany())->setName('テスト</script>&社')->setActive(true));

        $this->client->request('GET', "/company/{$id}");

        $this->assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('テスト</script>', $html);
        $lists = array_values(array_filter($this->jsonLd(), static fn (array $d) => ($d['@type'] ?? null) === 'BreadcrumbList'));
        $this->assertSame('テスト</script>&社', $lists[0]['itemListElement'][1]['name']);
    }

    /** 全港（/ports）には案内文を出さない */
    public function testNoPortGuideOnAllPorts(): void
    {
        $this->createPortBoardData();
        $crawler = $this->client->request('GET', '/ports');

        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('section.port-guide'));
    }

    /** 4 日分に便が無い港でも、航路のデータから案内文が出る。同じ島の港は行き先に入れない。1 社なら（会社名） */
    public function testPortGuideWithoutDepartures(): void
    {
        $this->createAmamiData();
        $crawler = $this->client->request('GET', '/ports/koniya');

        $this->assertResponseIsSuccessful();
        $this->assertSame(
            '奄美大島（古仁屋港）からは、下りは徳之島、上りは喜界島・鹿児島へフェリーが出ています（奄美テスト海運）。古仁屋漁港とも呼ばれます。',
            trim($crawler->filter('section.port-guide p')->text()),
        );
    }

    /** 乗り場が会社で違う港は会社ごとに、別名は乗り場・呼び名と重ねない（FR-003・FR-004） */
    public function testPortGuideBoardingPlaces(): void
    {
        $this->createAmamiData();
        $crawler = $this->client->request('GET', '/ports/kagoshima');

        // 乗り場が 1 つで寄る会社すべてならば会社名を省く。乗り場に含まれる「鹿児島本港」「北埠頭」と名前の「鹿児島」は別名に重ねない
        // （このデータでは鹿児島新港は乗り場ではないので別名に出る）
        $text = trim($crawler->filter('section.port-guide p')->text());
        $this->assertStringEndsWith('乗り場は鹿児島本港北埠頭です。鹿児島新港とも呼ばれます。', $text);
    }

    /** 会社ページの説明文は公式にない価値（リアルタイム・毎時更新・4日分）を前に出す（19-search-query-wording FR-002） */
    public function testCompanyDescriptionHighlightsRealtime(): void
    {
        $this->createPortBoardData();
        $id      = $this->companyId('港別テスト運航会社');
        $crawler = $this->client->request('GET', "/company/{$id}");

        $description = (string) $crawler->filter('meta[name="description"]')->attr('content');
        $this->assertStringStartsWith('港別テスト運航会社の運航（運行）状況をリアルタイムで。', $description);
        $this->assertStringContainsString('今日・明日の欠航・遅延を毎時更新', $description);
        $this->assertStringContainsString('今日から4日分', $description);
    }

    /**
     * 船の名前・別名の1行と説明文の「運航船：」（19-search-query-wording FR-005〜FR-007、contracts/seo-meta.md の表）
     *
     * @param list<string>          $shipNames
     * @param list<string>          $aliases
     * @param string|null           $expectedLine            null なら1行を出さない
     * @param non-empty-string|null $expectedDescriptionTail null なら説明文に「運航船：」が無い
     */
    #[DataProvider('aliasLineCases')]
    public function testCompanyShipNamesAndAliases(array $shipNames, array $aliases, ?string $expectedLine, ?string $expectedDescriptionTail): void
    {
        $id = $this->persistCompany((new FerryCompany())
            ->setName('船名テスト会社')
            ->setActive(true)
            ->setShipNames($shipNames)
            ->setAliases($aliases));

        $crawler = $this->client->request('GET', "/company/{$id}");
        $this->assertResponseIsSuccessful();

        $line        = $crawler->filter('.company-aliases');
        $description = (string) $crawler->filter('meta[name="description"]')->attr('content');
        if ($expectedLine === null) {
            $this->assertCount(0, $line);
            $this->assertCount(1, $crawler->filter('.page-heading.mb-4'));
        } else {
            $this->assertCount(1, $line);
            $this->assertSame($expectedLine, trim($line->text()));
            $this->assertCount(1, $crawler->filter('.page-heading.mb-1'));
        }
        if ($expectedDescriptionTail === null) {
            $this->assertStringNotContainsString('運航船：', $description);
        } else {
            $this->assertStringEndsWith($expectedDescriptionTail, $description);
        }
    }

    /** @return iterable<string, array{list<string>, list<string>, ?string, non-empty-string|null}> */
    public static function aliasLineCases(): iterable
    {
        yield '両方あり' => [['船A', '船B'], ['別名A', '別名B'], '運航船：船A・船B ／ 別名：別名A・別名B', '運航船：船A・船B。'];
        yield '船だけ' => [['船A'], [], '運航船：船A', '運航船：船A。'];
        yield '別名だけ' => [[], ['別名A'], '別名：別名A', null];
        yield '両方無し' => [[], [], null, null];
        yield '空の文字列だけ' => [['', ' '], [''], null, null];
    }

    /** 船の名前に HTML の文字があっても、1行ではエスケープされ、説明文・og:description では二重にエスケープされない */
    public function testCompanyShipNamesAreEscaped(): void
    {
        $id = $this->persistCompany((new FerryCompany())
            ->setName('船名エスケープテスト会社')
            ->setActive(true)
            ->setShipNames(['<b>&船']));

        $crawler = $this->client->request('GET', "/company/{$id}");
        $html    = (string) $this->client->getResponse()->getContent();

        $this->assertSame('運航船：<b>&船', trim($crawler->filter('.company-aliases')->text()));
        $this->assertCount(0, $crawler->filter('.company-aliases b'));
        $this->assertStringContainsString('運航船：&lt;b&gt;&amp;船</p>', $html);
        $this->assertStringEndsWith('運航船：<b>&船。', (string) $crawler->filter('meta[name="description"]')->attr('content'));
        $this->assertStringEndsWith('運航船：<b>&船。', (string) $crawler->filter('meta[property="og:description"]')->attr('content'));
    }

    /** 社名に & < " ' を含んでも og タグが二重にエスケープされない */
    public function testOgTagsAreNotDoubleEscaped(): void
    {
        $id = $this->createCompanyWithRoute('A&B<汽船>"\'');

        $crawler = $this->client->request('GET', "/company/{$id}");

        $this->assertSame("A&B<汽船>\"' 運航状況 リアルタイム（今日・明日） | 鹿児島〜奄美・沖縄フェリー運航情報", $crawler->filter('title')->text());
        $this->assertSame($crawler->filter('title')->text(), $crawler->filter('meta[property="og:title"]')->attr('content'));
        $this->assertSame($crawler->filter('meta[name="description"]')->attr('content'), $crawler->filter('meta[property="og:description"]')->attr('content'));
        $this->assertStringContainsString('A&B<汽船>"\'', $crawler->filter('meta[property="og:description"]')->attr('content'));
    }

    /** 本番以外（テスト環境）では GA のタグを出さない（FR-022） */
    public function testNoAnalyticsTagOutsideProd(): void
    {
        foreach (array_keys($this->threePages()) as $url) {
            $this->client->request('GET', $url);
            $html = (string) $this->client->getResponse()->getContent();
            $this->assertStringNotContainsString('googletagmanager.com', $html, $url);
            $this->assertStringNotContainsString('gtag(', $html, $url);
        }
    }

    public function testCanonicalExcludesQueryString(): void
    {
        $crawler = $this->client->request('GET', '/ports?port=all&dir=down');

        $this->assertSame('http://localhost/ports', $crawler->filter('link[rel="canonical"]')->attr('href'));
        $this->assertSame('http://localhost/ports', $crawler->filter('meta[property="og:url"]')->attr('content'));
    }

    public function testNoShipInfoAnywhere(): void
    {
        foreach (array_keys($this->threePages()) as $url) {
            $this->client->request('GET', $url);
            $this->assertStringNotContainsString('ShipInfo', (string) $this->client->getResponse()->getContent(), $url);
        }
    }

    public function testFreshnessWithoutWarningWhenRecent(): void
    {
        $this->createPortBoardData();
        $this->setCheckedAt(null, '-10 minutes');

        foreach (['/', '/ports'] as $url) {
            $crawler = $this->client->request('GET', $url);

            $this->assertCount(0, $crawler->filter('.site-freshness.alert'), $url);
            $this->assertStringContainsString('最終確認 ' . (new \DateTimeImmutable('-10 minutes'))->format('n/j'), $crawler->filter('.site-freshness')->text(), $url);
        }
    }

    /** 1社だけ古い → 他の会社が新しくても警告とその会社名 */
    public function testFreshnessWarnsWhenOneCompanyIsStale(): void
    {
        $this->createPortBoardData();
        $this->setCheckedAt(null, '-10 minutes');
        $this->setCheckedAt('港別テスト非運航会社', '-3 hours');

        foreach (['/', '/ports', '/company/' . $this->companyId('港別テスト運航会社')] as $url) {
            $crawler = $this->client->request('GET', $url);

            $warning = $crawler->filter('.site-freshness.alert-warning');
            $this->assertCount(1, $warning, $url);
            $this->assertStringContainsString('情報が古い可能性があります', $warning->text(), $url);
            $this->assertStringContainsString('港別テスト非運航会社', $warning->text(), $url);
            $this->assertStringNotContainsString('港別テスト運航会社 ', $warning->text(), $url);
        }
    }

    // ------------------------------------------------------------------
    // /company/{id}（会社別、US5）
    // ------------------------------------------------------------------

    /** 今日〜3日先。便あり・便なし・情報なしを区別する */
    public function testCompanyPageShowsUpcomingDaysWithStates(): void
    {
        $this->createPortBoardData();
        $today = new \DateTimeImmutable('today');

        $crawler = $this->client->request('GET', '/company/' . $this->companyId('港別テスト運航会社'));

        $this->assertResponseIsSuccessful();
        $sections = $crawler->filter('section.company-day');
        $this->assertCount(4, $sections);
        $headings = implode(' ', $crawler->filter('section.company-day h2')->each(static fn (Crawler $n) => trim($n->text())));
        for ($i = 0; $i < 4; ++$i) {
            $this->assertSame('d-' . $today->modify("+{$i} days")->format('Y-m-d'), $sections->eq($i)->attr('id'));
        }
        $this->assertStringNotContainsString($today->modify('-1 day')->format('n月j日（'), $headings);

        // 今日：便あり（自社の便だけ）
        $rows = $sections->eq(0)->filter('li.port-row');
        $this->assertCount(1, $rows);
        $this->assertStringStartsWith('名瀬発', trim($rows->filter('.fw-bold')->text()));
        $this->assertStringContainsString('港別テスト丸／港別テスト運航会社', $rows->text());
        // 明日：行が無い → 情報なし
        $this->assertCount(0, $sections->eq(1)->filter('li.port-row'));
        $this->assertStringContainsString('？ 情報なし', $sections->eq(1)->filter('.company-day-state')->text());
        // 3日先：運航予定 → 便あり
        $this->assertCount(1, $sections->eq(3)->filter('li.port-row'));
    }

    public function testCompanyPageShowsNoServiceDay(): void
    {
        $this->createPortBoardData();

        $crawler = $this->client->request('GET', '/company/' . $this->companyId('港別テスト非運航会社'));

        $today = $crawler->filter('section.company-day')->eq(0);
        $this->assertCount(0, $today->filter('li.port-row'));
        $this->assertStringContainsString('— 便なし', $today->filter('.company-day-state')->text());
    }

    public function testCompanyPageShowsRouteSummaryOnlyOnDaysWithInfo(): void
    {
        $this->createPortBoardData();
        $this->persistOperationStatus('港別テスト運航会社 下り', 1, OperationStatusEnum::Delayed, '天候不良のため条件付き');

        $crawler  = $this->client->request('GET', '/company/' . $this->companyId('港別テスト運航会社'));
        $sections = $crawler->filter('section.company-day');

        $this->assertCount(0, $sections->eq(0)->filter('.route-summaries'));
        $summary = $sections->eq(1)->filter('.route-summaries');
        $this->assertCount(1, $summary);
        $this->assertStringContainsString('港別テスト運航会社 下り', $summary->text());
        $this->assertStringContainsString('▲ 条件付・遅延', $summary->text());
        $this->assertStringContainsString('└ 天候不良のため条件付き', $summary->text());
    }

    /** 航路単位では便なしでも、その方向の便が途中の港を出る日は要約行を出さない（tasks T054a） */
    public function testCompanyPageHidesNoServiceSummaryWhenDepartingMidway(): void
    {
        $this->createPortBoardData();
        $this->persistOperationStatus('港別テスト運航会社 下り', 0, OperationStatusEnum::NoService);

        $crawler = $this->client->request('GET', '/company/' . $this->companyId('港別テスト運航会社'));
        $today   = $crawler->filter('section.company-day')->eq(0);

        $this->assertCount(0, $today->filter('.route-summaries'));
        $this->assertCount(1, $today->filter('li.port-row'));
    }

    /** 無効な会社は 404（港別ボードにも共通ヘッダーにも出ないため） */
    public function testCompanyPageReturns404ForInactiveCompany(): void
    {
        $company = (new FerryCompany())->setName('無効テスト会社')->setActive(false);
        $id      = $this->persistCompany($company);

        $this->client->request('GET', "/company/{$id}");

        $this->assertResponseStatusCodeSame(404);
    }

    public function testCompanyPageReturns404ForNonExistentId(): void
    {
        $this->client->request('GET', '/company/999999');

        $this->assertResponseStatusCodeSame(404);
    }

    // ------------------------------------------------------------------
    // /ports（港別運航情報）
    // ------------------------------------------------------------------

    public function testPortsReturns200(): void
    {
        $this->client->request('GET', '/ports');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', '港別運航情報');
    }

    public function testPortsShowsTodayToThreeDaysAheadOnly(): void
    {
        $this->createPortBoardData();

        $crawler = $this->client->request('GET', '/ports');

        $this->assertResponseIsSuccessful();
        $headings = $crawler->filter('h2')->each(static fn (Crawler $n) => trim($n->text()));
        $today    = new \DateTimeImmutable('today');
        for ($i = 0; $i < 4; ++$i) {
            $this->assertStringContainsString($today->modify("+{$i} days")->format('n月j日'), implode(' ', $headings));
        }
        $this->assertStringNotContainsString($today->modify('-1 day')->format('n月j日（'), implode(' ', $headings));
        $this->assertStringNotContainsString($today->modify('+4 days')->format('n月j日（'), implode(' ', $headings));
    }

    public function testPortsShowsOperatingCompanyOnly(): void
    {
        $this->createPortBoardData();

        $crawler = $this->client->request('GET', '/ports');

        $row = $this->findPortRow($crawler, 0, '名瀬');
        $this->assertStringContainsString('港別テスト丸／港別テスト運航会社', $row->text());
        $this->assertStringContainsString('05:50発', $row->text());
        $this->assertCount(1, $row->filter('.status-badge--operating'));
        $this->assertStringNotContainsString('便なし', $row->text());
        $this->assertStringNotContainsString('港別テスト非運航会社', $row->text());
    }

    public function testPortsShowsScheduledBadge(): void
    {
        $this->createPortBoardData();

        $crawler = $this->client->request('GET', '/ports');

        $row = $this->findPortRow($crawler, 3, '名瀬');
        $this->assertStringContainsString('運航予定', $row->filter('.status-badge--scheduled')->text());
        $this->assertCount(0, $row->filter('.status-badge--operating'));
    }

    /**
     * 他社運航の目印だけがある明日以降の行は、時刻の代わりに発表待ちの一言を出す（21-operator-time-note FR-001・FR-002）。
     * 今日の同じ形の行（情報なし）と、時刻のある運航予定の行には出さない（FR-003）。
     */
    public function testPortsShowsTimePendingNoteForOperatedByRow(): void
    {
        $this->createPortBoardData();
        $this->addOperatedByRow('名瀬', 2);
        $this->addOperatedByRow('鹿児島', 0);

        $crawler = $this->client->request('GET', '/ports');

        $row = $this->findPortRow($crawler, 2, '名瀬');
        $this->assertSame('時刻は港別テスト運航会社の発表後（前日ごろ）', trim($row->filter('.time-pending')->text()));
        $this->assertCount(1, $row->filter('.status-badge--scheduled'));
        $this->assertDoesNotMatchRegularExpression('/\d{2}:\d{2}発/', $row->text());

        $today = $this->findPortRow($crawler, 0, '鹿児島');
        $this->assertStringContainsString('港別テスト運航会社', $today->text());
        $this->assertCount(0, $today->filter('.time-pending'));
        $this->assertCount(0, $this->findPortRow($crawler, 3, '名瀬')->filter('.time-pending'));
    }

    /** 会社ページは全港のボードを運航会社で絞るので、運航会社のページにも同じ一言が出る（21-operator-time-note FR-001） */
    public function testCompanyShowsTimePendingNoteForOperatedByRow(): void
    {
        $this->createPortBoardData();
        $this->addOperatedByRow('名瀬', 2);

        $crawler = $this->client->request('GET', '/company/' . $this->companyId('港別テスト運航会社'));

        $notes = $crawler->filter('.time-pending');
        $this->assertCount(1, $notes);
        $this->assertSame('時刻は港別テスト運航会社の発表後（前日ごろ）', trim($notes->text()));
    }

    /** 方向内の確認時刻が全部同じ分なら、方向の見出しに1回だけ出して、行には出さない（FR-006） */
    public function testPortsShowsCheckedAt(): void
    {
        $this->createPortBoardData();

        $crawler = $this->client->request('GET', '/ports');

        $expected = (new \DateTimeImmutable('today'))->setTime(6, 0)->format('n/j H:i') . '時点';
        $heading  = $crawler->filter('section[id^="d-"]')->eq(0)->filter('h3')->first();
        $this->assertSame($expected, trim($heading->filter('.checked-at')->text()));
        $this->assertStringNotContainsString('時点', $this->findPortRow($crawler, 0, '名瀬')->text());
    }

    /** 確認時刻が違うエントリーがあれば見出しにまとめず、行ごとに出す */
    public function testPortsShowsCheckedAtOnRowsWhenDifferent(): void
    {
        $this->createPortBoardData();
        $this->updateTestDeparture(0, 'checkedAt', (new \DateTime('today'))->setTime(5, 0));

        $crawler = $this->client->request('GET', '/ports');

        $this->assertCount(0, $crawler->filter('section[id^="d-"]')->eq(0)->filter('h3')->first()->filter('.checked-at'));
        $expected = (new \DateTimeImmutable('today'))->setTime(5, 0)->format('n/j H:i') . '時点';
        $this->assertStringContainsString($expected, $this->findPortRow($crawler, 0, '名瀬')->text());
    }

    public function testPortsHasDateNavigation(): void
    {
        $this->createPortBoardData();

        $crawler = $this->client->request('GET', '/ports');

        $links = $crawler->filter('.date-nav a[href^="#d-"]');
        $this->assertCount(4, $links);
        $today = new \DateTimeImmutable('today');
        for ($i = 0; $i < 4; ++$i) {
            $id = 'd-' . $today->modify("+{$i} days")->format('Y-m-d');
            $this->assertSame('#' . $id, $links->eq($i)->attr('href'));
            $this->assertCount(1, $crawler->filter("section#{$id}"));
        }
    }

    public function testPortsFoldsLongDetail(): void
    {
        $this->createPortBoardData();
        $long  = str_repeat('天候不良のため条件付きで運航します。', 5);
        $short = '天候に注意';
        $this->updateTestDeparture(0, 'statusDetail', $long);
        $this->updateTestDeparture(3, 'statusDetail', $short);

        $crawler = $this->client->request('GET', '/ports');

        $details = $this->findPortRow($crawler, 0, '名瀬')->filter('details');
        $this->assertCount(1, $details);
        $this->assertSame(mb_substr($long, 0, 60) . '…', trim($details->filter('summary')->text()));
        // 開いたときに先頭60文字が2回出ない
        $this->assertSame(1, mb_substr_count($details->text(), mb_substr($long, 0, 60)));
        $this->assertStringContainsString(mb_substr($long, 60), $details->text());
        $later = $this->findPortRow($crawler, 3, '名瀬');
        $this->assertCount(0, $later->filter('details'));
        $this->assertStringContainsString('└ ' . $short, $later->text());
    }

    public function testPortsHasStatusLegend(): void
    {
        $crawler = $this->client->request('GET', '/ports');

        $legend = $crawler->filter('details.status-legend');
        $this->assertCount(1, $legend);
        foreach (['✓ 通常運航', '○ 運航予定', '▲ 条件付・遅延', '≫ 抜港', '◆ 臨時便', '✗ 欠航', '■ 運休', '— 便なし', '？ 情報なし', '？ 不明'] as $label) {
            $this->assertStringContainsString($label, $legend->text());
        }
    }

    /**
     * 前日に始発港を出た便でも、その港を出る日の日付セクションに出る（US5 シナリオ1）。
     * 到着が翌日なら「翌H:i着」。
     */
    public function testPortsShowsIntermediatePortUnderItsDepartureDate(): void
    {
        $this->createPortBoardData();

        $crawler = $this->client->request('GET', '/ports');

        // 今日の名瀬発（前日鹿児島発の便）は今日のセクション
        $row = $this->findPortRow($crawler, 0, '名瀬');
        $this->assertStringContainsString('05:50発', $row->text());
        $this->assertStringContainsString('翌08:00着', $row->text());
        // 翌日のセクションの名瀬発には出ない
        $this->assertStringNotContainsString('港別テスト丸', $this->findPortRow($crawler, 1, '名瀬')->text());
    }

    // ------------------------------------------------------------------
    // /ports の絞り込み（US1）
    // ------------------------------------------------------------------

    public function testPortsFilterByPortAndDirection(): void
    {
        $this->createPortBoardData();

        $crawler = $this->client->request('GET', '/ports/naze?dir=down');

        $this->assertResponseIsSuccessful();
        $rows = $crawler->filter('li.port-row');
        $this->assertCount(4, $rows);
        foreach ($rows as $row) {
            $this->assertStringStartsWith('名瀬発', trim((new Crawler($row))->filter('.fw-bold')->text()));
        }
        $this->assertCount(4, $crawler->filter('section[id^="d-"]'));
        $this->assertStringContainsString('名瀬発・下りのみ表示中', $crawler->filter('.filter-status')->text());
        $this->assertCount(1, $crawler->filter('a[href="/ports?port=all"]'));
        $this->assertCount(0, $crawler->selectButton('保存を解除'));
        $this->assertSame([], $this->client->getResponse()->headers->getCookies());
    }

    /** フォームの「この港を保存」→ POST /ports/filter → Cookie を書いて GET にリダイレクト（PRG） */
    public function testPortsSaveWritesCookieAndRedirects(): void
    {
        $this->createPortBoardData();
        $naze = $this->portId('名瀬');

        $crawler = $this->client->request('GET', '/ports');
        $form    = $crawler->selectButton('この港を保存')->form(['port' => (string) $naze, 'dir' => 'down']);
        $this->client->submit($form, [], self::SAME_ORIGIN);

        $this->assertResponseStatusCodeSame(303);
        $response = $this->client->getResponse();
        $this->assertSame('/ports/naze?dir=down', $response->headers->get('Location'));
        $cookies = $response->headers->getCookies();
        $this->assertCount(1, $cookies);
        $this->assertSame('port_filter', $cookies[0]->getName());
        $this->assertSame("port={$naze}&dir=down", $cookies[0]->getValue());

        // 次に /ports を開くと保存した条件
        $crawler = $this->client->request('GET', '/ports');
        $this->assertCount(4, $crawler->filter('li.port-row'));
        $this->assertCount(1, $crawler->selectButton('保存を解除'));
    }

    /** 「表示」は保存せず、条件の URL にリダイレクトするだけ */
    public function testPortsShowRedirectsWithoutSaving(): void
    {
        $this->createPortBoardData();
        $naze = $this->portId('名瀬');

        $crawler = $this->client->request('GET', '/ports');
        $this->client->submit($crawler->selectButton('表示')->form(['port' => (string) $naze, 'dir' => 'down']), [], self::SAME_ORIGIN);

        $this->assertResponseStatusCodeSame(303);
        $this->assertSame('/ports/naze?dir=down', $this->client->getResponse()->headers->get('Location'));
        $this->assertSame([], $this->client->getResponse()->headers->getCookies());
    }

    /** 他のサイトからの POST やトークンの無い POST では保存しない（CSRF） */
    public function testPortsSaveFromOtherSiteIsIgnored(): void
    {
        $this->createPortBoardData();
        $naze = $this->portId('名瀬');

        $crawler = $this->client->request('GET', '/ports');
        $form    = $crawler->selectButton('この港を保存')->form(['port' => (string) $naze, 'dir' => 'down']);
        $this->client->submit($form, [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        $this->assertResponseStatusCodeSame(303);
        $this->assertSame([], $this->client->getResponse()->headers->getCookies());

        $this->client->request('POST', '/ports/filter', ['action' => 'save', 'port' => (string) $naze, 'dir' => 'down'], [], self::SAME_ORIGIN);
        $this->assertResponseStatusCodeSame(303);
        $this->assertSame([], $this->client->getResponse()->headers->getCookies());
    }

    /** GET の save=1・clear=1 では Cookie を変えない（リンクで書き換えられないように） */
    public function testPortsGetSaveAndClearAreIgnored(): void
    {
        $this->createPortBoardData();
        foreach (['/ports/naze?save=1', '/ports?port=all&save=1', '/ports?clear=1'] as $url) {
            $this->client->request('GET', $url);
            $this->assertResponseIsSuccessful($url);
            $this->assertSame([], $this->client->getResponse()->headers->getCookies(), $url);
        }
    }

    public function testPortsAllKeepsSavedCookie(): void
    {
        $this->createPortBoardData();
        $this->client->getCookieJar()->set(new BrowserCookie('port_filter', 'port=' . $this->portId('名瀬')));

        $crawler = $this->client->request('GET', '/ports?port=all');

        $this->assertResponseIsSuccessful();
        $this->assertGreaterThan(4, $crawler->filter('li.port-row')->count());
        $this->assertSame([], $this->client->getResponse()->headers->getCookies());
        $this->assertCount(1, $crawler->selectButton('保存を解除'));
    }

    public function testPortsClearRemovesCookie(): void
    {
        $this->createPortBoardData();
        $this->client->getCookieJar()->set(new BrowserCookie('port_filter', 'port=' . $this->portId('名瀬')));

        $crawler = $this->client->request('GET', '/ports');
        $this->client->submit($crawler->selectButton('保存を解除')->form(), [], self::SAME_ORIGIN);

        $this->assertResponseStatusCodeSame(303);
        $this->assertSame('/ports', $this->client->getResponse()->headers->get('Location'));
        $cookies = $this->client->getResponse()->headers->getCookies();
        $this->assertCount(1, $cookies);
        $this->assertSame('port_filter', $cookies[0]->getName());
        $this->assertTrue($cookies[0]->isCleared());
    }

    /** 古い URL（/ports?port=<id>）は港のページへ 301（検索エンジンとブックマークを移す） */
    public function testPortsOldUrlRedirectsToPortPage(): void
    {
        $this->createPortBoardData();
        $naze = $this->portId('名瀬');

        foreach (["/ports?port={$naze}" => '/ports/naze', "/ports?port={$naze}&dir=down" => '/ports/naze?dir=down', "/ports?port={$naze}&dir=xx" => '/ports/naze'] as $url => $location) {
            $this->client->request('GET', $url);
            $this->assertResponseStatusCodeSame(301, $url);
            $this->assertSame($location, $this->client->getResponse()->headers->get('Location'), $url);
            $this->assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('private'), $url);
            $this->assertContains('Cookie', $this->client->getResponse()->getVary(), $url);
        }
    }

    public function testPortsOldUrlWithInvalidCookieClearsIt(): void
    {
        $this->createPortBoardData();
        $this->client->getCookieJar()->set(new BrowserCookie('port_filter', 'port=999'));

        $this->client->request('GET', '/ports?port=' . $this->portId('名瀬'));

        $this->assertResponseStatusCodeSame(301);
        $cookies = $this->client->getResponse()->headers->getCookies();
        $this->assertCount(1, $cookies);
        $this->assertTrue($cookies[0]->isCleared());
    }

    public function testPortsKeepsShowingWithoutValidPort(): void
    {
        $this->createPortBoardData();
        $this->client->getCookieJar()->set(new BrowserCookie('port_filter', 'port=' . $this->portId('名瀬')));

        foreach (['/ports?port=all', '/ports?port=999', '/ports'] as $url) {
            $this->client->request('GET', $url);
            $this->assertResponseIsSuccessful($url);
        }
    }

    public function testIndexMoreLinkPointsToSavedPortPage(): void
    {
        $this->createPortBoardData();
        $this->client->getCookieJar()->set(new BrowserCookie('port_filter', 'port=' . $this->portId('名瀬') . '&dir=down'));

        $crawler = $this->client->request('GET', '/');
        $this->assertSame('/ports/naze?dir=down', $crawler->filter('a.saved-today-more')->attr('href'));

        $this->client->getCookieJar()->set(new BrowserCookie('port_filter', 'port=' . $this->portId('名瀬')));
        $crawler = $this->client->request('GET', '/');
        $this->assertSame('/ports/naze', $crawler->filter('a.saved-today-more')->attr('href'));
    }

    public function testPortsInvalidParamsReturn200(): void
    {
        foreach (['/ports?port=999', '/ports?dir=xxx'] as $url) {
            $this->client->request('GET', $url);
            $this->assertResponseIsSuccessful($url);
        }
    }

    public function testPortsIsPrivateAndVariesByCookie(): void
    {
        $this->client->request('GET', '/ports');

        $headers = $this->client->getResponse()->headers;
        $this->assertTrue($headers->hasCacheControlDirective('private'));
        $this->assertContains('Cookie', $this->client->getResponse()->getVary());
    }

    // ------------------------------------------------------------------
    // /ports/{slug}（18-port-seo-pages）
    // ------------------------------------------------------------------

    public function testPortPageShowsOnlyThatPort(): void
    {
        $this->createPortBoardData();

        $crawler = $this->client->request('GET', '/ports/naze?dir=down');

        $this->assertResponseIsSuccessful();
        $rows = $crawler->filter('li.port-row');
        $this->assertCount(4, $rows);
        foreach ($rows as $row) {
            $this->assertStringStartsWith('名瀬発', trim((new Crawler($row))->filter('.fw-bold')->text()));
        }
        $this->assertSelectorTextContains('h1', '奄美大島（名瀬港）発の運航状況');
        $this->assertSame('奄美大島（名瀬港）発 フェリー運航状況（今日・明日） | 鹿児島〜奄美・沖縄フェリー運航情報', trim($crawler->filter('title')->text()));
        $this->assertStringContainsString('奄美大島（名瀬港）を出るフェリー', $crawler->filter('meta[name="description"]')->attr('content'));
        // canonical はクエリ無し
        $this->assertSame('http://localhost/ports/naze', $crawler->filter('link[rel="canonical"]')->attr('href'));
        $this->assertSame('http://localhost/ports/naze', $crawler->filter('meta[property="og:url"]')->attr('content'));
        // ナビの「港別」がいまいるページ
        $this->assertCount(1, $crawler->filter('nav a.active[href="/ports"][aria-current="page"]'));
    }

    // ------------------------------------------------------------------
    // 奄美海運・区切り（20-amami-kaiun-route）
    // ------------------------------------------------------------------

    /** 喜界・古仁屋・平土野のページに奄美海運の便が区切り（方向, 終点）ごとに出る */
    public function testAmamiPortPagesShowSections(): void
    {
        $this->createAmamiData();

        $crawler = $this->client->request('GET', '/ports/kikai');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', '喜界島（湾港）発の運航状況');
        $this->assertSame(['下り（平土野行き）', '上り（鹿児島行き）'], $this->sectionLabels($crawler, 0));
        $this->assertStringContainsString('奄美テスト丸', $crawler->filter('section[id^="d-"]')->eq(0)->text());

        $crawler = $this->client->request('GET', '/ports/koniya');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', '奄美大島（古仁屋港）発の運航状況');

        // 平土野は下りの終点なので上りだけ
        $crawler = $this->client->request('GET', '/ports/hetono');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', '徳之島（平土野港）発の運航状況');
        $this->assertSame(['上り（鹿児島行き）'], $this->sectionLabels($crawler, 0));
    }

    /** 名瀬は3つの区切りに出る。行の id は重ならない */
    public function testNazeShowsAllSectionsWithUniqueRowIds(): void
    {
        $this->createPortBoardData();
        $this->createAmamiData();

        $crawler = $this->client->request('GET', '/ports/naze');

        $this->assertResponseIsSuccessful();
        $this->assertSame(['下り（那覇行き）', '下り（平土野行き）', '上り（鹿児島行き）'], $this->sectionLabels($crawler, 0));
        $ids = $crawler->filter('li.port-row')->each(static fn (Crawler $n) => (string) $n->attr('id'));
        $this->assertNotEmpty($ids);
        $this->assertSame($ids, array_values(array_unique($ids)));
    }

    /** 鹿児島の奄美海運の便にだけ乗り場が出る（FR-003） */
    public function testBoardingPlaceShownOnlyForAmami(): void
    {
        $this->createPortBoardData();
        $this->createAmamiData();

        $crawler = $this->client->request('GET', '/ports/kagoshima');

        $this->assertResponseIsSuccessful();
        $places = $crawler->filter('.boarding-place');
        $this->assertCount(1, $places);
        $this->assertSame('乗り場：鹿児島本港北埠頭', trim($places->text()));
        $entry = $crawler->filter('.port-entry')->reduce(static fn (Crawler $n) => $n->filter('.boarding-place')->count() > 0);
        $this->assertStringContainsString('奄美テスト丸／奄美テスト海運', $entry->text());
    }

    /** 鹿児島で会社ごとに乗り場が違うとき、便の行にそれぞれの乗り場が出る（specs/22-port-search-ranking FR-004a） */
    public function testBoardingPlacePerCompanyAtKagoshima(): void
    {
        $this->createPortBoardData();
        $this->createAmamiData();
        $em        = $this->entityManager();
        $route     = $em->getRepository(Route::class)->findOneBy(['name' => '港別テスト運航会社 下り']);
        $kagoshima = $em->getRepository(Port::class)->findOneBy(['name' => '鹿児島']);
        $em->getRepository(RouteStop::class)->findOneBy(['route' => $route, 'port' => $kagoshima])?->setBoardingPlace('鹿児島新港');
        $today = new \DateTime('today');
        $em->persist($this->makeDeparture($route, $kagoshima, clone $today, '港別テスト丸', OperationStatusEnum::Operating, (clone $today)->setTime(18, 0)));
        $em->flush();
        $em->clear();

        $crawler = $this->client->request('GET', '/ports/kagoshima');

        $this->assertResponseIsSuccessful();
        $entries = $crawler->filter('.port-entry')->reduce(static fn (Crawler $n) => $n->filter('.boarding-place')->count() > 0);
        $byPlace = [];
        $entries->each(static function (Crawler $n) use (&$byPlace): void {
            $byPlace[trim($n->filter('.boarding-place')->text())] = $n->text();
        });
        $this->assertSame(['乗り場：鹿児島新港', '乗り場：鹿児島本港北埠頭'], array_keys($byPlace));
        $this->assertStringContainsString('港別テスト丸', $byPlace['乗り場：鹿児島新港']);
        $this->assertStringContainsString('奄美テスト丸', $byPlace['乗り場：鹿児島本港北埠頭']);
    }

    /** トップに奄美海運のカード。会社ページに船の名前とグループ会社（親の会社ページへのリンク）、ボードは自分の区切りだけ */
    public function testAmamiCardAndCompanyPage(): void
    {
        $this->createPortBoardData();
        $parentId = $this->companyId('港別テスト運航会社');
        $parent   = $this->entityManager()->find(FerryCompany::class, $parentId);
        $amamiId  = $this->createAmamiData($parent);

        $crawler = $this->client->request('GET', '/');
        $this->assertResponseIsSuccessful();
        $this->findCard($crawler, '奄美テスト海運');

        $crawler = $this->client->request('GET', "/company/{$amamiId}");
        $this->assertResponseIsSuccessful();
        $line = $crawler->filter('.company-aliases');
        $this->assertSame('運航船：奄美テスト丸 ／ 港別テスト運航会社のグループ会社', preg_replace('/\s+/u', ' ', trim($line->text())));
        $this->assertSame("/company/{$parentId}", $line->filter('a')->attr('href'));
        $this->assertSame(['下り（平土野行き）', '上り（鹿児島行き）'], $this->sectionLabels($crawler, 0));
        $this->assertStringNotContainsString('港別テスト丸', $crawler->filter('body')->text());

        // 親の会社ページには奄美海運の便もグループ会社の行も出ない
        $crawler = $this->client->request('GET', "/company/{$parentId}");
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('奄美テスト丸', $crawler->filter('body')->text());
        $this->assertCount(0, $crawler->filter('.company-aliases'));
    }

    /** 同じ方向に区切りが2つあっても、カードの航路のバッジは自分の会社の便だけで決まる（T042） */
    public function testCardBadgeUsesOwnSectionOnly(): void
    {
        $this->createPortBoardData();
        $this->createAmamiData();
        // 奄美海運の下りは今日の始発港の便が無い（航路単位は便なし）。本線の会社は今日名瀬を出る便がある
        $this->entityManager()->createQuery('DELETE App\\Entity\\DepartureStatus d WHERE d.shipName = :ship AND d.departureDate = :today AND d.scheduledDepartureAt = :at')
            ->setParameter('ship', '奄美テスト丸')
            ->setParameter('today', new \DateTime('today'))
            ->setParameter('at', (new \DateTime('today'))->setTime(17, 30))
            ->execute();
        $this->persistOperationStatus('奄美テスト海運 down', 0, OperationStatusEnum::NoService);

        $crawler = $this->client->request('GET', '/');

        $card = $this->findCard($crawler, '奄美テスト海運');
        $item = $card->filter('.list-group-item')->reduce(static fn (Crawler $n) => str_contains($n->text(), '奄美テスト海運 down'));
        $this->assertCount(1, $item);
        $this->assertStringContainsString('便なし', $item->text());
    }

    /** sitemap に新しい港のページ */
    public function testSitemapHasAmamiPorts(): void
    {
        $amamiId = $this->createAmamiData();

        $this->client->request('GET', '/sitemap.xml');

        $this->assertResponseIsSuccessful();
        $xml = (string) $this->client->getResponse()->getContent();
        foreach (['kikai', 'koniya', 'hetono'] as $slug) {
            $this->assertStringContainsString("/ports/{$slug}</loc>", $xml);
        }
        $this->assertStringContainsString("/company/{$amamiId}</loc>", $xml);
    }

    /** dir=down は下りの2つの区切りだけ */
    public function testDirDownShowsBothDownSections(): void
    {
        $this->createPortBoardData();
        $this->createAmamiData();

        $crawler = $this->client->request('GET', '/ports/kagoshima?dir=down');

        $this->assertResponseIsSuccessful();
        $this->assertSame(['下り（那覇行き）', '下り（平土野行き）'], $this->sectionLabels($crawler, 0));
    }

    public function testPortPageLinksToOtherPorts(): void
    {
        $this->createPortBoardData();

        $crawler = $this->client->request('GET', '/ports/naze');

        $nav = $crawler->filter('nav.port-links');
        $this->assertCount(1, $nav);
        $this->assertSame('港ごとのページ', $nav->attr('aria-label'));
        $this->assertSame('奄美大島（名瀬港）', trim($nav->filter('span[aria-current="page"]')->text()));
        $this->assertCount(0, $nav->filter('a[href="/ports/naze"]'));
        $this->assertSame('鹿児島', trim($nav->filter('a[href="/ports/kagoshima"]')->text()));

        // 全港のページでは全部リンク
        $crawler = $this->client->request('GET', '/ports');
        $this->assertCount(0, $crawler->filter('nav.port-links span[aria-current]'));
        $this->assertCount(1, $crawler->filter('nav.port-links a[href="/ports/naze"]'));
    }

    /** マイグレーションで入れた呼び名（那覇・本部は「沖縄（〇〇港）」） */
    public function testSeededDisplayNames(): void
    {
        $names = [];
        foreach ($this->entityManager()->getRepository(Port::class)->findAll() as $port) {
            $names[$port->getSlug()] = $port->getDisplayName();
        }

        $this->assertSame('沖縄（那覇港）', $names['naha'] ?? null);
        $this->assertSame('沖縄（本部港）', $names['motobu'] ?? null);
        $this->assertSame('鹿児島', $names['kagoshima'] ?? null);
    }

    public function testPortPageIgnoresSavedCookieButOffersToClearIt(): void
    {
        $this->createPortBoardData();
        $this->client->getCookieJar()->set(new BrowserCookie('port_filter', 'port=' . $this->portId('鹿児島')));

        $crawler = $this->client->request('GET', '/ports/naze');

        $this->assertResponseIsSuccessful();
        foreach ($crawler->filter('li.port-row > .fw-bold') as $name) {
            $this->assertStringStartsWith('名瀬発', trim($name->textContent));
        }
        $this->assertCount(1, $crawler->selectButton('保存を解除'));
        $this->assertSame([], $this->client->getResponse()->headers->getCookies());
    }

    public function testPortPageReturns404ForUnknownSlug(): void
    {
        $this->createPortBoardData();

        foreach (['/ports/xxx', '/ports/naha', '/ports/filter'] as $url) {
            $this->client->request('GET', $url);
            $this->assertResponseStatusCodeSame(404, $url);
        }
    }

    public function testPortPageIsPrivateAndVariesByCookie(): void
    {
        $this->createPortBoardData();
        $this->client->request('GET', '/ports/naze');

        $this->assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('private'));
        $this->assertContains('Cookie', $this->client->getResponse()->getVary());
    }

    // ------------------------------------------------------------------
    // /ports の異常の要約（US2）
    // ------------------------------------------------------------------

    public function testPortsAlertSummaryLinksToRow(): void
    {
        $this->createPortBoardData(OperationStatusEnum::Cancelled);
        $anchor = sprintf('r-%s-down-%d-%d', (new \DateTimeImmutable('tomorrow'))->format('Y-m-d'), $this->portId('那覇'), $this->portId('名瀬'));

        $crawler = $this->client->request('GET', '/ports');

        $this->assertResponseIsSuccessful();
        $link = $crawler->filter(".alert-summary a[href=\"#{$anchor}\"]");
        $this->assertCount(1, $link);
        $this->assertStringContainsString('名瀬発→', $link->text());
        $this->assertStringContainsString('✗ 欠航', $link->text());
        $this->assertCount(1, $crawler->filter("li#{$anchor} .port-entry.port-entry--alert.port-entry--cancelled"));
    }

    public function testPortsAlertSummaryShowsHiddenCountWhenFiltered(): void
    {
        $this->createPortBoardData(OperationStatusEnum::Cancelled);

        $crawler = $this->client->request('GET', '/ports/kagoshima?dir=down');

        $this->assertResponseIsSuccessful();
        $this->assertMatchesRegularExpression('/絞り込みの外にも欠航・条件付などがあります（[1-9]\d*件）/u', $crawler->filter('.alert-summary')->text());
    }

    public function testPortsAlertSummaryWithoutAlerts(): void
    {
        $this->createPortBoardData();

        $crawler = $this->client->request('GET', '/ports');

        $this->assertStringContainsString('表示期間内に欠航・条件付の便はありません', $crawler->filter('.alert-summary')->text());
    }

    // ------------------------------------------------------------------
    // /（トップ、US4）
    // ------------------------------------------------------------------

    /** 保存した港が無ければ、港別ページへのボタン相当の導線（FR-017） */
    public function testIndexLinksToPorts(): void
    {
        $crawler = $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $button = $crawler->filter('a.ports-cta.btn.btn-lg[href="/ports"]');
        $this->assertCount(1, $button);
        $this->assertStringContainsString('自分の港の便を見る', $button->text());
    }

    public function testIndexWithoutCookieShowsSummaryAndButton(): void
    {
        $this->createPortBoardData();

        $crawler = $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('.alert-summary'));
        $this->assertCount(1, $crawler->filter('a.ports-cta'));
        $this->assertCount(0, $crawler->filter('.saved-today'));
        // 方向ごとの便の概要は出さない（FR-016）
        $this->assertCount(0, $crawler->filter('li.port-row'));
    }

    public function testIndexWithSavedPortShowsTodaysDepartures(): void
    {
        $this->createPortBoardData();
        $this->client->getCookieJar()->set(new BrowserCookie('port_filter', 'port=' . $this->portId('名瀬') . '&dir=down'));

        $crawler = $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $saved = $crawler->filter('.saved-today');
        $this->assertCount(1, $saved);
        $this->assertStringContainsString('名瀬発・下りの今日の便', $saved->filter('h2')->text());
        $rows = $saved->filter('li.port-row');
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('05:50発', $rows->text());
        $this->assertCount(1, $saved->filter('a[href="/ports/naze?dir=down"]'));
        $this->assertCount(0, $crawler->filter('a.ports-cta'));
    }

    /** トップはクエリを見ない（絞り込みも保存もリダイレクトもしない） */
    public function testIndexIgnoresQuery(): void
    {
        $this->createPortBoardData();

        $crawler = $this->client->request('GET', '/?port=' . $this->portId('名瀬') . '&dir=down&save=1');

        $this->assertResponseIsSuccessful();
        $this->assertSame([], $this->client->getResponse()->headers->getCookies());
        $this->assertCount(0, $crawler->filter('.saved-today'));
        $this->assertCount(1, $crawler->filter('a.ports-cta'));
    }

    /** 保存した条件に合う行が無い（その方向では出発港にならない港）ときは、空の箱ではなく文言を出す */
    public function testIndexSavedFilterWithoutRowsShowsMessage(): void
    {
        $this->createPortBoardData();
        // テストデータは下りの航路だけなので、「鹿児島発・上り」は港も方向も正しいが、合う行が無い
        $this->client->getCookieJar()->set(new BrowserCookie('port_filter', 'port=' . $this->portId('鹿児島') . '&dir=up'));

        $crawler = $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $saved = $crawler->filter('.saved-today');
        $this->assertCount(1, $saved);
        $this->assertCount(0, $saved->filter('.card'));
        $this->assertStringContainsString('条件に合う便はありません。', $saved->text());
    }

    public function testIndexClearsInvalidCookie(): void
    {
        $this->client->getCookieJar()->set(new BrowserCookie('port_filter', 'port=999999'));

        $crawler = $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('a.ports-cta'));
        $cookies = $this->client->getResponse()->headers->getCookies();
        $this->assertCount(1, $cookies);
        $this->assertSame('port_filter', $cookies[0]->getName());
        $this->assertTrue($cookies[0]->isCleared());
    }

    /** 要約は全港・4日分。リンクは /ports?port=all#r-…（保存した港に関係なく行に着地する） */
    public function testIndexAlertSummaryLinksToPortsAll(): void
    {
        $this->createPortBoardData(OperationStatusEnum::Cancelled);
        $this->client->getCookieJar()->set(new BrowserCookie('port_filter', 'port=' . $this->portId('鹿児島')));
        $anchor = sprintf('r-%s-down-%d-%d', (new \DateTimeImmutable('tomorrow'))->format('Y-m-d'), $this->portId('那覇'), $this->portId('名瀬'));

        $crawler = $this->client->request('GET', '/');

        $this->assertCount(1, $crawler->filter(".alert-summary a[href=\"/ports?port=all#{$anchor}\"]"));
        $this->assertStringNotContainsString('絞り込みの外にも', $crawler->filter('.alert-summary')->text());
    }

    /** 航路がすべて no_service の会社は「本日運航なし」の1行にまとめる（FR-018） */
    public function testIndexCollapsesCompanyWithoutServiceToday(): void
    {
        $this->createCompanyWithRoute();
        $this->createCompanyWithRoute('運航なしテスト会社', OperationStatusEnum::NoService);

        $crawler = $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('運航なしテスト会社：本日運航なし', $crawler->filter('.idle-companies')->text());
        $this->assertCount(0, $crawler->filter('.card-header')->reduce(
            static fn (Crawler $n) => str_contains($n->text(), '運航なしテスト会社'),
        ));
        $this->findCard($crawler, 'グリッドテスト会社');
    }

    /**
     * 航路単位では no_service でも、前日に始発港を出た便が今日途中の港を出るなら「本日運航なし」にしない。
     */
    public function testIndexKeepsCompanyWithDeparturesTodayAsCard(): void
    {
        $this->createPortBoardData();
        $this->persistOperationStatus('港別テスト運航会社 下り', 0, OperationStatusEnum::NoService);

        $crawler = $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $card = $this->findCard($crawler, '港別テスト運航会社');
        $this->assertCount(0, $crawler->filter('.idle-companies'));
        // 下りは航路単位の「便なし」ではなく、始発港を除いた港の便の状態を出す（tasks T054a）
        $this->assertStringContainsString('✓ 通常運航', $card->text());
        $this->assertStringNotContainsString('便なし', $card->text());
    }

    /** 上りも同じ：前日に那覇を出た便が今日名瀬を出るなら、名瀬発の便の状態を出す */
    public function testIndexShowsMidwayStatusForUpRoute(): void
    {
        $this->createPortBoardData(direction: RouteDirectionEnum::Up);
        $this->persistOperationStatus('港別テスト運航会社 上り', 0, OperationStatusEnum::NoService);

        $crawler = $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $card = $this->findCard($crawler, '港別テスト運航会社');
        $this->assertStringContainsString('✓ 通常運航', $card->text());
        $this->assertStringNotContainsString('便なし', $card->text());
    }

    /** 途中の港を出る便が全部欠航なら、そのまま「欠航」と出す */
    public function testIndexShowsMidwayStatusAsIsWhenUniform(): void
    {
        $this->createPortBoardData();
        $this->persistOperationStatus('港別テスト運航会社 下り', 0, OperationStatusEnum::NoService);
        $this->updateTestDeparture(0, 'status', OperationStatusEnum::Cancelled);

        $crawler = $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $card = $this->findCard($crawler, '港別テスト運航会社');
        $this->assertStringContainsString('✗ 欠航', $card->text());
        $this->assertCount(1, $card->filter('.status-warning'));
        $this->assertStringNotContainsString('スケジュール変更', $card->text());
    }

    /** 途中の港を出る便の状態がバラけていて、欠航・運休・条件付・遅延が混じれば「スケジュール変更」と出し、会社別ページへリンクする */
    public function testIndexShowsScheduleChangeWhenMidwayStatusesDiffer(): void
    {
        $this->createPortBoardData();
        $this->persistOperationStatus('港別テスト運航会社 下り', 0, OperationStatusEnum::NoService);
        $em    = $this->entityManager();
        $route = $em->getRepository(Route::class)->findOneBy(['name' => '港別テスト運航会社 下り']);
        $port  = $em->getRepository(Port::class)->findOneBy(['name' => '名瀬']);
        $this->assertNotNull($route);
        $this->assertNotNull($port);
        $em->persist($this->makeDeparture($route, $port, new \DateTime('today'), '港別テスト二号', OperationStatusEnum::Cancelled, (new \DateTime('today'))->setTime(9, 0)));
        $em->flush();
        $em->clear();

        $crawler = $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $card = $this->findCard($crawler, '港別テスト運航会社');
        $link = $card->filter('a.route-midway');
        $this->assertCount(1, $link);
        $this->assertSame('▲ スケジュール変更', trim($link->text()));
        $this->assertStringNotContainsString('欠航', $card->text());
        $this->assertStringNotContainsString('便なし', $card->text());
    }

    public function testIndexIsPrivateAndVariesByCookie(): void
    {
        $this->client->request('GET', '/');

        $this->assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('private'));
        $this->assertContains('Cookie', $this->client->getResponse()->getVary());
    }

    /**
     * 下りの寄港順（鹿児島→名瀬→那覇）を持つ2社と、名瀬発の港別ステータスを作る。
     * - 今日: 運航会社が船あり・通常運航（05:50発・翌08:00着）、非運航会社が no_service。鹿児島発は非運航会社の no_service だけ
     * - 3日先: 運航会社が status null（運航予定）
     * - $tomorrowStatus を渡すと、明日の名瀬発に運航会社のその status の行を足す
     * - $direction に上りを渡すと、寄港順を那覇→名瀬→鹿児島にした上りの航路で作る（便は同じく名瀬発）
     */
    private function createPortBoardData(?OperationStatusEnum $tomorrowStatus = null, RouteDirectionEnum $direction = RouteDirectionEnum::Down): void
    {
        $em    = $this->entityManager();
        $ports = [];
        foreach (['鹿児島', '名瀬', '那覇'] as $name) {
            $ports[$name] = $em->getRepository(Port::class)->findOneBy(['name' => $name]);
            $this->assertNotNull($ports[$name], 'ports の初期データがありません（マイグレーションを確認）');
        }

        $operator = (new FerryCompany())->setName('港別テスト運航会社')->setActive(true);
        $other    = (new FerryCompany())->setName('港別テスト非運航会社')->setActive(true);
        $today    = new \DateTime('today');

        $routes = [];
        foreach ([$operator, $other] as $company) {
            $route = (new Route())
                ->setFerryCompany($company)
                ->setName($company->getName() . ($direction === RouteDirectionEnum::Down ? ' 下り' : ' 上り'))
                ->setDirection($direction)
                ->setActive(true);
            $em->persist($route);
            $stops = ['鹿児島', '名瀬', '那覇'];
            foreach ($direction === RouteDirectionEnum::Down ? $stops : array_reverse($stops) as $i => $name) {
                $em->persist((new RouteStop())->setRoute($route)->setPort($ports[$name])->setStopOrder($i + 1));
            }
            $routes[] = $route;
        }

        $em->persist($this->makeDeparture($routes[0], $ports['名瀬'], clone $today, '港別テスト丸', OperationStatusEnum::Operating, (clone $today)->setTime(5, 50))
            ->setScheduledArrivalAt((clone $today)->modify('+1 day')->setTime(8, 0)));
        $em->persist($this->makeDeparture($routes[1], $ports['名瀬'], clone $today, '', OperationStatusEnum::NoService, null));
        $em->persist($this->makeDeparture($routes[1], $ports['鹿児島'], clone $today, '', OperationStatusEnum::NoService, null));
        $em->persist($this->makeDeparture($routes[0], $ports['名瀬'], (clone $today)->modify('+3 days'), '港別テスト丸', null, (clone $today)->modify('+3 days')->setTime(5, 50)));
        if ($tomorrowStatus !== null) {
            $em->persist($this->makeDeparture($routes[0], $ports['名瀬'], (clone $today)->modify('+1 day'), '港別テスト丸', $tomorrowStatus, (clone $today)->modify('+1 day')->setTime(5, 50))
                ->setScheduledArrivalAt((clone $today)->modify('+2 days')->setTime(8, 0)));
        }

        $em->persist($other);
        $this->persistCompany($operator);
        $this->createdCompanyIds[] = $other->getId();
    }

    /**
     * 奄美海運のような支線の会社（鹿児島・喜界・名瀬・古仁屋 → 平土野、平土野・古仁屋・名瀬・喜界 → 鹿児島）。
     * 今日の下り（鹿児島 17:30 発・喜界は翌日）と上り（喜界 21:00 発）の行を作る。下りの鹿児島は乗り場つき。
     */
    private function createAmamiData(?FerryCompany $parent = null): int
    {
        $em    = $this->entityManager();
        $ports = [];
        foreach (['鹿児島', '喜界', '名瀬', '古仁屋', '平土野'] as $name) {
            $ports[$name] = $em->getRepository(Port::class)->findOneBy(['name' => $name]);
            $this->assertNotNull($ports[$name], "ports に {$name} がありません（マイグレーションを確認）");
        }
        $company = (new FerryCompany())->setName('奄美テスト海運')->setActive(true)
            ->setShipNames(['奄美テスト丸'])->setParentCompany($parent);
        $today = new \DateTime('today');
        /** @var array<string, Route> $routes */
        $routes = [];
        foreach ([
            'down' => [RouteDirectionEnum::Down, ['鹿児島', '喜界', '名瀬', '古仁屋', '平土野']],
            'up'   => [RouteDirectionEnum::Up, ['平土野', '古仁屋', '名瀬', '喜界', '鹿児島']],
        ] as $key => [$direction, $stops]) {
            $route = (new Route())
                ->setFerryCompany($company)
                ->setName("奄美テスト海運 {$key}")
                ->setOriginPort($stops[0])
                ->setDestinationPort($stops[4])
                ->setDirection($direction)
                ->setActive(true);
            $em->persist($route);
            foreach ($stops as $i => $name) {
                $em->persist((new RouteStop())->setRoute($route)->setPort($ports[$name])->setStopOrder($i + 1)
                    ->setBoardingPlace($key === 'down' && $name === '鹿児島' ? '鹿児島本港北埠頭' : null));
            }
            $routes[$key] = $route;
        }
        $em->persist($this->makeDeparture($routes['down'], $ports['鹿児島'], clone $today, '奄美テスト丸', OperationStatusEnum::Operating, (clone $today)->setTime(17, 30)));
        $em->persist($this->makeDeparture($routes['down'], $ports['喜界'], (clone $today)->modify('+1 day'), '奄美テスト丸', OperationStatusEnum::Operating, (clone $today)->modify('+1 day')->setTime(5, 0)));
        $em->persist($this->makeDeparture($routes['up'], $ports['喜界'], clone $today, '奄美テスト丸', OperationStatusEnum::Operating, (clone $today)->setTime(21, 0)));

        return $this->persistCompany($company);
    }

    /**
     * $dayIndex 番目の日付セクションの、区切りの見出し（「下り（那覇行き）」）の一覧。
     *
     * @return list<string>
     */
    private function sectionLabels(Crawler $crawler, int $dayIndex): array
    {
        return $crawler->filter('section[id^="d-"]')->eq($dayIndex)->filter('h3')->each(
            static fn (Crawler $h) => trim($h->filter('span')->first()->text()),
        );
    }

    /**
     * createPortBoardData() で作った港別テスト丸の、$daysAhead 日後の行の1項目を書き換える。
     */
    private function updateTestDeparture(int $daysAhead, string $field, mixed $value): void
    {
        $this->entityManager()
            ->createQuery("UPDATE App\\Entity\\DepartureStatus d SET d.{$field} = :value WHERE d.departureDate = :date AND d.shipName = :ship")
            ->setParameter('value', $value)
            ->setParameter('date', (new \DateTime('today'))->modify("+{$daysAhead} days"))
            ->setParameter('ship', '港別テスト丸')
            ->execute();
    }

    /**
     * createPortBoardData() の非運航会社に、$daysAhead 日後の $portName 発の no_service の行を、運航会社の他社運航の目印つきで置く
     * （マルエーの便検索にマリックスの便だけが出ている日。行が既にあれば目印だけ付ける）。
     */
    private function addOperatedByRow(string $portName, int $daysAhead): void
    {
        $em       = $this->entityManager();
        $route    = $em->getRepository(Route::class)->findOneBy(['name' => '港別テスト非運航会社 下り']);
        $port     = $em->getRepository(Port::class)->findOneBy(['name' => $portName]);
        $operator = $em->getRepository(FerryCompany::class)->findOneBy(['name' => '港別テスト運航会社']);
        $date     = (new \DateTime('today'))->modify("+{$daysAhead} days");

        $row = $em->getRepository(DepartureStatus::class)->findOneBy(['route' => $route, 'port' => $port, 'departureDate' => $date])
            ?? $this->makeDeparture($route, $port, $date, '', OperationStatusEnum::NoService, null);
        $em->persist($row->setOperatedByCompany($operator));
        $em->flush();
        $em->clear();
    }

    /** createPortBoardData() が作った運航会社の、$daysAhead 日後の港別の行を消す（途中の港の行を無くして始発港だけにする）。 */
    private function deleteTestDepartures(int $daysAhead): void
    {
        $this->entityManager()
            ->createQuery('DELETE App\\Entity\\DepartureStatus d WHERE d.departureDate = :date AND d.shipName = :ship')
            ->setParameter('date', (new \DateTime('today'))->modify("+{$daysAhead} days"))
            ->setParameter('ship', '港別テスト丸')
            ->execute();
    }

    /** createPortBoardData() で作った運航会社の航路の、今日の航路単位ステータスを置く。 */
    private function setRouteStatus(OperationStatusEnum $status): void
    {
        $em    = $this->entityManager();
        $route = $em->getRepository(Route::class)->findOneBy(['name' => '港別テスト運航会社 下り']);
        $this->assertNotNull($route);
        $em->persist((new OperationStatus())
            ->setRoute($route)
            ->setStatus($status)
            ->setValidDate(new \DateTime('today'))
            ->setScrapedAt(new \DateTime())
            ->setSourceUrl('https://example.invalid/test'));
        $em->flush();
        $em->clear();
    }

    /**
     * createPortBoardData() の運航会社の下り航路の寄港順を、本物と同じ鹿児島・名瀬・亀徳・和泊・与論・本部・那覇にする。
     * テスト DB には航路が無いので、これを呼ばないと下りのボードの行は鹿児島・名瀬だけ。
     */
    private function useFullDownStops(): void
    {
        $em    = $this->entityManager();
        $route = $em->getRepository(Route::class)->findOneBy(['name' => '港別テスト運航会社 下り']);
        $this->assertNotNull($route);
        $em->createQuery('DELETE App\\Entity\\RouteStop s WHERE s.route = :route')->setParameter('route', $route)->execute();
        foreach (['鹿児島', '名瀬', '亀徳', '和泊', '与論', '本部', '那覇'] as $i => $name) {
            $port = $em->getRepository(Port::class)->findOneBy(['name' => $name]);
            $this->assertNotNull($port, "ports に {$name} がありません");
            $em->persist((new RouteStop())->setRoute($route)->setPort($port)->setStopOrder($i + 1));
        }
        $em->flush();
        $em->clear();
    }

    /** createPortBoardData() の運航会社の下り航路に、今日の港別の行を足す。$arrival は到着予定（今日の HH:MM） */
    private function addTodayDeparture(string $portName, string $ship, OperationStatusEnum $status, string $time, ?string $arrival = null, bool $skipsPortsAfter = false): void
    {
        $em    = $this->entityManager();
        $route = $em->getRepository(Route::class)->findOneBy(['name' => '港別テスト運航会社 下り']);
        $port  = $em->getRepository(Port::class)->findOneBy(['name' => $portName]);
        $this->assertNotNull($route);
        $this->assertNotNull($port);
        $at        = (new \DateTime('today'))->setTime((int) substr($time, 0, 2), (int) substr($time, 3, 2));
        $departure = $this->makeDeparture($route, $port, new \DateTime('today'), $ship, $status, $at);
        if ($arrival !== null) {
            $departure->setScheduledArrivalAt((new \DateTime('today'))->setTime((int) substr($arrival, 0, 2), (int) substr($arrival, 3, 2)));
        }
        $departure->setSkipsPortsAfter($skipsPortsAfter);
        $em->persist($departure);
        $em->flush();
        $em->clear();
    }

    /** 港別ステータスの確認時刻を書き換える。$companyName が null なら全部 */
    private function setCheckedAt(?string $companyName, string $checkedAt): void
    {
        $conn = $this->entityManager()->getConnection();
        $time = (new \DateTimeImmutable($checkedAt))->format('Y-m-d H:i:s');
        if ($companyName === null) {
            $conn->executeStatement('UPDATE departure_statuses SET checked_at = ?', [$time]);

            return;
        }
        $conn->executeStatement(
            'UPDATE departure_statuses d JOIN routes r ON r.id = d.route_id JOIN ferry_companies fc ON fc.id = r.ferry_company_id SET d.checked_at = ? WHERE fc.name = ?',
            [$time, $companyName],
        );
    }

    private function companyId(string $name): int
    {
        return $this->entityManager()->getRepository(FerryCompany::class)->findOneBy(['name' => $name])->getId();
    }

    private function persistOperationStatus(string $routeName, int $daysAhead, OperationStatusEnum $status, ?string $detail = null): void
    {
        $em = $this->entityManager();
        $em->persist((new OperationStatus())
            ->setRoute($em->getRepository(Route::class)->findOneBy(['name' => $routeName]))
            ->setStatus($status)
            ->setStatusDetail($detail)
            ->setValidDate((new \DateTime('today'))->modify("+{$daysAhead} days"))
            ->setScrapedAt(new \DateTime())
            ->setSourceUrl('https://example.invalid/test'));
        $em->flush();
        $em->clear();
    }

    private function portId(string $name): int
    {
        return $this->entityManager()->getRepository(Port::class)->findOneBy(['name' => $name])->getId();
    }

    private function makeDeparture(Route $route, Port $port, \DateTime $date, string $ship, ?OperationStatusEnum $status, ?\DateTime $departureAt): DepartureStatus
    {
        return (new DepartureStatus())
            ->setRoute($route)
            ->setPort($port)
            ->setDepartureDate($date)
            ->setShipName($ship)
            ->setStatus($status)
            ->setScheduledDepartureAt($departureAt)
            ->setContentHash(str_repeat('a', 64))
            ->setScrapedAt((new \DateTime('today'))->setTime(6, 0))
            ->setCheckedAt((new \DateTime('today'))->setTime(6, 0));
    }

    /**
     * $dayIndex 番目の日付セクションの、下りの「{$portName}発」の行。
     * テスト DB に他の航路があっても、方向ごとに最初の航路の寄港順になるため、行の有無だけで探す。
     */
    private function findPortRow(Crawler $crawler, int $dayIndex, string $portName): Crawler
    {
        $section = $crawler->filter('section[id^="d-"]')->eq($dayIndex);
        $row     = $section->filter('.card')->first()->filter('li.port-row')->reduce(
            static fn (Crawler $n) => str_starts_with(trim($n->filter('.fw-bold')->text()), $portName . '発')
        );
        $this->assertCount(1, $row, "{$portName}発の行がありません。");

        return $row;
    }

    /**
     * 公式サイトURL・有効航路1本・本日の運航ステータス（既定は通常運航）を持つ会社を作成する。
     * テストDBが空でもグリッドとカード内部の描画を検証できるようにするため。
     */
    private function createCompanyWithRoute(string $name = 'グリッドテスト会社', OperationStatusEnum $status = OperationStatusEnum::Operating): int
    {
        $company = (new FerryCompany())
            ->setName($name)
            ->setWebsiteUrl('https://example.invalid')
            ->setActive(true);
        $route = (new Route())
            ->setFerryCompany($company)
            ->setName('グリッドテスト航路')
            ->setActive(true);
        $operationStatus = (new OperationStatus())
            ->setRoute($route)
            ->setStatus($status)
            ->setValidDate(new \DateTime('today'))
            ->setScrapedAt(new \DateTime())
            ->setSourceUrl('https://example.invalid/test');

        $em = $this->entityManager();
        $em->persist($route);
        $em->persist($operationStatus);

        return $this->persistCompany($company);
    }

    /**
     * 会社名でカードを1枚に絞り込む。テストDBに既存データがあっても他社のカードを拾わないようにするため。
     */
    private function findCard(Crawler $crawler, string $companyName): Crawler
    {
        $card = $crawler->filter('.card')->reduce(
            static fn (Crawler $node) => $node->filter('.card-header a')->count() > 0
                && trim($node->filter('.card-header a')->first()->text()) === $companyName
        );
        $this->assertCount(1, $card, sprintf('「%s」のカードが描画されていません。', $companyName));

        return $card;
    }

    private function persistCompany(FerryCompany $company): int
    {
        $em = $this->entityManager();
        $em->persist($company);
        $em->flush();

        $companyId                 = $company->getId();
        $this->createdCompanyIds[] = $companyId;

        // リクエストは同じ EntityManager を使う。identity map に残った FerryCompany は
        // routes コレクションが空のまま初期化済みなので、fetch join しても航路が入らない。
        // clear して DB から読み直させる
        $em->clear();

        return $companyId;
    }

    /**
     * 直前のレスポンスの <script type="application/ld+json"> をすべて json_decode して返す。
     *
     * @return list<array<string, mixed>>
     */
    private function jsonLd(): array
    {
        $html = (string) $this->client->getResponse()->getContent();
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);

        return array_map(static fn (string $json) => json_decode($json, true, 512, \JSON_THROW_ON_ERROR), $m[1]);
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
