<?php

namespace App\Controller;

use App\Entity\FerryCompany;
use App\Entity\OperationStatus;
use App\Entity\Port;
use App\Enum\DepartureDisplayStateEnum;
use App\Enum\OperationStatusEnum;
use App\Enum\RouteDirectionEnum;
use App\Repository\DepartureStatusRepository;
use App\Repository\FerryCompanyRepository;
use App\Repository\OperationStatusRepository;
use App\Repository\RouteStopRepository;
use App\Service\CompanyDaysBuilder;
use App\Service\PortAlertSummaryBuilder;
use App\Service\PortBoardBuilder;
use App\Service\PortFilterResolver;
use App\Service\PortGuideBuilder;
use App\View\Breadcrumb;
use App\View\PortBoard;
use App\View\PortBoardDay;
use App\View\PortBoardEntry;
use App\View\PortBoardExtraDeparture;
use App\View\PortFilter;
use App\View\PortFilterResolution;
use App\View\PortGuide;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class StatusController extends AbstractController
{
    public function __construct(
        private readonly DepartureStatusRepository $departureStatusRepository,
        private readonly PortBoardBuilder $portBoardBuilder,
    ) {
    }

    #[Route('/', name: 'app_status_index')]
    public function index(
        Request $request,
        OperationStatusRepository $operationStatusRepository,
        RouteStopRepository $routeStopRepository,
        PortFilterResolver $portFilterResolver,
        PortAlertSummaryBuilder $portAlertSummaryBuilder,
    ): Response {
        $today      = new \DateTimeImmutable('today');
        $boardStops = $routeStopRepository->findBoardStops();
        $fullBoard  = $this->buildFullBoard($boardStops, $today);

        // トップはクエリを見ず Cookie だけを読む（保存・リダイレクトはしない）
        $resolution = $portFilterResolver->resolveFromCookie($request, $boardStops);
        $savedToday = $resolution->filter->isActive() ? ($fullBoard->filter($resolution->filter)->days[0] ?? null) : null;

        [$companies, $idleCompanies] = $this->splitIdleCompanies(
            $operationStatusRepository->findTodayByAllCompanies(),
            $fullBoard->days[0] ?? null,
        );

        $response = $this->render('status/index.html.twig', [
            // 要約は常に全港・4日分（Cookie では絞り込まない）
            'summary'         => $portAlertSummaryBuilder->build($fullBoard, PortFilter::none()),
            'portFilter'      => $resolution->filter,
            'portOptions'     => $portFilterResolver->departurePorts($boardStops),
            'savedToday'      => $savedToday,
            'moreUrl'         => $portFilterResolver->moreUrl($resolution->filter, $boardStops),
            'companies'       => $companies,
            'idleCompanies'   => $idleCompanies,
            'routeBadges'     => $this->routeBadges($companies, $fullBoard->days[0] ?? null),
            'routesWithExtra' => $this->routesWithExtra($companies, $fullBoard),
            'today'           => $today,
            'now'             => new \DateTimeImmutable(),
        ]);

        if ($resolution->cookie !== null) {
            $response->headers->setCookie($resolution->cookie);
        }

        return $this->varyByCookie($response);
    }

    /**
     * 本日運航なしの会社を分ける（FR-018）。航路がすべて no_service で、今日の港別ボードにもその会社の便が無い会社。
     *
     * 航路単位の no_service は「始発港を今日出る便が無い」という意味で、前日に始発港を出た便が今日途中の港を出ることがある。
     * だから港別ボードの便（発表済み・運航予定）も見る。航路が無い会社・情報なしの航路がある会社はカードのまま。
     *
     * @param array<int, array{company: FerryCompany, routes: array<int, array{route: \App\Entity\Route, status: ?OperationStatus}>}> $companies
     *
     * @return array{0: list<array{company: FerryCompany, routes: array<int, array{route: \App\Entity\Route, status: ?OperationStatus}>}>, 1: list<FerryCompany>}
     */
    private function splitIdleCompanies(array $companies, ?PortBoardDay $today): array
    {
        $active = [];
        $idle   = [];
        foreach ($companies as $companyData) {
            $routes  = $companyData['routes'];
            $running = array_filter(
                $routes,
                static fn (array $r) => $r['status']?->getStatus() !== OperationStatusEnum::NoService,
            );
            if ($routes !== [] && $running === [] && !$today?->hasDeparturesOf($companyData['company']->getId())) {
                $idle[] = $companyData['company'];
            } else {
                $active[] = $companyData;
            }
        }

        return [$active, $idle];
    }

    /**
     * 航路のバッジを、航路単位の状態から変えるもの（会社カード）。ここに無い航路は航路単位の状態をそのまま出す。
     *
     * 航路単位では no_service でも、今日その方向の便が途中の港を出る航路は、「— 便なし」と出さない（tasks T054a）。
     * 前日に始発港を出た便が今日途中の港を出る日は、その区間（始発港を除いた港を出る便）の状態を出す。
     * 全便が同じ状態ならそれを badge。バラけていて欠航・運休・条件付・遅延が混じれば changed（スケジュール変更）、
     * 混じらなければ通常運航 → 不明 → 運航予定の順で badge。
     * 臨時便以外の行が無く（始発港の行も見る）臨時便があれば「臨時便」の badge（13-marix-extra-voyages FR-014）。
     *
     * 今日その方向に臨時便がある航路は、ふだんのバッジが通常運航・運航予定なら changed（15-extra-voyage-badge）。
     * 欠航・運休・条件付・遅延・不明・便なし・臨時便だけの日は変えない。
     *
     * @param list<array{company: FerryCompany, routes: array<int, array{route: \App\Entity\Route, status: ?OperationStatus}>}> $companies
     *
     * @return array<int, array{kind: 'changed'|'badge', state: ?DepartureDisplayStateEnum, status: ?OperationStatusEnum}> [routeId => 表示]
     */
    private function routeBadges(array $companies, ?PortBoardDay $today): array
    {
        $result = [];
        if ($today === null) {
            return $result;
        }
        foreach ($companies as $companyData) {
            $companyId = $companyData['company']->getId();
            foreach ($companyData['routes'] as $routeId => $r) {
                $direction = $r['route']->getDirection();
                if ($direction === null) {
                    continue;
                }
                $hasExtra    = $today->firstExtraDepartureOf($companyId, $direction) !== null;
                $routeStatus = $r['status']?->getStatus();

                // ふだんのバッジ：航路単位が便なしのときは、途中の港の便から決める。ここに無ければ航路単位の状態
                $display = null;
                if ($routeStatus === OperationStatusEnum::NoService) {
                    if ($hasExtra && !$today->hasRegularDeparturesOf($companyId, $direction)) {
                        $result[$routeId] = ['kind' => 'badge', 'state' => null, 'status' => OperationStatusEnum::Extra];

                        continue;
                    }
                    $display = $this->midwayDisplay($today->midwayDeparturesOf($companyId, $direction));
                }

                // 臨時便がある日の通常運航・運航予定は「スケジュール変更」にする
                if ($hasExtra && $this->isCalmBadge($display, $routeStatus)) {
                    $display = ['kind' => 'changed', 'state' => null, 'status' => null];
                }
                if ($display !== null) {
                    $result[$routeId] = $display;
                }
            }
        }

        return $result;
    }

    /**
     * ふだんのバッジが通常運航・運航予定か（臨時便がある日にスケジュール変更へ変える対象）。
     *
     * @param array{kind: 'changed'|'badge', state: ?DepartureDisplayStateEnum, status: ?OperationStatusEnum}|null $display 途中の港から決めたバッジ。null なら航路単位の状態
     */
    private function isCalmBadge(?array $display, ?OperationStatusEnum $routeStatus): bool
    {
        if ($display === null) {
            return $routeStatus === OperationStatusEnum::Operating;
        }

        return $display['kind'] === 'badge'
            && ($display['status'] === OperationStatusEnum::Operating || $display['state'] === DepartureDisplayStateEnum::Scheduled);
    }

    /**
     * 今日その方向に臨時便がある航路の、いちばん早い臨時便（会社カードの「◆ 臨時便 鹿児島 16:00発」。12-marue-extra-voyages FR-016）。
     * 臨時便の行に抜港のフラグがあれば「・抜港あり」を足す（16-extra-skip-flag）。
     *
     * @param list<array{company: FerryCompany, routes: array<int, array{route: \App\Entity\Route, status: ?OperationStatus}>}> $companies
     *
     * @return array<int, PortBoardExtraDeparture> [routeId => 臨時便]
     */
    private function routesWithExtra(array $companies, PortBoard $board): array
    {
        $result = [];
        $today  = $board->days[0] ?? null;
        if ($today === null) {
            return $result;
        }
        foreach ($companies as $companyData) {
            foreach ($companyData['routes'] as $routeId => $r) {
                $direction = $r['route']->getDirection();
                if ($direction === null) {
                    continue;
                }
                $extra = $today->firstExtraDepartureOf($companyData['company']->getId(), $direction);
                if ($extra !== null) {
                    $result[$routeId] = $extra;
                }
            }
        }

        return $result;
    }

    /**
     * @param list<PortBoardEntry> $entries
     *
     * @return array{kind: 'changed'|'badge', state: ?DepartureDisplayStateEnum, status: ?OperationStatusEnum}|null 便が無ければ null
     */
    private function midwayDisplay(array $entries): ?array
    {
        if ($entries === []) {
            return null;
        }
        // 臨時便の行を除いて決める（臨時便は会社カードの専用の1行でも伝える）。
        // 臨時便がある日の通常運航・運航予定は routeBadges() でスケジュール変更にする。臨時便しか無いときだけ「臨時便」のバッジにする
        $regular = array_values(array_filter($entries, static fn (PortBoardEntry $e) => $e->status !== OperationStatusEnum::Extra));
        if ($regular === []) {
            return ['kind' => 'badge', 'state' => null, 'status' => OperationStatusEnum::Extra];
        }
        $entries = $regular;
        // 全部同じ状態ならそれを出す（途中の港が1つで欠航なら「欠航」）
        $first = $entries[0];
        if (array_filter($entries, static fn (PortBoardEntry $e) => $e->state !== $first->state || $e->status !== $first->status) === []) {
            return ['kind' => 'badge', 'state' => $first->state === DepartureDisplayStateEnum::Scheduled ? $first->state : null, 'status' => $first->status];
        }
        // 状態がバラけていて、欠航・運休・条件付・遅延が混じる
        if (array_filter($entries, static fn (PortBoardEntry $e) => $e->isAlert()) !== []) {
            return ['kind' => 'changed', 'state' => null, 'status' => null];
        }

        $statuses = array_map(static fn (PortBoardEntry $e) => $e->status, $entries);
        foreach ([OperationStatusEnum::Operating, OperationStatusEnum::Unknown] as $status) {
            if (\in_array($status, $statuses, true)) {
                return ['kind' => 'badge', 'state' => null, 'status' => $status];
            }
        }

        return ['kind' => 'badge', 'state' => DepartureDisplayStateEnum::Scheduled, 'status' => null];
    }

    #[Route('/company/{id}', name: 'app_status_company')]
    public function company(
        int $id,
        FerryCompanyRepository $ferryCompanyRepository,
        OperationStatusRepository $operationStatusRepository,
        RouteStopRepository $routeStopRepository,
        CompanyDaysBuilder $companyDaysBuilder,
    ): Response {
        $company = $ferryCompanyRepository->find($id);
        // 無効な会社は港別ボードにも共通ヘッダーにも出ないので、ページも出さない
        if ($company === null || !$company->isActive()) {
            throw $this->createNotFoundException("フェリー会社 ID:{$id} は存在しません。");
        }

        $today    = new \DateTimeImmutable('today');
        $statuses = $this->departureStatusRepository->findForBoard($today, PortBoardBuilder::DAYS);

        return $this->render('status/company.html.twig', [
            'company'     => $company,
            'breadcrumbs' => $this->breadcrumbs([[$company->getName(), 'app_status_company', ['id' => $company->getId()]]]),
            'days'        => $companyDaysBuilder->build(
                $company->getId(),
                $this->buildFullBoard($routeStopRepository->findBoardStops(), $today, $statuses),
                $statuses,
                $operationStatusRepository->findUpcomingByCompany($company, $today, PortBoardBuilder::DAYS),
            ),
            'now' => new \DateTimeImmutable(),
        ]);
    }

    #[Route('/ports', name: 'app_status_ports')]
    public function ports(
        Request $request,
        RouteStopRepository $routeStopRepository,
        PortFilterResolver $portFilterResolver,
        PortAlertSummaryBuilder $portAlertSummaryBuilder,
    ): Response {
        $boardStops = $routeStopRepository->findBoardStops();
        $resolution = $portFilterResolver->resolve($request, $boardStops);

        // 古い URL（/ports?port=<id>）は港のページへ。検索エンジンとブックマークを新しい URL に移す
        if ($resolution->redirectTo !== null) {
            $response = new RedirectResponse($resolution->redirectTo, Response::HTTP_MOVED_PERMANENTLY);
            if ($resolution->cookie !== null) {
                $response->headers->setCookie($resolution->cookie);
            }

            return $this->varyByCookie($response);
        }

        return $this->renderPorts($resolution, null, $boardStops, $portFilterResolver, $portAlertSummaryBuilder);
    }

    /** 港ごとのページ（検索で島の名前から来る人向け。18-port-seo-pages） */
    #[Route('/ports/{slug}', name: 'app_status_port', requirements: ['slug' => '[a-z][a-z0-9-]*'], methods: ['GET'])]
    public function port(
        string $slug,
        Request $request,
        RouteStopRepository $routeStopRepository,
        PortFilterResolver $portFilterResolver,
        PortAlertSummaryBuilder $portAlertSummaryBuilder,
        PortGuideBuilder $portGuideBuilder,
    ): Response {
        // 航路のクエリは 1 回だけ。港ボードの区切りと案内文の両方に使う（specs/22-port-search-ranking research R1）
        $routes     = $routeStopRepository->findActiveRoutes();
        $boardStops = $routeStopRepository->findBoardStops($routes);
        $port       = $portFilterResolver->findDeparturePortBySlug($boardStops, $slug);
        if ($port === null) {
            throw $this->createNotFoundException("港 {$slug} は存在しません。");
        }

        return $this->renderPorts(
            $portFilterResolver->resolveForPort($request, $boardStops, $port),
            $port,
            $boardStops,
            $portFilterResolver,
            $portAlertSummaryBuilder,
            $portGuideBuilder->build($port, $routes, $portFilterResolver->departurePorts($boardStops)),
        );
    }

    /**
     * @param list<array{direction: RouteDirectionEnum, departurePorts: list<Port>, arrivalPort: Port, routeIds: list<int>, boardingPlaces: array<int, array<int, string>>}> $boardStops
     */
    private function renderPorts(
        PortFilterResolution $resolution,
        ?Port $currentPort,
        array $boardStops,
        PortFilterResolver $portFilterResolver,
        PortAlertSummaryBuilder $portAlertSummaryBuilder,
        ?PortGuide $portGuide = null,
    ): Response {
        $today     = new \DateTimeImmutable('today');
        $fullBoard = $this->buildFullBoard($boardStops, $today);

        $response = $this->render('status/ports.html.twig', [
            'board'       => $fullBoard->filter($resolution->filter),
            'fullBoard'   => $fullBoard,
            'portFilter'  => $resolution->filter,
            'currentPort' => $currentPort,
            'portGuide'   => $portGuide,
            'breadcrumbs' => $this->breadcrumbs(array_merge(
                [['港別', 'app_status_ports', []]],
                $currentPort !== null ? [[$currentPort->getDisplayName(), 'app_status_port', ['slug' => $currentPort->getSlug()]]] : [],
            )),
            'summary'     => $portAlertSummaryBuilder->build($fullBoard, $resolution->filter),
            'portOptions' => $portFilterResolver->departurePorts($boardStops),
            'today'       => $today,
            'now'         => new \DateTimeImmutable(),
        ]);

        if ($resolution->cookie !== null) {
            $response->headers->setCookie($resolution->cookie);
        }

        return $this->varyByCookie($response);
    }

    /** 港別ページの絞り込みフォーム。表示・保存・保存を解除のどれも GET /ports にリダイレクトする（PRG） */
    #[Route('/ports/filter', name: 'app_status_ports_filter', methods: ['POST'])]
    public function portsFilter(
        Request $request,
        RouteStopRepository $routeStopRepository,
        PortFilterResolver $portFilterResolver,
    ): Response {
        $resolution = $portFilterResolver->submit(
            $request,
            $routeStopRepository->findBoardStops(),
            $this->isCsrfTokenValid(PortFilterResolver::COOKIE_NAME, (string) $request->request->get('_token')),
        );

        $response = new RedirectResponse($resolution->redirectTo ?? $this->generateUrl('app_status_ports'), Response::HTTP_SEE_OTHER);
        if ($resolution->cookie !== null) {
            $response->headers->setCookie($resolution->cookie);
        }

        return $this->varyByCookie($response);
    }

    /**
     * 全港・今日〜3日先のボード。$statuses を渡せばそれで作る（会社別ページは同じ行を日付の状態の判定にも使うため）。
     *
     * @param list<array{direction: RouteDirectionEnum, departurePorts: list<Port>, arrivalPort: Port, routeIds: list<int>, boardingPlaces: array<int, array<int, string>>}> $boardStops
     * @param list<\App\Entity\DepartureStatus>|null $statuses
     */
    private function buildFullBoard(array $boardStops, \DateTimeImmutable $today, ?array $statuses = null): PortBoard
    {
        return $this->portBoardBuilder->build(
            $boardStops,
            $statuses ?? $this->departureStatusRepository->findForBoard($today, PortBoardBuilder::DAYS),
            $today,
            PortBoardBuilder::DAYS,
        );
    }

    /** Cookie で中身が変わるページを共有キャッシュに載せない（research R15） */
    /**
     * 「ホーム」から始まるパンくず。最後の段がいま見ているページ（specs/22-port-search-ranking research R8）。
     * URL は canonical と同じくクエリ無しの絶対 URL（FR-014・FR-015）。
     *
     * @param list<array{0: string, 1: string, 2: array<string, mixed>}> $items [表示名, ルート名, ルートの引数]
     *
     * @return list<Breadcrumb>
     */
    private function breadcrumbs(array $items): array
    {
        $items  = [['ホーム', 'app_status_index', []], ...$items];
        $last   = \count($items) - 1;
        $result = [];
        foreach ($items as $i => [$name, $route, $params]) {
            $result[] = new Breadcrumb($name, $this->generateUrl($route, $params, UrlGeneratorInterface::ABSOLUTE_URL), $i === $last);
        }

        return $result;
    }

    private function varyByCookie(Response $response): Response
    {
        $response->setPrivate();
        $response->setVary('Cookie', false);

        return $response;
    }
}
