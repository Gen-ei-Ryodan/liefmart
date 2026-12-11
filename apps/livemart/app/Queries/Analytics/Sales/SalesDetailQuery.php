<?php

namespace App\Queries\Analytics\Sales;

use App\Queries\Analytics\Core\BaseTransactionQuery;
use Shared\Queries\Analytics\Core\FilterBuilder;
use Illuminate\Support\Facades\DB;

/**
 * SalesDetailQuery
 * 
 * Query untuk analytics Sales Detail Report
 * Handles retur penjualan exclusion and price/qty filters
 */
class SalesDetailQuery
{
    /**
     * Build the order_items_with_retur CTE with correct retur calculation
     * Based on view blade logic: originalQty = currentQty + qtyRetur, remainingQty = max(0, originalQty - qtyRetur) = currentQty
     */
    private static function buildOrderItemsWithReturCTE(bool $positiveQtyOnly = false): string
    {
        // Based on export/view blade logic:
        // originalQty = currentQty + qtyRetur
        // remainingQty = max(0, originalQty - qtyRetur) = max(0, currentQty + qtyRetur - qtyRetur) = max(0, currentQty)
        // So remainingQty = currentQty = oi.quantity (since oi.quantity is already the current quantity after retur)
        // Therefore: remaining_value = price_after_discount * quantity
        $quantityFilter = $positiveQtyOnly ? 'WHERE oi.quantity > 0' : '';

        return "
            order_items_with_retur AS (
                SELECT 
                    oi.order_id,
                    oi.id as order_item_id,
                    oi.quantity as current_qty,
                    oi.price_after_discount,
                    -- Remaining quantity is simply the current quantity (oi.quantity is already after retur)
                    GREATEST(0, oi.quantity) as remaining_qty,
                    -- Remaining value: price * quantity (matching export calculation)
                    (oi.price_after_discount * GREATEST(0, oi.quantity)) as remaining_value
                FROM order_items oi
                {$quantityFilter}
            )";
    }
    
    /**
     * Build query untuk sales detail with pagination
     */
    public static function build(array $filters = [], int $perPage = 25, int $page = 1, bool $excludeZeroQty = true, bool $includeSummary = false): string
    {
        $startDate = $filters['start_date'] ?? null;
        $endDate = $filters['end_date'] ?? null;
        $platformId = $filters['platform_id'] ?? null;
        $minPrice = $filters['min_price'] ?? null;
        $maxPrice = $filters['max_price'] ?? null;
        $minQty = $filters['min_qty'] ?? null;
        $maxQty = $filters['max_qty'] ?? null;
        $sortBy = $filters['sort'] ?? 'date_newest';
        
        $dateFilter = FilterBuilder::dateFilter($startDate, $endDate);
        $platformFilter = FilterBuilder::platformFilter($platformId);
        
        // Build price and qty filters
        $priceFilter = '';
        if ($minPrice !== null) {
            $priceFilter .= " AND order_total_value >= " . floatval($minPrice);
        }
        if ($maxPrice !== null) {
            $priceFilter .= " AND order_total_value <= " . floatval($maxPrice);
        }
        
        $qtyFilter = '';
        if ($minQty !== null) {
            $qtyFilter .= " AND order_total_volume >= " . floatval($minQty);
        }
        if ($maxQty !== null) {
            $qtyFilter .= " AND order_total_volume <= " . floatval($maxQty);
        }
        
        $search = $filters['search'] ?? null;
        $searchFilter = '';
        if ($search !== null && $search !== '') {
            $searchFilter = " AND o.order_number LIKE '%" . str_replace("'", "''", $search) . "%'";
        }
        
        $zeroQtyClause = $excludeZeroQty
            ? "HAVING SUM(oiwr.remaining_qty) > 0{$priceFilter}{$qtyFilter}"
            : "HAVING 1=1{$priceFilter}{$qtyFilter}";
        
        // Build order items CTE (no need for retur_details since remaining_qty = current_qty)
        $returCTE = "
            " . self::buildOrderItemsWithReturCTE($excludeZeroQty) . ",
            orders_with_totals AS (
                SELECT 
                    o.id as order_id,
                    o.order_number,
                    o.tanggal,
                    o.platform_id,
                    SUM(oiwr.remaining_qty) as order_total_volume,
                    SUM(oiwr.remaining_value) as order_total_value
                FROM orders o
                INNER JOIN order_items_with_retur oiwr ON o.id = oiwr.order_id
                WHERE 1=1{$dateFilter}{$platformFilter}{$searchFilter}
                GROUP BY o.id, o.order_number, o.tanggal, o.platform_id
                {$zeroQtyClause}
            )";

        $summarySelect = '';
        if ($includeSummary) {
            $returCTE .= ",
            report_summary AS (
                SELECT COUNT(*) as total_orders,
                       COALESCE(SUM(order_total_value), 0) as total_value,
                       COALESCE(SUM(order_total_volume), 0) as total_volume,
                       CASE WHEN COUNT(*) > 0 THEN COALESCE(SUM(order_total_value), 0) / COUNT(*) ELSE 0 END as avg_order_value,
                       CASE WHEN COUNT(*) > 0 THEN COALESCE(SUM(order_total_volume), 0) / COUNT(*) ELSE 0 END as avg_order_volume
                FROM orders_with_totals
            ),
            all_orders_count AS (
                SELECT COUNT(*) as total
                FROM orders o
                WHERE 1=1{$dateFilter}{$platformFilter}{$searchFilter}
            ),
            orders_with_retur_count AS (
                SELECT COUNT(DISTINCT rp.order_id) as total
                FROM retur_penjualans rp
                INNER JOIN orders o ON rp.order_id = o.id
                WHERE rp.status IN ('draft', 'selesai')
                {$dateFilter}{$platformFilter}{$searchFilter}
            )";
            $summarySelect = "
                rs.total_orders as report_total_orders,
                rs.total_value as report_total_value,
                rs.total_volume as report_total_volume,
                rs.avg_order_value as report_avg_order_value,
                rs.avg_order_volume as report_avg_order_volume,
                aoc.total as report_total_orders_all,
                rwrc.total as report_total_returns,
            ";
        }
        
        // Build ORDER BY
        $orderBy = self::buildOrderBy($sortBy);
        
        $offset = ($page - 1) * $perPage;
        
        return "
            WITH {$returCTE}
            SELECT 
                {$summarySelect}
                o.id,
                o.order_number,
                o.tanggal,
                o.platform_id,
                p.name as platform_name,
                owt.order_total_value as total_value,
                owt.order_total_volume as total_volume
            FROM orders o
            INNER JOIN orders_with_totals owt ON o.id = owt.order_id
            LEFT JOIN platforms p ON p.id = o.platform_id
            " . ($includeSummary ? 'CROSS JOIN report_summary rs CROSS JOIN all_orders_count aoc CROSS JOIN orders_with_retur_count rwrc' : '') . "
            {$orderBy}
            LIMIT {$perPage} OFFSET {$offset}";
    }
    
    /**
     * Build query untuk count
     */
    public static function buildCount(array $filters = [], bool $excludeZeroQty = true): string
    {
        $startDate = $filters['start_date'] ?? null;
        $endDate = $filters['end_date'] ?? null;
        $platformId = $filters['platform_id'] ?? null;
        $minPrice = $filters['min_price'] ?? null;
        $maxPrice = $filters['max_price'] ?? null;
        $minQty = $filters['min_qty'] ?? null;
        $maxQty = $filters['max_qty'] ?? null;
        
        $dateFilter = FilterBuilder::dateFilter($startDate, $endDate);
        $platformFilter = FilterBuilder::platformFilter($platformId);
        
        $priceFilter = '';
        if ($minPrice !== null) {
            $priceFilter .= " AND order_total_value >= " . floatval($minPrice);
        }
        if ($maxPrice !== null) {
            $priceFilter .= " AND order_total_value <= " . floatval($maxPrice);
        }
        
        $qtyFilter = '';
        if ($minQty !== null) {
            $qtyFilter .= " AND order_total_volume >= " . floatval($minQty);
        }
        if ($maxQty !== null) {
            $qtyFilter .= " AND order_total_volume <= " . floatval($maxQty);
        }
        
        $search = $filters['search'] ?? null;
        $searchFilter = '';
        if ($search !== null && $search !== '') {
            $searchFilter = " AND o.order_number LIKE '%" . str_replace("'", "''", $search) . "%'";
        }
        
        $zeroQtyClause = $excludeZeroQty
            ? "HAVING SUM(oiwr.remaining_qty) > 0{$priceFilter}{$qtyFilter}"
            : "HAVING 1=1{$priceFilter}{$qtyFilter}";
        
        // Build order items CTE (no need for retur_details since remaining_qty = current_qty)
        $returCTE = "
            " . self::buildOrderItemsWithReturCTE($excludeZeroQty) . ",
            orders_with_totals AS (
                SELECT 
                    o.id as order_id,
                    SUM(oiwr.remaining_qty) as order_total_volume,
                    SUM(oiwr.remaining_value) as order_total_value
                FROM orders o
                INNER JOIN order_items_with_retur oiwr ON o.id = oiwr.order_id
                WHERE 1=1{$dateFilter}{$platformFilter}{$searchFilter}
                GROUP BY o.id
                {$zeroQtyClause}
            )";
        
        return "
            WITH {$returCTE}
            SELECT COUNT(*) as total
            FROM orders_with_totals";
    }
    
    /**
     * Build query untuk summary
     */
    public static function buildSummary(array $filters = [], bool $excludeZeroQty = true): string
    {
        $startDate = $filters['start_date'] ?? null;
        $endDate = $filters['end_date'] ?? null;
        $platformId = $filters['platform_id'] ?? null;
        $minPrice = $filters['min_price'] ?? null;
        $maxPrice = $filters['max_price'] ?? null;
        $minQty = $filters['min_qty'] ?? null;
        $maxQty = $filters['max_qty'] ?? null;
        
        $dateFilter = FilterBuilder::dateFilter($startDate, $endDate);
        $platformFilter = FilterBuilder::platformFilter($platformId);
        
        $priceFilter = '';
        if ($minPrice !== null) {
            $priceFilter .= " AND order_total_value >= " . floatval($minPrice);
        }
        if ($maxPrice !== null) {
            $priceFilter .= " AND order_total_value <= " . floatval($maxPrice);
        }
        
        $qtyFilter = '';
        if ($minQty !== null) {
            $qtyFilter .= " AND order_total_volume >= " . floatval($minQty);
        }
        if ($maxQty !== null) {
            $qtyFilter .= " AND order_total_volume <= " . floatval($maxQty);
        }
        
        $search = $filters['search'] ?? null;
        $searchFilter = '';
        if ($search !== null && $search !== '') {
            $searchFilter = " AND o.order_number LIKE '%" . str_replace("'", "''", $search) . "%'";
        }
        
        $zeroQtyClause = $excludeZeroQty
            ? "HAVING SUM(oiwr.remaining_qty) > 0{$priceFilter}{$qtyFilter}"
            : "HAVING 1=1{$priceFilter}{$qtyFilter}";
        
        // Build order items CTE (no need for retur_details since remaining_qty = current_qty)
        $returCTE = "
            " . self::buildOrderItemsWithReturCTE($excludeZeroQty) . ",
            orders_with_totals AS (
                SELECT 
                    o.id as order_id,
                    SUM(oiwr.remaining_qty) as order_total_volume,
                    SUM(oiwr.remaining_value) as order_total_value
                FROM orders o
                INNER JOIN order_items_with_retur oiwr ON o.id = oiwr.order_id
                WHERE 1=1{$dateFilter}{$platformFilter}{$searchFilter}
                GROUP BY o.id
                {$zeroQtyClause}
            ),
            all_orders_count AS (
                SELECT COUNT(*) as total
                FROM orders o
                WHERE 1=1{$dateFilter}{$platformFilter}{$searchFilter}
            ),
            orders_with_retur_count AS (
                SELECT COUNT(DISTINCT rp.order_id) as total
                FROM retur_penjualans rp
                INNER JOIN orders o ON rp.order_id = o.id
                WHERE rp.status IN ('draft', 'selesai')
                {$dateFilter}{$platformFilter}{$searchFilter}
            )";
        
        return "
            WITH {$returCTE}
            SELECT 
                COUNT(DISTINCT owt.order_id) as total_orders,
                COALESCE(SUM(owt.order_total_value), 0) as total_value,
                COALESCE(SUM(owt.order_total_volume), 0) as total_volume,
                CASE 
                    WHEN COUNT(DISTINCT owt.order_id) > 0 
                    THEN COALESCE(SUM(owt.order_total_value), 0) / COUNT(DISTINCT owt.order_id)
                    ELSE 0
                END as avg_order_value,
                CASE 
                    WHEN COUNT(DISTINCT owt.order_id) > 0 
                    THEN COALESCE(SUM(owt.order_total_volume), 0) / COUNT(DISTINCT owt.order_id)
                    ELSE 0
                END as avg_order_volume,
                (SELECT total FROM all_orders_count) as total_orders_all,
                (SELECT total FROM orders_with_retur_count) as total_returns,
                (SELECT total FROM orders_with_retur_count) as orders_with_returns
            FROM orders_with_totals owt";
    }
    
    /**
     * Build ORDER BY clause
     */
    private static function buildOrderBy(string $sortBy): string
    {
        switch ($sortBy) {
            case 'date_oldest':
                return 'ORDER BY o.tanggal ASC, o.id ASC';
            case 'value_highest':
                return 'ORDER BY owt.order_total_value DESC, o.tanggal DESC, o.id DESC';
            case 'value_lowest':
                return 'ORDER BY owt.order_total_value ASC, o.tanggal DESC, o.id DESC';
            case 'date_newest':
            default:
                return 'ORDER BY o.tanggal DESC, o.id DESC';
        }
    }
}
