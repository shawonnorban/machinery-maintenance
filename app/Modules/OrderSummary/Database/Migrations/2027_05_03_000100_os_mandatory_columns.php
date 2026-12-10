<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Order Summary's mandatory columns (user, 2026-11-29, from their list): a
 * new order cannot be saved without them. Typed columns only — a worked-out
 * one (Quantity (PCS), FOB Value, PO wise RFI/SD, Reprint RFI/SD, Reprint
 * Days Left, Discount Value) fills itself, and Last Update Date is the
 * system's. Each company can change any of them in Column Setup afterwards.
 */
return new class extends Migration
{
    public const KEYS = [
        'factory', 'buyer', 'department', 'order_type', 'artwork', 'item', 'smv', 'season_quarter', 'style_number_name', 'job_no',
        'commercial_contract_number', 'po_number', 'shipment_id_number', 'colors', 'quantity_ticket', 'po_wise_ldd_etd',
        'shipment_mode', 'shipout_date', 'shipout_condition', 'shipment_status', 'delay_planning_inspection', 'delay_rfi_proposed',
        'delay_ldd_proposed', 'buyer_feedback_on_delay', 'reprint_date', 'reprint_ldd_etd', 'reprint_shipment_mode',
        'discount_penalty_percent', 'style_description', 'embellishments', 'zipper', 'button', 'woven_trim', 'import_item',
        'fabric_type', 'gsm', 'fabric_description', 'dye_type_solid_or_yd', 'fabric_finish_type', 'aop', 'wash_info_at_garmenting',
        'sustainability', 'nego_order_confm_date', 'yarn_lead_time_days', 'textile_lead_time_days', 'print_embr_time_days',
        'garment_lead_time_days', 'add_ldd_rfi_time_days', 'actual_order_confirm_date', 'actual_po_issue_date', 'fob', 'price_status',
        'yarn_booking_date', 'yarn_status', 'fabric_booking_date', 'fabric_status', 'trims_booking_date', 'trims_status',
        'base_hanger_status', 'proto_status', 'print_embr_soff_status', 'black_ss_fit_status', 'test_sample_status', 'gss_pp_status',
        'ffp_status', 'ffp_date', 'prod_file_status', 'bulk_hangr_status', 'pcd', 'psd', 'ped', 'garment_production_status',
        'shipout_quantity_ticket', 'shipout_quantity_pcs', 'reason_of_discount_penalty',
    ];

    public function up(): void
    {
        DB::table('os_columns')->whereIn('key', self::KEYS)->whereNull('formula')->where('type', '!=', 'system')->update(['required' => true]);
    }

    public function down(): void
    {
        DB::table('os_columns')->whereIn('key', self::KEYS)->update(['required' => false]);
    }
};
