<?php

declare(strict_types=1);

namespace App\Query;

use App\Enum\OrderStatus;
use App\Repository\GlobalSearchRepository;
use App\Repository\StorageRepository;
use App\Service\Customer\CustomerDisplayName;
use App\Service\Storage\StorageOccupancyService;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
final readonly class GlobalSearchQuery
{
    private const int ORDER_LIMIT = 6;
    private const int CUSTOMER_LIMIT = 5;
    private const int STORAGE_LIMIT = 5;
    private const int PLACE_LIMIT = 3;

    public function __construct(
        private GlobalSearchRepository $repository,
        private StorageRepository $storageRepository,
        private StorageOccupancyService $occupancyService,
        private UrlGeneratorInterface $urlGenerator,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(GlobalSearch $query): GlobalSearchResult
    {
        $term = $query->term;
        $scope = $query->landlordScope;
        $isAdmin = null === $scope;
        $now = $this->clock->now();

        $topScores = [];

        $orders = [];
        foreach ($this->repository->searchOrders($term, $scope, self::ORDER_LIMIT) as $row) {
            $topScores['orders'] ??= (int) $row['score'];
            $status = OrderStatus::from($row['status']);

            $meta = ['Č. '.strtoupper(substr($row['id'], 0, 8))];
            // Found through its contract number / id → say so, the numbers differ.
            if (null !== $term->idKey && null !== $row['contract_key'] && str_starts_with($row['contract_key'], $term->idKey)
                && !str_starts_with(str_replace('-', '', $row['id']), $term->idKey)) {
                array_unshift($meta, 'Smlouva '.strtoupper(substr($row['contract_key'], 0, 8)));
            }
            if (null !== $row['variable_symbol']) {
                $meta[] = 'VS '.$row['variable_symbol'];
            }
            $meta[] = $this->formatPeriod($row['start_date'], $row['end_date']);

            $orders[] = new GlobalSearchHit(
                type: 'order',
                id: $row['id'],
                title: CustomerDisplayName::resolve(trim($row['first_name'].' '.$row['last_name']), $row['company_name']),
                url: $this->urlGenerator->generate($isAdmin ? 'admin_order_detail' : 'portal_landlord_order_detail', ['id' => $row['id']]),
                subtitle: sprintf('Jednotka %s · %s · %s', $row['storage_number'], $row['storage_type_name'], $row['place_name']),
                meta: implode(' · ', $meta),
                badge: $status->label(),
                tone: $this->orderTone($status),
            );
        }

        $customers = [];
        foreach ($this->repository->searchCustomers($term, $scope, $now, self::CUSTOMER_LIMIT) as $row) {
            // Landlords have no customer page — the hit opens the customer's
            // newest order on one of the landlord's storages (always present,
            // the landlord scope requires one).
            if ($isAdmin) {
                $url = $this->urlGenerator->generate('portal_users_view', ['id' => $row['id']]);
            } elseif (null !== $row['latest_order_id']) {
                $url = $this->urlGenerator->generate('portal_landlord_order_detail', ['id' => $row['latest_order_id']]);
            } else {
                continue;
            }

            $topScores['customers'] ??= $row['score'];
            $fullName = trim($row['first_name'].' '.$row['last_name']);
            $isCompany = CustomerDisplayName::isCompany($row['company_name']);

            $subtitle = array_filter([
                $isCompany ? $fullName : null,
                $row['email'],
                $row['phone'],
            ]);

            $meta = array_filter([
                null !== $row['company_id'] && '' !== $row['company_id'] ? 'IČO '.$row['company_id'] : null,
                $row['active_contract_count'] > 0 ? $this->plural($row['active_contract_count'], 'aktivní smlouva', 'aktivní smlouvy', 'aktivních smluv') : null,
                $this->plural($row['order_count'], 'objednávka', 'objednávky', 'objednávek'),
            ]);

            [$badge, $tone] = match (true) {
                $row['deactivated'] => ['Deaktivován', GlobalSearchHit::TONE_RED],
                $row['active_contract_count'] > 0 => ['Aktivní nájem', GlobalSearchHit::TONE_GREEN],
                default => [null, GlobalSearchHit::TONE_GRAY],
            };

            $customers[] = new GlobalSearchHit(
                type: 'customer',
                id: $row['id'],
                title: CustomerDisplayName::resolve($fullName, $row['company_name']),
                url: $url,
                subtitle: implode(' · ', $subtitle),
                meta: implode(' · ', $meta),
                badge: $badge,
                tone: $tone,
            );
        }

        // Badge, tenant and link come from the same occupancy model as the
        // storage list (contracts / pending orders / blocks as of today) — the
        // stored `storage.status` column can lag behind it.
        $storageRows = $this->repository->searchStorages($term, $scope, $now, self::STORAGE_LIMIT);
        $storageEntities = $this->storageRepository->findByIds(array_map(
            static fn (array $row): Uuid => Uuid::fromString($row['id']),
            $storageRows,
        ));
        $views = $this->occupancyService->currentViews(array_values($storageEntities), $now);

        $storages = [];
        foreach ($storageRows as $row) {
            $view = $views[$row['id']] ?? null;
            if (null === $view) {
                continue;
            }
            $topScores['storages'] ??= $row['score'];

            $runningOrder = $view->currentContract->order ?? $view->currentOrder;
            $orderRoute = $isAdmin ? 'admin_order_detail' : 'portal_landlord_order_detail';

            [$badge, $tone] = match (true) {
                null !== $view->currentContract && $view->isTerminating => ['Končí', GlobalSearchHit::TONE_AMBER],
                null !== $view->currentContract => ['Obsazená', GlobalSearchHit::TONE_BLUE],
                null !== $view->currentOrder => ['Rezervovaná', GlobalSearchHit::TONE_AMBER],
                $view->isBlocked => ['Blokovaná', GlobalSearchHit::TONE_GRAY],
                default => ['Volná', GlobalSearchHit::TONE_GREEN],
            };

            $meta = null;
            if (null !== $view->tenantName) {
                $meta = 'Nájemce: '.$view->tenantName;
                if (null !== $view->rentedUntil) {
                    $meta .= ' · do '.$view->rentedUntil->format('j. n. Y');
                }
            } elseif (null !== $view->nextBookedFrom) {
                $meta = 'Rezervováno od '.$view->nextBookedFrom->format('j. n. Y');
            }

            // A rented / reserved unit opens its order — that is what people
            // look a unit up for. A free or blocked one opens the unit itself.
            $url = null !== $runningOrder
                ? $this->urlGenerator->generate($orderRoute, ['id' => $runningOrder->id->toRfc4122()])
                : $this->urlGenerator->generate('portal_storages_edit', ['id' => $row['id']]);

            $storages[] = new GlobalSearchHit(
                type: 'storage',
                id: $row['id'],
                title: sprintf('Jednotka %s', $row['number']),
                url: $url,
                subtitle: sprintf('%s · %s', $row['storage_type_name'], $row['place_name']),
                meta: $meta,
                badge: $badge,
                tone: $tone,
            );
        }

        $places = [];
        foreach ($this->repository->searchPlaces($term, $scope, self::PLACE_LIMIT) as $row) {
            $topScores['places'] ??= $row['score'];

            $places[] = new GlobalSearchHit(
                type: 'place',
                id: $row['id'],
                title: $row['name'],
                url: $this->urlGenerator->generate('portal_places_detail', ['id' => $row['id']]),
                subtitle: implode(', ', array_filter([$row['address'], $row['city']])),
                badge: $row['is_active'] ? null : 'Neaktivní',
                tone: GlobalSearchHit::TONE_GRAY,
            );
        }

        return new GlobalSearchResult(
            query: $term->raw,
            orders: $orders,
            customers: $customers,
            storages: $storages,
            places: $places,
            groupOrder: $this->groupOrder($topScores),
        );
    }

    /**
     * Default order is orders → customers → storages → places; a group whose
     * best hit is a stronger identifier match moves ahead (stable sort, so
     * ties keep the default order). Typing "24" therefore leads with unit 24.
     *
     * @param array<string, int> $topScores
     *
     * @return list<string>
     */
    private function groupOrder(array $topScores): array
    {
        $order = ['orders', 'customers', 'storages', 'places'];

        usort($order, static fn (string $a, string $b): int => ($topScores[$b] ?? -1) <=> ($topScores[$a] ?? -1));

        return $order;
    }

    private function formatPeriod(string $start, ?string $end): string
    {
        $from = (new \DateTimeImmutable($start))->format('j. n. Y');

        if (null === $end) {
            return sprintf('od %s (doba neurčitá)', $from);
        }

        return sprintf('%s – %s', $from, (new \DateTimeImmutable($end))->format('j. n. Y'));
    }

    private function orderTone(OrderStatus $status): string
    {
        return match ($status) {
            OrderStatus::PAID => GlobalSearchHit::TONE_GREEN,
            OrderStatus::CREATED, OrderStatus::RESERVED, OrderStatus::AWAITING_PAYMENT => GlobalSearchHit::TONE_AMBER,
            OrderStatus::COMPLETED => GlobalSearchHit::TONE_BLUE,
            OrderStatus::CANCELLED, OrderStatus::EXPIRED => GlobalSearchHit::TONE_GRAY,
        };
    }

    private function plural(int $count, string $one, string $few, string $many): string
    {
        return sprintf('%d %s', $count, match (true) {
            1 === $count => $one,
            $count >= 2 && $count <= 4 => $few,
            default => $many,
        });
    }
}
