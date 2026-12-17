<?php

namespace App\Support;

use App\Models\PartnerFinanceTransaction;
use Illuminate\Support\Facades\DB;

/** Paginate matching identities before hydrating records; never used for report totals. */
final class FinanceHistoryPage
{
    public static function make(array $sources, bool $groupExpenses = false): array
    {
        $union = null;
        foreach ($sources as $key => [$query, $date, $prefix]) {
            $row = (clone $query)->reorder()->select('id')->selectRaw('? AS source_key', [$key]);
            $dateSql = "CAST($date AS VARCHAR)";
            $dateSql = "CASE WHEN LENGTH($dateSql) = 10 THEN $dateSql || ' 00:00:00.000000' WHEN LENGTH($dateSql) = 19 THEN $dateSql || '.000000' ELSE $dateSql END";
            $entrySql = "'$prefix' || CAST(id AS VARCHAR)";
            $groupSql = $entrySql;
            if ($groupExpenses) {
                $table = $query->getModel()->getTable();
                $categories = implode(',', array_map(fn ($value) => DB::connection()->getPdo()->quote($value), array_keys(PartnerFinanceTransaction::USD_USAGE_CATEGORIES)));
                $sourceSql = $key === 'manual' ? "COALESCE($table.funding_source, 'clinic')" : "'partner'";
                $eligible = $key === 'manual' ? 'clinic_cash_gel IS NULL AND ' : '';
                $hasParent = "EXISTS (SELECT 1 FROM partner_finance_transactions e WHERE e.type = 'currency_exchange'
                    AND e.from_currency = 'USD' AND e.to_currency = 'GEL' AND e.transacted_at = $table.$date
                    AND e.source = CASE WHEN $sourceSql = 'partner' THEN 'israeli' WHEN $sourceSql = 'clinic' THEN 'clinic' ELSE '' END
                    AND (e.created_by = $table.created_by OR (e.created_by IS NULL AND $table.created_by IS NULL)))";
                $groupSql = "CASE WHEN {$eligible}currency = 'GEL' AND category IN ($categories) AND $hasParent THEN 'operation:' || $sourceSql || '|' || $dateSql || '|' || COALESCE(CAST(created_by AS VARCHAR), 'system') ELSE $entrySql END";
            }
            $row->selectRaw("$dateSql AS entry_date, $entrySql AS entry_key, $groupSql AS display_group");
            $base = $row->toBase();
            $union = $union ? $union->unionAll($base) : $base;
        }
        if (!$union) return [null, []];
        $page = DB::query()->fromSub($union, 'history_matches')->select('display_group')
            ->selectRaw('MAX(entry_date) AS latest_date, MAX(entry_key) AS latest_key')
            ->groupBy('display_group')->orderByDesc('latest_date')->orderByDesc('latest_key')->paginate(25, pageName: 'historyPage');
        $identities = $page->isEmpty() ? collect() : DB::query()->fromSub($union, 'history_matches')
            ->whereIn('display_group', $page->pluck('display_group'))->get();
        $records = [];
        foreach ($sources as $key => [$query]) {
            $ids = $identities->where('source_key', $key)->pluck('id');
            $records[$key] = $ids->isEmpty() ? collect() : (clone $query)->whereIn($query->getModel()->qualifyColumn('id'), $ids)->get();
        }
        return [$page, $records];
    }
}
