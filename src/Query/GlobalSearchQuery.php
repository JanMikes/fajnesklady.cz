<?php

declare(strict_types=1);

namespace App\Query;

use App\Enum\BankTransactionStatus;
use App\Repository\ContractRepository;
use App\Repository\GlobalSearchRepository;
use App\Repository\OrderRepository;
use App\Repository\StorageRepository;
use App\Service\Customer\CustomerDisplayName;
use App\Service\Order\OrderStatusBadge;
use App\Service\Storage\StorageOccupancyService;
use App\Value\SearchTerm;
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
    private const int BANK_LIMIT = 4;

    /** Default group order; a stronger top hit moves a group ahead (see {@see self::sortGroups()}). */
    private const array GROUP_ORDER = ['orders', 'customers', 'storages', 'places', 'bank'];

    public function __construct(
        private GlobalSearchRepository $repository,
        private StorageRepository $storageRepository,
        private OrderRepository $orderRepository,
        private ContractRepository $contractRepository,
        private OrderStatusBadge $orderStatusBadge,
        private StorageOccupancyService $occupancyService,
        private UrlGeneratorInterface $urlGenerator,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(GlobalSearch $query): GlobalSearchResult
    {
        $term = $query->term;
        $isAdmin = null === $query->landlordScope;

        $groups = array_filter([
            $this->orders($query),
            $this->customers($query),
            $this->storages($query),
            $this->places($query),
            // Bank data is admin-only: landlords have no bank page and no scope on it.
            $isAdmin ? $this->bankTransactions($query) : null,
        ]);

        return new GlobalSearchResult($term->raw, $this->sortGroups(array_values($groups)));
    }

    private function orders(GlobalSearch $query): ?GlobalSearchGroup
    {
        $term = $query->term;
        $isAdmin = null === $query->landlordScope;
        $now = $this->clock->now();
        $rows = $this->repository->searchOrders($term, $query->landlordScope, self::ORDER_LIMIT);

        // Status, flags and dates follow the admin / landlord order lists:
        // the CONTRACT state (a prolonged or terminated rental), never the bare
        // order-flow "Dokončeno".
        $orderIds = array_map(static fn (array $row): Uuid => Uuid::fromString($row['id']), $rows);
        $orders = $this->orderRepository->findByIds($orderIds);
        $contracts = $this->contractRepository->findByOrderIds($orderIds);
        $overdue = array_flip($this->contractRepository->findOverdueContractIds($now, $orderIds));

        $hits = [];
        foreach ($rows as $row) {
            $order = $orders[$row['id']] ?? null;
            if (null === $order) {
                continue;
            }
            $contract = $contracts[$row['id']] ?? null;
            $status = $this->orderStatusBadge->resolve($order, $contract, lookUpContract: false);

            $meta = ['Č. '.strtoupper(substr($row['id'], 0, 8))];
            // Found through its contract number / id → say so, the numbers differ.
            if (null !== $term->idKey && null !== $row['contract_key'] && str_starts_with($row['contract_key'], $term->idKey)
                && !str_starts_with(str_replace('-', '', $row['id']), $term->idKey)) {
                array_unshift($meta, 'Smlouva '.strtoupper(substr($row['contract_key'], 0, 8)));
            }
            if (null !== $row['variable_symbol']) {
                $meta[] = 'VS '.$row['variable_symbol'];
            }
            $meta[] = $this->rentalPeriod($order->startDate, $order->endDate, $contract);

            $title = CustomerDisplayName::resolve(trim($row['first_name'].' '.$row['last_name']), $row['company_name']);
            $subtitle = sprintf('Jednotka %s · %s · %s', $row['storage_number'], $row['storage_type_name'], $row['place_name']);

            // Matched on the customer's e-mail, which an order row doesn't
            // show? Show it, so it's clear (and highlighted) why it matched.
            if ($this->matchesOnlyHidden($term, $title.' '.$subtitle.' '.implode(' ', $meta), $row['email'])) {
                $meta[] = $row['email'];
            }

            // Same extra badges as the admin order list.
            $flags = [];
            if (null !== $order->paidThroughDate) {
                $flags[] = ['label' => 'Předplaceno do '.$order->paidThroughDate->format('j. n. Y'), 'tone' => GlobalSearchHit::TONE_BLUE];
            }
            if (null !== $contract && ($contract->outstandingDebtAmount ?? 0) > 0) {
                $flags[] = ['label' => 'Dluh '.$this->formatAmount((int) $contract->outstandingDebtAmount).' Kč', 'tone' => GlobalSearchHit::TONE_RED];
            }
            if (null !== $contract && isset($overdue[$contract->id->toRfc4122()])) {
                $flags[] = ['label' => 'Po splatnosti', 'tone' => GlobalSearchHit::TONE_RED];
            }
            if (($order->onboardingDebtInHaler ?? 0) > 0 && null === $order->debtPaidAt) {
                $flags[] = ['label' => 'Onboarding dluh '.$this->formatAmount((int) $order->onboardingDebtInHaler).' Kč', 'tone' => GlobalSearchHit::TONE_AMBER];
            }

            $hits[] = new GlobalSearchHit(
                type: 'order',
                id: $row['id'],
                title: $title,
                url: $this->urlGenerator->generate($isAdmin ? 'admin_order_detail' : 'portal_landlord_order_detail', ['id' => $row['id']]),
                subtitle: $subtitle,
                meta: implode(' · ', $meta),
                badge: $status['label'],
                tone: 'yellow' === $status['tone'] ? GlobalSearchHit::TONE_AMBER : $status['tone'],
                flags: $flags,
                badgeTitle: $status['title'],
            );
        }

        // Only the admin order list takes a search parameter.
        return $this->group('orders', 'Objednávky', $hits, $rows, $isAdmin
            ? $this->urlGenerator->generate('admin_orders_list', ['q' => $term->raw])
            : null);
    }

    private function customers(GlobalSearch $query): ?GlobalSearchGroup
    {
        $isAdmin = null === $query->landlordScope;
        $rows = $this->repository->searchCustomers($query->term, $query->landlordScope, $this->clock->now(), self::CUSTOMER_LIMIT);

        $hits = [];
        foreach ($rows as $row) {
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

            $fullName = trim($row['first_name'].' '.$row['last_name']);
            $isStaff = $row['is_admin'] || $row['is_landlord'];

            $subtitle = array_filter([
                CustomerDisplayName::isCompany($row['company_name']) ? $fullName : null,
                $row['email'],
                $row['phone'],
            ]);

            $meta = array_filter([
                null !== $row['company_id'] && '' !== $row['company_id'] ? 'IČO '.$row['company_id'] : null,
                $row['active_contract_count'] > 0 ? $this->plural($row['active_contract_count'], 'aktivní smlouva', 'aktivní smlouvy', 'aktivních smluv') : null,
                // "0 objednávek" on an admin / landlord account is noise.
                $isStaff && 0 === $row['order_count'] ? null : $this->plural($row['order_count'], 'objednávka', 'objednávky', 'objednávek'),
            ]);

            [$badge, $tone] = match (true) {
                $row['deactivated'] => ['Deaktivován', GlobalSearchHit::TONE_RED],
                $isAdmin && $row['is_admin'] => ['Admin', GlobalSearchHit::TONE_GRAY],
                $isAdmin && $row['is_landlord'] => ['Pronajímatel', GlobalSearchHit::TONE_BLUE],
                $row['active_contract_count'] > 0 => ['Aktivní nájem', GlobalSearchHit::TONE_GREEN],
                default => [null, GlobalSearchHit::TONE_GRAY],
            };

            $hits[] = new GlobalSearchHit(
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

        return $this->group('customers', 'Zákazníci', $hits, $rows, $isAdmin
            ? $this->urlGenerator->generate('portal_users_list', ['q' => $query->term->raw])
            : null);
    }

    private function storages(GlobalSearch $query): ?GlobalSearchGroup
    {
        $isAdmin = null === $query->landlordScope;
        $now = $this->clock->now();

        // Badge, tenant and link come from the same occupancy model as the
        // storage list (contracts / pending orders / blocks as of today) — the
        // stored `storage.status` column can lag behind it.
        $rows = $this->repository->searchStorages($query->term, $query->landlordScope, $now, self::STORAGE_LIMIT);
        $entities = $this->storageRepository->findByIds(array_map(
            static fn (array $row): Uuid => Uuid::fromString($row['id']),
            $rows,
        ));
        $views = $this->occupancyService->currentViews(array_values($entities), $now);

        $hits = [];
        foreach ($rows as $row) {
            $view = $views[$row['id']] ?? null;
            if (null === $view) {
                continue;
            }

            $runningOrder = $view->currentContract->order ?? $view->currentOrder;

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
                ? $this->urlGenerator->generate($isAdmin ? 'admin_order_detail' : 'portal_landlord_order_detail', ['id' => $runningOrder->id->toRfc4122()])
                : $this->urlGenerator->generate('portal_storages_edit', ['id' => $row['id']]);

            $hits[] = new GlobalSearchHit(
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

        return $this->group('storages', 'Skladovací jednotky', $hits, $rows);
    }

    private function places(GlobalSearch $query): ?GlobalSearchGroup
    {
        $rows = $this->repository->searchPlaces($query->term, $query->landlordScope, self::PLACE_LIMIT);

        $hits = [];
        foreach ($rows as $row) {
            $hits[] = new GlobalSearchHit(
                type: 'place',
                id: $row['id'],
                title: $row['name'],
                url: $this->urlGenerator->generate('portal_places_detail', ['id' => $row['id']]),
                subtitle: implode(', ', array_filter([$row['address'], $row['city']])),
                badge: $row['is_active'] ? null : 'Neaktivní',
                tone: GlobalSearchHit::TONE_GRAY,
            );
        }

        return $this->group('places', 'Pobočky', $hits, $rows);
    }

    private function bankTransactions(GlobalSearch $query): ?GlobalSearchGroup
    {
        $rows = $this->repository->searchBankTransactions($query->term, self::BANK_LIMIT);

        $hits = [];
        foreach ($rows as $row) {
            $status = BankTransactionStatus::from($row['status']);

            // The bank page hides ignored rows under "all", so link the tab the
            // row is actually listed in; the anchor scrolls to + highlights it.
            $url = $this->urlGenerator->generate('admin_bank_payments', BankTransactionStatus::IGNORED === $status ? ['filter' => 'ignored'] : [])
                .'#tx-'.$row['id'];

            $hits[] = new GlobalSearchHit(
                type: 'bank',
                id: $row['id'],
                title: sprintf('%s Kč · %s', $this->formatAmount($row['amount']), $row['sender_name'] ?? 'neznámý odesílatel'),
                url: $url,
                subtitle: implode(' · ', array_filter([
                    (new \DateTimeImmutable($row['transaction_date']))->format('j. n. Y'),
                    null !== $row['variable_symbol'] ? 'VS '.$row['variable_symbol'] : 'bez VS',
                    $row['sender_account_number'],
                ])),
                badge: $status->label(),
                tone: match ($status) {
                    BankTransactionStatus::MATCHED => GlobalSearchHit::TONE_GREEN,
                    BankTransactionStatus::UNMATCHED => GlobalSearchHit::TONE_AMBER,
                    BankTransactionStatus::AMOUNT_MISMATCH => GlobalSearchHit::TONE_RED,
                    BankTransactionStatus::IGNORED => GlobalSearchHit::TONE_GRAY,
                },
            );
        }

        return $this->group('bank', 'Bankovní platby', $hits, $rows, $this->urlGenerator->generate('admin_bank_payments'));
    }

    /**
     * @param list<GlobalSearchHit>                    $hits
     * @param list<array{score: int, total: int, ...}> $rows
     */
    private function group(string $key, string $label, array $hits, array $rows, ?string $moreUrl = null): ?GlobalSearchGroup
    {
        if ([] === $hits) {
            return null;
        }

        $total = $rows[0]['total'] ?? count($hits);

        return new GlobalSearchGroup(
            key: $key,
            label: $label,
            hits: $hits,
            total: max($total, count($hits)),
            topScore: $rows[0]['score'] ?? 0,
            // The link only matters when the palette had to cut the list short.
            moreUrl: $total > count($hits) ? $moreUrl : null,
        );
    }

    /**
     * Default order is {@see self::GROUP_ORDER}; a group whose best hit is a
     * stronger identifier match moves ahead (stable), so typing "24" leads
     * with unit 24 and pasting a link leads with what it points to.
     *
     * @param list<GlobalSearchGroup> $groups
     *
     * @return list<GlobalSearchGroup>
     */
    private function sortGroups(array $groups): array
    {
        $position = array_flip(self::GROUP_ORDER);

        usort($groups, static fn (GlobalSearchGroup $a, GlobalSearchGroup $b): int => [$b->topScore, $position[$a->key]] <=> [$a->topScore, $position[$b->key]]);

        return $groups;
    }

    /**
     * True when some search token is absent from the visible text but occurs
     * in $hidden — i.e. the row matched on a field it doesn't display.
     */
    private function matchesOnlyHidden(SearchTerm $term, string $visible, string $hidden): bool
    {
        $visible = SearchTerm::fold($visible);
        $hidden = SearchTerm::fold($hidden);

        foreach ($term->tokens as $token) {
            $plain = stripcslashes($token);
            if (!str_contains($visible, $plain) && str_contains($hidden, $plain)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The contract's term when there is one (a prolongation moves its end,
     * the order keeps the originally ordered dates), plus when it ended early.
     */
    private function rentalPeriod(\DateTimeImmutable $orderStart, ?\DateTimeImmutable $orderEnd, ?\App\Entity\Contract $contract): string
    {
        $start = $contract->startDate ?? $orderStart;
        $end = null !== $contract ? $contract->endDate : $orderEnd;

        $period = null === $end
            ? sprintf('od %s (doba neurčitá)', $start->format('j. n. Y'))
            : sprintf('%s – %s', $start->format('j. n. Y'), $end->format('j. n. Y'));

        if (null !== $contract?->terminatedAt) {
            $period .= ' · ukončeno '.$contract->terminatedAt->format('j. n. Y');
        } elseif (null !== $contract?->terminatesAt) {
            $period .= ' · končí '.$contract->terminatesAt->format('j. n. Y');
        }

        return $period;
    }

    private function formatAmount(int $haler): string
    {
        $decimals = 0 === $haler % 100 ? 0 : 2;

        return number_format($haler / 100, $decimals, ',', ' ');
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
