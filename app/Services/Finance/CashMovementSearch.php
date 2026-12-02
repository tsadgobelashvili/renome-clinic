<?php

namespace App\Services\Finance;

use App\Enums\PartnerAccount;
use App\Models\FinanceTransaction;
use App\Models\PartnerFinanceTransaction;
use Illuminate\Database\Query\Builder;

/** Filters reporting rows only; never feeds physical balance/accounting calculations. */
final class CashMovementSearch
{
    public function apply(Builder $query, string $term): Builder
    {
        $term = mb_strtolower(trim($term));
        $pattern = '%'.$term.'%';

        return $query->where(function (Builder $q) use ($term, $pattern): void {
            foreach (['description', 'detail_patient', 'detail_recipient', 'detail_notes', 'detail_category', 'detail_subcategory',
                'detail_source', 'detail_account', 'detail_to_account', 'detail_type', 'origin', 'metric', 'cash_source', 'currency',
                'search_finance_category', 'search_partner_category', 'search_cash_category', 'search_direction', 'search_expense_type', 'search_category', 'search_subcategory', 'search_payment_method', 'search_product', 'search_group', 'search_supplier', 'search_employee', 'search_technician', 'search_doctor'] as $field) {
                $q->orWhereRaw('LOWER('.$field.') LIKE ?', [$pattern]);
            }
            $q->orWhereRaw('CAST(amount AS TEXT) LIKE ?', [$pattern]);
            foreach (['cash' => 'ნაღდი Cash', 'card' => 'ბარათი Card', 'bank_transfer' => 'ბანკი Bank transfer'] as $method => $label) {
                if (str_contains(mb_strtolower($label), $term)) {
                    $q->orWhere('search_payment_method', $method);
                }
            }
            $maps = ['detail_category' => FinanceTransaction::CATEGORIES + PartnerFinanceTransaction::EXPENSE_CATEGORIES + PartnerFinanceTransaction::TRANSFER_CATEGORIES];
            // Match each language independently, even when the same key has different labels.
            foreach (['ka', 'en'] as $locale) {
                foreach (['clinic', 'israeli'] as $source) {
                    if (str_contains(mb_strtolower(__('finance-overview.'.$source, [], $locale)), $term)) {
                        $q->orWhere('business_source', $source);
                    }
                }
                if (str_contains(mb_strtolower(__('finance-overview.internal_transfer', [], $locale)), $term)) {
                    $q->orWhere('metric', 'internal_transfer');
                }
                foreach (['origin' => 'origins', 'metric' => 'cash_directions', 'cash_source' => 'cash_sources'] as $column => $key) {
                    foreach ((array) __('finance-overview.'.$key, [], $locale) as $value => $label) {
                        if (is_string($label) && str_contains(mb_strtolower($label), $term)) {
                            $q->orWhere($column, $value);
                        }
                    }
                }
            }
            foreach (PartnerAccount::options() as $account => $label) {
                if (str_contains(mb_strtolower($label), $term)) {
                    $q->orWhere('detail_account', $account)->orWhere('detail_to_account', $account);
                }
            }
            foreach ($maps['detail_category'] as $value => $label) {
                if (str_contains(mb_strtolower($label), $term)) {
                    foreach (['detail_category', 'search_finance_category', 'search_partner_category', 'search_cash_category'] as $column) {
                        $q->orWhere($column, $value);
                    }
                }
            }
            $q->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('product_sale_items as si')->join('products as sp', 'sp.id', '=', 'si.product_id')
                ->whereColumn('si.product_sale_id', 'search_sale_id')->whereRaw('LOWER(sp.name) LIKE ?', [$pattern]));
            $q->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('purchase_items as pi')
                ->leftJoin('purchase_products as pp', 'pp.id', '=', 'pi.purchase_product_id')
                ->leftJoin('products as legacy_product', 'legacy_product.id', '=', 'pi.product_id')
                ->leftJoin('purchase_product_groups as pg', 'pg.id', '=', 'pp.purchase_product_group_id')
                ->whereColumn('pi.purchase_id', 'search_purchase_id')->where(fn ($sub) => $sub
                ->whereRaw('LOWER(pi.item_name) LIKE ?', [$pattern])->orWhereRaw('LOWER(legacy_product.name) LIKE ?', [$pattern])->orWhereRaw('LOWER(pp.name) LIKE ?', [$pattern])->orWhereRaw('LOWER(pg.name) LIKE ?', [$pattern])));
        });
    }
}
