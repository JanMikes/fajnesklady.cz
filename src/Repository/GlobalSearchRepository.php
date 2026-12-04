<?php

declare(strict_types=1);

namespace App\Repository;

use App\Enum\OrderStatus;
use App\Value\SearchTerm;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Read-only SQL behind the portal global search (⌘K).
 *
 * Every method takes `$landlordId`: `null` means unscoped (admin), a UUID
 * restricts the hits to what that landlord can open elsewhere in the portal —
 * the same rule the voters apply ({@see \App\Service\Security\OrderVoter},
 * {@see \App\Service\Security\StorageVoter}): the storage's `owner_id`.
 *
 * Each entity query is an inner SELECT exposing three helper columns, wrapped
 * by {@see self::fetch()}:
 *  - `haystack` — folded text; a row matches when EVERY token occurs in it
 *    (so "novák 24" narrows), or when the digits of a separated number do;
 *  - `id_keys`  — " key1 key2 …" dash-less UUIDs the row can be opened by
 *    (order + its contract, user, storage, place); a pasted UUID / URL or a
 *    typed prefix (order / contract number = first 8 chars) matches here;
 *  - `score`    — exact identifier > prefix > anything else.
 * An id hit outranks everything (110), so Enter opens what was pasted.
 *
 * Sensitive columns (lock codes, admin notes, bank details, birth dates) are
 * deliberately neither searched nor selected.
 */
final class GlobalSearchRepository
{
    private const int ID_MATCH_SCORE = 110;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * `contract_key` is the dash-less contract id (to tell the user a contract
     * number matched); GoPay ids are searchable for admins only.
     *
     * @return list<array{id: string, status: string, start_date: string, end_date: string|null, variable_symbol: string|null, first_name: string, last_name: string, company_name: string|null, email: string, storage_number: string, storage_type_name: string, place_name: string, contract_key: string|null, score: int, total: int}>
     */
    public function searchOrders(SearchTerm $term, ?Uuid $landlordId, int $limit): array
    {
        $haystack = SearchTerm::sqlFold("concat_ws(' ',
            substr(o.id::text, 1, 8), substr(c.id::text, 1, 8),
            o.variable_symbol,
            u.first_name, u.last_name, u.first_name || ' ' || u.last_name,
            u.email, u.company_name, u.company_id,
            regexp_replace(coalesce(u.phone, ''), '\\D', '', 'g'),
            s.number, p.name,
            (SELECT string_agg(i.invoice_number, ' ') FROM invoice i WHERE i.order_id = o.id),
            (SELECT string_agg(f.variable_symbol, ' ') FROM fine f WHERE f.contract_id = c.id),
            CASE WHEN CAST(:landlord AS uuid) IS NULL THEN concat_ws(' ',
                o.go_pay_payment_id, o.debt_go_pay_payment_id,
                (SELECT string_agg(i.go_pay_payment_id, ' ') FROM invoice i WHERE i.order_id = o.id),
                (SELECT string_agg(f.go_pay_payment_id, ' ') FROM fine f WHERE f.contract_id = c.id)
            ) END
        )");

        $inner = <<<SQL
            SELECT
                o.id::text AS id, o.status, o.start_date, o.end_date, o.variable_symbol, o.created_at,
                u.first_name, u.last_name, u.company_name, u.email,
                s.number AS storage_number, st.name AS storage_type_name, p.name AS place_name,
                replace(c.id::text, '-', '') AS contract_key,
                {$haystack} AS haystack,
                ' ' || replace(o.id::text, '-', '') || ' ' || coalesce(replace(c.id::text, '-', ''), '') AS id_keys,
                CASE
                    WHEN lower(o.variable_symbol) = :exact THEN 100
                    WHEN EXISTS (SELECT 1 FROM invoice i WHERE i.order_id = o.id AND lower(i.invoice_number) = :exact) THEN 90
                    WHEN lower(s.number) = :exact THEN 80
                    WHEN o.variable_symbol LIKE :prefix THEN 60
                    ELSE 0
                END AS score
            FROM orders o
            JOIN users u ON u.id = o.user_id
            JOIN storage s ON s.id = o.storage_id
            JOIN storage_type st ON st.id = s.storage_type_id
            JOIN place p ON p.id = s.place_id
            LEFT JOIN contract c ON c.order_id = o.id
            WHERE (CAST(:landlord AS uuid) IS NULL OR s.owner_id = CAST(:landlord AS uuid))
            SQL;

        $rows = $this->fetch(
            $inner,
            '(x.status IN (:terminal)) ASC, x.created_at DESC',
            $term,
            $landlordId,
            $limit,
            ['terminal' => [OrderStatus::COMPLETED->value, OrderStatus::CANCELLED->value, OrderStatus::EXPIRED->value]],
        );

        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'status' => (string) $row['status'],
            'start_date' => (string) $row['start_date'],
            'end_date' => self::nullableString($row['end_date']),
            'variable_symbol' => self::nullableString($row['variable_symbol']),
            'first_name' => (string) $row['first_name'],
            'last_name' => (string) $row['last_name'],
            'company_name' => self::nullableString($row['company_name']),
            'email' => (string) $row['email'],
            'storage_number' => (string) $row['storage_number'],
            'storage_type_name' => (string) $row['storage_type_name'],
            'place_name' => (string) $row['place_name'],
            'contract_key' => self::nullableString($row['contract_key']),
            'score' => (int) $row['score'],
            'total' => (int) $row['total'],
        ], $rows);
    }

    /**
     * For a landlord, only customers with at least one order on a storage the
     * landlord owns; `latest_order_id` is the newest such order (the landlord
     * has no customer page, so the hit opens that order).
     *
     * @return list<array{id: string, first_name: string, last_name: string, company_name: string|null, company_id: string|null, email: string, phone: string|null, deactivated: bool, is_admin: bool, is_landlord: bool, order_count: int, active_contract_count: int, latest_order_id: string|null, score: int, total: int}>
     */
    public function searchCustomers(SearchTerm $term, ?Uuid $landlordId, \DateTimeImmutable $now, int $limit): array
    {
        $haystack = SearchTerm::sqlFold("concat_ws(' ',
            u.first_name, u.last_name, u.first_name || ' ' || u.last_name,
            u.email, u.company_name, u.company_id, u.company_vat_id,
            regexp_replace(coalesce(u.phone, ''), '\\D', '', 'g')
        )");

        $scopedOrders = 'FROM orders o2 JOIN storage s2 ON s2.id = o2.storage_id
            WHERE o2.user_id = u.id AND (CAST(:landlord AS uuid) IS NULL OR s2.owner_id = CAST(:landlord AS uuid))';

        $inner = <<<SQL
            SELECT
                u.id::text AS id, u.first_name, u.last_name, u.company_name, u.company_id, u.email, u.phone,
                (u.deactivated_at IS NOT NULL) AS deactivated, u.created_at,
                (u.roles::jsonb @> '["ROLE_ADMIN"]'::jsonb) AS is_admin,
                (u.roles::jsonb @> '["ROLE_LANDLORD"]'::jsonb) AS is_landlord,
                (SELECT COUNT(*) {$scopedOrders}) AS order_count,
                (SELECT COUNT(*) FROM contract c JOIN storage s3 ON s3.id = c.storage_id
                    WHERE c.user_id = u.id AND c.terminated_at IS NULL
                      AND c.start_date <= :today AND c.end_date >= :today
                      AND (CAST(:landlord AS uuid) IS NULL OR s3.owner_id = CAST(:landlord AS uuid))
                ) AS active_contract_count,
                (SELECT o2.id::text {$scopedOrders} ORDER BY o2.created_at DESC LIMIT 1) AS latest_order_id,
                {$haystack} AS haystack,
                ' ' || replace(u.id::text, '-', '') AS id_keys,
                CASE
                    WHEN lower(u.email) = :exact OR u.company_id = :exact THEN 100
                    WHEN lower(u.email) LIKE :prefix THEN 60
                    WHEN {$this->fold('u.last_name')} LIKE :prefix OR {$this->fold('u.company_name')} LIKE :prefix THEN 50
                    WHEN {$this->fold('u.first_name')} LIKE :prefix THEN 40
                    ELSE 0
                END AS score
            FROM users u
            WHERE CAST(:landlord AS uuid) IS NULL OR EXISTS (SELECT 1 {$scopedOrders})
            SQL;

        $rows = $this->fetch(
            $inner,
            'x.active_contract_count DESC, x.order_count DESC, x.created_at DESC',
            $term,
            $landlordId,
            $limit,
            ['today' => $now->format('Y-m-d')],
        );

        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'first_name' => (string) $row['first_name'],
            'last_name' => (string) $row['last_name'],
            'company_name' => self::nullableString($row['company_name']),
            'company_id' => self::nullableString($row['company_id']),
            'email' => (string) $row['email'],
            'phone' => self::nullableString($row['phone']),
            'deactivated' => (bool) $row['deactivated'],
            'is_admin' => (bool) $row['is_admin'],
            'is_landlord' => (bool) $row['is_landlord'],
            'order_count' => (int) $row['order_count'],
            'active_contract_count' => (int) $row['active_contract_count'],
            'latest_order_id' => self::nullableString($row['latest_order_id']),
            'score' => (int) $row['score'],
            'total' => (int) $row['total'],
        ], $rows);
    }

    /**
     * `tenant_*` / `current_order_id` describe the contract running today, if any.
     *
     * @return list<array{id: string, number: string, status: string, storage_type_name: string, place_id: string, place_name: string, tenant_first_name: string|null, tenant_last_name: string|null, tenant_company_name: string|null, current_order_id: string|null, score: int, total: int}>
     */
    public function searchStorages(SearchTerm $term, ?Uuid $landlordId, \DateTimeImmutable $now, int $limit): array
    {
        $haystack = SearchTerm::sqlFold("concat_ws(' ',
            s.number, st.name, p.name, p.city,
            cu.first_name, cu.last_name, cu.company_name
        )");

        $inner = <<<SQL
            SELECT
                s.id::text AS id, s.number, s.status, st.name AS storage_type_name,
                p.id::text AS place_id, p.name AS place_name,
                cu.first_name AS tenant_first_name, cu.last_name AS tenant_last_name,
                cu.company_name AS tenant_company_name, cur.order_id AS current_order_id,
                {$haystack} AS haystack,
                ' ' || replace(s.id::text, '-', '') AS id_keys,
                CASE
                    WHEN lower(s.number) = :exact THEN 100
                    WHEN lower(s.number) LIKE :prefix THEN 70
                    ELSE 0
                END AS score
            FROM storage s
            JOIN storage_type st ON st.id = s.storage_type_id
            JOIN place p ON p.id = s.place_id
            LEFT JOIN LATERAL (
                SELECT c.user_id, c.order_id::text AS order_id FROM contract c
                WHERE c.storage_id = s.id AND c.terminated_at IS NULL
                  AND c.start_date <= :today AND c.end_date >= :today
                ORDER BY c.start_date DESC LIMIT 1
            ) cur ON TRUE
            LEFT JOIN users cu ON cu.id = cur.user_id
            WHERE s.deleted_at IS NULL
              AND (CAST(:landlord AS uuid) IS NULL OR s.owner_id = CAST(:landlord AS uuid))
            SQL;

        $rows = $this->fetch(
            $inner,
            'length(x.number) ASC, x.number ASC, x.place_name ASC',
            $term,
            $landlordId,
            $limit,
            ['today' => $now->format('Y-m-d')],
        );

        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'number' => (string) $row['number'],
            'status' => (string) $row['status'],
            'storage_type_name' => (string) $row['storage_type_name'],
            'place_id' => (string) $row['place_id'],
            'place_name' => (string) $row['place_name'],
            'tenant_first_name' => self::nullableString($row['tenant_first_name']),
            'tenant_last_name' => self::nullableString($row['tenant_last_name']),
            'tenant_company_name' => self::nullableString($row['tenant_company_name']),
            'current_order_id' => self::nullableString($row['current_order_id']),
            'score' => (int) $row['score'],
            'total' => (int) $row['total'],
        ], $rows);
    }

    /**
     * A landlord sees places where they own a storage or hold a {@see \App\Entity\PlaceAccess}.
     *
     * @return list<array{id: string, name: string, address: string|null, city: string, is_active: bool, score: int, total: int}>
     */
    public function searchPlaces(SearchTerm $term, ?Uuid $landlordId, int $limit): array
    {
        $haystack = SearchTerm::sqlFold("concat_ws(' ', p.name, p.address, p.city, p.postal_code)");

        $inner = <<<SQL
            SELECT
                p.id::text AS id, p.name, p.address, p.city, p.is_active,
                {$haystack} AS haystack,
                ' ' || replace(p.id::text, '-', '') AS id_keys,
                CASE
                    WHEN {$this->fold('p.name')} = :exact THEN 100
                    WHEN {$this->fold('p.name')} LIKE :prefix OR {$this->fold('p.city')} LIKE :prefix THEN 60
                    ELSE 0
                END AS score
            FROM place p
            WHERE CAST(:landlord AS uuid) IS NULL
               OR EXISTS (SELECT 1 FROM storage s WHERE s.place_id = p.id AND s.deleted_at IS NULL AND s.owner_id = CAST(:landlord AS uuid))
               OR EXISTS (SELECT 1 FROM place_access pa WHERE pa.place_id = p.id AND pa.user_id = CAST(:landlord AS uuid))
            SQL;

        $rows = $this->fetch($inner, 'x.is_active DESC, x.name ASC', $term, $landlordId, $limit);

        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'address' => self::nullableString($row['address']),
            'city' => (string) $row['city'],
            'is_active' => (bool) $row['is_active'],
            'score' => (int) $row['score'],
            'total' => (int) $row['total'],
        ], $rows);
    }

    /**
     * Admin only (the caller enforces it — bank data has no landlord scope).
     * Typed amounts ("1 200", "1200 Kč") match the transaction amount exactly.
     *
     * @return list<array{id: string, status: string, amount: int, variable_symbol: string|null, sender_name: string|null, sender_account_number: string|null, transaction_date: string, paired_order_id: string|null, score: int, total: int}>
     */
    public function searchBankTransactions(SearchTerm $term, int $limit): array
    {
        $haystack = SearchTerm::sqlFold("concat_ws(' ',
            bt.variable_symbol, bt.sender_name, bt.sender_account_number,
            regexp_replace(coalesce(bt.sender_account_number, ''), '\\D', '', 'g'),
            bt.comment, bt.fio_transaction_id
        )");

        $amountMatch = null !== $term->amountInHaler ? 'bt.amount = :amount' : 'FALSE';

        $inner = <<<SQL
            SELECT
                bt.id::text AS id, bt.status, bt.amount, bt.variable_symbol, bt.sender_name,
                bt.sender_account_number, bt.transaction_date, bt.paired_order_id::text AS paired_order_id,
                {$haystack} AS haystack,
                ({$amountMatch}) AS amount_hit,
                ' ' || replace(bt.id::text, '-', '') AS id_keys,
                CASE
                    WHEN lower(bt.variable_symbol) = :exact THEN 100
                    WHEN {$amountMatch} THEN 90
                    WHEN bt.variable_symbol LIKE :prefix THEN 60
                    ELSE 0
                END AS score
            FROM bank_transaction bt
            SQL;

        $extra = null !== $term->amountInHaler ? ['amount' => $term->amountInHaler] : [];

        // An amount hit counts as a match on its own, next to the token match.
        $rows = $this->fetch(
            $inner,
            "(x.status = 'unmatched') DESC, x.transaction_date DESC",
            $term,
            null,
            $limit,
            $extra,
            null !== $term->amountInHaler ? 'x.amount_hit' : null,
        );

        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'status' => (string) $row['status'],
            'amount' => (int) $row['amount'],
            'variable_symbol' => self::nullableString($row['variable_symbol']),
            'sender_name' => self::nullableString($row['sender_name']),
            'sender_account_number' => self::nullableString($row['sender_account_number']),
            'transaction_date' => (string) $row['transaction_date'],
            'paired_order_id' => self::nullableString($row['paired_order_id']),
            'score' => (int) $row['score'],
            'total' => (int) $row['total'],
        ], $rows);
    }

    private static function nullableString(mixed $value): ?string
    {
        return null !== $value ? (string) $value : null;
    }

    private function fold(string $column): string
    {
        return SearchTerm::sqlFold(sprintf("coalesce(%s, '')", $column));
    }

    /**
     * Wraps an entity's inner SELECT with the shared match predicate and
     * ranking, binds the shared parameters and runs it. The returned `score`
     * is the final rank (identifier hit = {@see self::ID_MATCH_SCORE}).
     *
     * @param array<string, mixed> $extraParams
     *
     * @return list<array<string, mixed>>
     */
    private function fetch(string $inner, string $orderTail, SearchTerm $term, ?Uuid $landlordId, int $limit, array $extraParams = [], ?string $extraMatch = null): array
    {
        $params = [
            'exact' => $term->folded,
            'prefix' => $term->tokens[0].'%',
            'landlord' => $landlordId?->toRfc4122(),
            'limit' => $limit,
        ];
        $types = [
            'landlord' => Types::STRING,
            'limit' => Types::INTEGER,
        ];

        $tokenConditions = [];
        foreach ($term->tokens as $index => $token) {
            $tokenConditions[] = sprintf('x.haystack LIKE :token%d', $index);
            $params['token'.$index] = '%'.$token.'%';
        }
        $match = ['('.implode(' AND ', $tokenConditions).')'];

        if (null !== $term->digits) {
            $match[] = 'x.haystack LIKE :digits';
            $params['digits'] = '%'.$term->digits.'%';
        }

        if (null !== $extraMatch) {
            $match[] = $extraMatch;
        }

        $idHit = 'FALSE';
        if (null !== $term->idKey) {
            // id_keys is " key1 key2", so "% <prefix>%" anchors at a key start.
            $idHit = 'x.id_keys LIKE :idKey';
            $match[] = $idHit;
            $params['idKey'] = '% '.$term->idKey.'%';
        }

        foreach ($extraParams as $name => $value) {
            $params[$name] = $value;
            if (is_array($value)) {
                $types[$name] = ArrayParameterType::STRING;
            }
        }

        $sql = sprintf(
            'SELECT * FROM (
                SELECT x.*, CASE WHEN %1$s THEN %2$d ELSE x.score END AS final_score,
                    COUNT(*) OVER () AS total_count
                FROM (%3$s) x
                WHERE %4$s
            ) r
            ORDER BY r.final_score DESC, %5$s
            LIMIT :limit',
            $idHit,
            self::ID_MATCH_SCORE,
            $inner,
            implode(' OR ', $match),
            str_replace('x.', 'r.', $orderTail),
        );

        $rows = $this->entityManager->getConnection()->executeQuery($sql, $params, $types)->fetchAllAssociative();

        return array_map(static function (array $row): array {
            $row['score'] = $row['final_score'];
            $row['total'] = $row['total_count'];

            return $row;
        }, $rows);
    }
}
