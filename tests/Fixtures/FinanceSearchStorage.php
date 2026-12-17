<?php

namespace Tests\Fixtures;

use Illuminate\Support\Facades\DB;
use Tests\DatabaseSafety;

/** Only the columns read by Finance; ephemeral query fixtures, no migrations or seeders. */
final class FinanceSearchStorage
{
    public static function create(): void
    {
        DatabaseSafety::assertInMemory(DB::connection()->getConfig());
        $schemas = [
            'finance_opening_balances' => 'source currency effective_date amount',
            'cashbox_days' => 'date status opening_balance opening_balance_usd carry_forward_balance carry_forward_balance_usd actual_closing_balance actual_closing_balance_usd',
            'cashbox_transactions' => 'cash_usage_source cashbox_day_id type transaction_date amount currency payment_method description payment_id payment_split_id finance_transaction_id product_sale_id cash_transfer_id employee_advance_id employee_advance_key patient_id visit_id expense_category created_by created_at updated_at',
            'finance_transactions' => 'type transaction_date category amount currency payment_method cash_source description note clinic_cash_gel israeli_cash_gel funding_source payroll_entry_id reversal_of_finance_transaction_id expense_category_id expense_subcategory_id expense_direction_id expense_type_id purchase_id purchase_product_id purchase_product_group_id salary_payout_allocation_id salary_settlement_id employee_salary_settlement_id lab_salary_settlement_id created_by created_at updated_at',
            'partner_finance_transactions' => 'source type transacted_at category from_account to_account amount currency from_amount to_amount from_currency to_currency exchange_rate notes employee_advance_key finance_transaction_id recipient doctor_id expense_category_id expense_subcategory_id expense_direction_id expense_type_id purchase_product_id purchase_product_group_id employee_advance_id salary_payout_allocation_id salary_settlement_id employee_salary_settlement_id lab_salary_settlement_id created_by created_at updated_at',
            'partner_patient_payments' => 'patient_id visit_id amount currency payment_method paid_at notes deleted_at created_at updated_at lock_version cancelled_at cancelled_by cancellation_reason',
            'partner_payment_audits' => 'partner_patient_payment_id user_id actor_name action operation_key payload_hash old_values new_values created_at',
            'payments' => 'visit_id payment_date created_at deleted_at comment is_historical payment_method amount currency updated_at created_by',
            'payment_splits' => 'payment_id payment_method amount currency exchange_rate created_at updated_at',
            'payment_audits' => 'payment_id user_id action old_values new_values created_at',
            'patients' => 'first_name last_name patient_group_id',
            'patient_groups' => 'name slug',
            'visits' => 'patient_id doctor_id cancelled_at visit_date total_price discount_amount currency',
            'product_sales' => 'patient_id total currency payment_method sold_at note',
            'product_sale_items' => 'product_sale_id product_id quantity unit_price total',
            'expense_categories' => 'name reporting_code classification_dimension classification_code parent_id',
            'expense_subcategories' => 'name',
            'payroll_entries' => 'employee_id salary_advance_applied payment_method finalized_at source status net_amount currency',
            'employees' => 'first_name last_name',
            'doctors' => 'first_name last_name',
            'employee_advance_entries' => 'employee_advance_id payroll_entry_id salary_settlement_id expense_direction_id expense_type_id kind expense_date amount description purchase_id',
            'employee_advances' => 'employee_id doctor_id source currency bank_transaction_id',
            'purchases' => 'supplier_id rs_import_payload source document_number purchase_date total_amount',
            'suppliers' => 'name',
            'salary_settlements' => 'doctor_id',
            'employee_salary_settlements' => 'employee_id',
            'lab_salary_settlements' => 'technician_id',
            'purchase_items' => 'purchase_id purchase_product_id product_id source_row_hash item_name quantity unit unit_price line_total',
            'purchase_products' => 'supplier_id identity_key rs_product_code supplier_product_code name expense_direction_id expense_type_id purchase_product_group_id',
            'purchase_product_groups' => 'name expense_direction_id',
            'purchase_product_aliases' => 'supplier_id identity_key purchase_product_id',
            'products' => 'name product_category_id',
            'product_categories' => 'name slug',
            'bank_transactions' => 'bank_category_id expense_category_id expense_subcategory_id expense_type_id expense_direction_id classification_source exclude_from_pnl is_legacy direction amount currency transaction_date counterparty_name counterparty_account description operation_type gross_amount include_embedded_fee bank_fee bank account_identifier reference',
            'bank_categories' => 'accounting_treatment code expense_category_id',
            'bank_purchase_matches' => 'bank_transaction_id purchase_id amount',
            'users' => 'name email password role locale is_active created_at updated_at',
            'bog_sync_states' => 'account_number currency last_successful_sync_at',
        ];
        foreach ($schemas as $table => $columns) {
            $fields = ['id INTEGER PRIMARY KEY AUTOINCREMENT'];
            foreach (explode(' ', $columns) as $col) {
                $numeric = str_ends_with($col, '_id') || preg_match('/amount|total|balance|cash_gel|^is_|exclude_from_pnl|salary_advance_applied|include_embedded_fee|bank_fee|exchange_rate/', $col);
                $fields[] = '"'.$col.'" '.($col === 'lock_version' ? 'NUMERIC DEFAULT 0' : ($numeric ? 'NUMERIC' : 'TEXT'));
            }
            DB::statement('CREATE TABLE "'.$table.'" ('.implode(',', $fields).')');
        }

    }
}
