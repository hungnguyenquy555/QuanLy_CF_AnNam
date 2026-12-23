# ERD & SHARED CONTRACT — DỰ ÁN AN NAM CAFE (V1–V4)

> **Tài liệu hợp đồng kỹ thuật bắt buộc (Giai đoạn 0 — `chief`).**
> Mọi Trưởng phân hệ (`lead-*`) và Worker (`w-a01` → `w-f10`) PHẢI đọc và tuân thủ tuyệt đối tài liệu này. Không Worker nào được tự tạo migration, sửa `Domains/Shared/*` hoặc ghi đè các route hiện có trong `app/routes/web.php`.

---

## 1. Quy ước kiểu dữ liệu & bất biến bắt buộc

1. **Tiền tệ VND (`BR-02`):**
   - Lưu kiểu số nguyên `BIGINT` (`int` trong PHP). **Tuyệt đối cấm `float` / `double`** khi tính giá, giảm giá, phụ thu, thuế, thanh toán, hoàn tiền, sổ quỹ.
   - Mọi phép tính giá & phân bổ giảm giá thực hiện tại Server qua `App\Domains\Shared\MoneyService`.
2. **Định lượng Kho & BOM (`BR-03`):**
   - Lưu song song bằng **milli-units (`BIGINT`)** (1 đơn vị cơ sở `g`/`ml`/`cái` = `1000` milli, chính xác tuyệt đối tương đương `DECIMAL(12,3)`) và cột `DECIMAL(12,3)` (`stock_decimal`, `quantity_decimal`).
   - Chuyển đổi qua `InventoryService::decimalToMilli()` và `InventoryService::milliToDecimal()` (dùng `bcmath`, cấm `float`).
   - Công thức khả dụng: `available_milli = stock_milli - reserved_milli` (kết hợp kiểm tra lô hạn dùng `StockLots::usable()`).
   - Chu trình kho bắt buộc:
     - Xác nhận đơn/lượt gọi → `InventoryService::reserveForBatch($batchId)`
     - Bắt đầu pha chế (`preparing`) → `InventoryService::consumeForItem($itemId)` (đúng 1 lần)
     - Hủy món trước pha (`pending`) → `InventoryService::releaseForItem($itemId)`
     - Hủy món sau pha (`preparing`/`ready`/`served`) → `InventoryService::classifyCancelledAfterPrep($itemId, $reason)` (phân loại hao hụt vào `waste_classifications`, **cấm cộng lại tồn kho**, **cấm trừ kho lần 2**)
     - Pha lại (`remake`) → `InventoryService::consumeReprepareForItem($itemId, $reason, $idempotencyKey)`
3. **Bất biến & Chống trùng lặp (`BR-04`, `BR-06`):**
   - Không xóa cứng (`DELETE`) đơn hàng đã xác nhận, `stock_movements`, `cash_shifts` đã chốt, `finance_vouchers` đã post, `loyalty_transactions`, hay `audit_logs`. Mọi điều chỉnh phải tạo chứng từ bù/đảo.
   - Mọi thao tác tạo đơn, gọi thêm, thanh toán, hoàn tiền, nhập/xuất/kiểm kê kho phải bọc trong `IdempotencyService::run(...)` hoặc kiểm tra `request_key` / `source_key` bên trong `DB::transaction()`.

---

## 2. Sơ đồ Bảng CSDL (Schema Contract)

### 2.1. Nhóm Hạ tầng, Chi nhánh, Xác thực & Phân quyền (`Shared`, `F01`–`F10`)
| Bảng | Cột chính & Kiểu | Ràng buộc chính | Sở hữu | Được đọc |
|---|---|---|---|---|
| `branches` | `id`, `code` (unique), `name`, `address`, `phone`, `email`, `timezone` (`Asia/Ho_Chi_Minh`), `opening_hours` (json), `manager_id`, `is_default`, `active` | Unique `code` | `F08` | Toàn hệ thống |
| `users` | `id`, `name`, `email` (unique), `password`, `role`, `branch_id`, `phone`, `avatar_path`, `active`, `failed_login_count`, `locked_until`, `last_login_at`, `two_factor_*` | Unique `email`, FK `branch_id` | `F01`, `D05` | Toàn hệ thống |
| `roles` | `id`, `code` (unique: `owner`, `manager`, `cashier`, `waiter`, `barista`, `warehouse`, `accountant`, `marketing`), `name`, `description`, `active`, `is_system` | Unique `code` | `F02` | Toàn hệ thống |
| `user_roles` | `id`, `user_id`, `role_code`, `branch_id`, `assigned_by` | Unique `(user_id, role_code, branch_id)` | `F02`, `D05` | Toàn hệ thống |
| `role_permissions` | `id`, `role`, `permission`, `allowed` | Unique `(role, permission)` | `F02` | Toàn hệ thống |
| `sessions` | `id` (pk), `user_id`, `ip_address`, `user_agent`, `payload`, `last_activity` | PK `id` | `F01` | `F01`, `F07` |
| `settings` | `key` (pk), `value`, `created_at`, `updated_at` | PK `key` | `F05` | Toàn hệ thống |
| `audit_logs` | `id`, `user_id`, `branch_id`, `action`, `subject_type`, `subject_id`, `reason`, `request_id`, `ip_address`, `details` (json), `before_snapshot` (json), `after_snapshot` (json), `created_at` | Append-only | `F04`, `Shared` | `F04`, `D05` |
| `idempotency_records` | `id`, `scope`, `idempotency_key`, `actor_guard`, `actor_id`, `payload_hash`, `resource_type`, `resource_id`, `status_code`, `response_payload` (json), `expires_at` | Unique `(scope, idempotency_key)` | `Shared`, `F09` | `F09` |
| `outbox_events` | `id`, `event_uuid` (unique), `event_type`, `aggregate_type`, `aggregate_id`, `branch_id`, `payload` (json), `status`, `attempts`, `available_at`, `processed_at`, `last_error` | Unique `event_uuid` | `Shared`, `F09` | `F03`, `F06`, `F09` |
| `document_sequences` | `id`, `prefix`, `branch_id`, `period`, `current_number` | Unique `(prefix, branch_id, period)` | `Shared`, `F05` | Toàn hệ thống |
| `system_notifications` | `id`, `user_id`, `title`, `message`, `level`, `link`, `read_at` | Index `(user_id, read_at)` | `F03` | `A08`, `C01`, `B01` |
| `system_integrations` | `id`, `kind`, `name`, `config` (json), `active`, `last_synced_at`, `last_status`, `last_error` | Unique `(kind, name)` | `F06` | `B04`, `B05`, `E05` |
| `backup_runs` | `id`, `kind`, `status`, `file_path`, `offsite_path`, `size_bytes`, `checksum`, `verified_at`, `restored_test_at`, `error_message`, `triggered_by` | FK `triggered_by` | `F07` | `F09` |
| `privacy_requests` | `id`, `customer_id`, `kind`, `status`, `reason`, `payload` (json), `handled_by`, `handled_at` | FK `customer_id` | `F07`, `A08` | `E01` |
| `document_records` | `id`, `kind`, `title`, `file_path`, `mime_type`, `status`, `extracted_text`, `structured_data`, `review_note`, `uploaded_by`, `reviewed_by` | FK `uploaded_by` | `F06`, `D08` | `C05`, `D05` |
| `ai_insights` | `id`, `kind`, `input_summary`, `output`, `source`, `created_by` | FK `created_by` | `F10` | `D12`, `D13` |

### 2.2. Nhóm Catalog, Sản phẩm, Tùy chọn & Combo (`D01`–`D04`, đọc bởi `A01`–`A06`, `B01`)
| Bảng | Cột chính & Kiểu | Ràng buộc chính | Sở hữu | Được đọc |
|---|---|---|---|---|
| `categories` | `id`, `code` (unique), `slug` (unique), `parent_id`, `name`, `icon`, `description`, `image_path`, `image_alt`, `sort_order`, `active`, `is_featured`, `channels` (json) | Unique `code`, `slug` | `D01` | `A01`, `A03`, `B01`, `D02`, `D13` |
| `products` | `id`, `sku` (unique), `category_id`, `category`, `name`, `short_description`, `description`, `ingredients`, `allergens`, `price` (BIGINT), `available`, `sold_out_reason`, `is_featured`, `new_until`, `season_start`, `season_end`, `sale_hours` (json), `channel_prices` (json), `branch_prices` (json), `related_product_ids` (json), `station_code`, `image_path`, `sort_order`, `is_demo`, `discontinued_at` | Unique `sku` | `D02` | Toàn hệ thống |
| `product_images` | `id`, `product_id`, `path`, `alt_text`, `sort_order` | FK `product_id` | `D02` | `A03` |
| `product_price_histories` | `id`, `product_id`, `product_size_id`, `old_price` (BIGINT), `new_price` (BIGINT), `reason`, `changed_by`, `effective_at` | FK `product_id` | `D02` | `F04`, `D13` |
| `product_sizes` | `id`, `product_id`, `name`, `price` (BIGINT), `available`, `sort_order` | FK `product_id` | `D02`, `D03` | `A03`, `A04`, `B01`, `C03` |
| `product_toppings` | `id`, `product_id`, `code`, `name`, `price` (BIGINT), `max_quantity`, `available` | FK `product_id` | `D03` | `A03`, `A04`, `B01`, `C03` |
| `option_groups` | `id`, `code`, `name`, `required`, `min_select`, `max_select`, `sort_order` | PK `id` | `D03` | `A03`, `B01` |
| `option_values` | `id`, `option_group_id`, `name`, `price_delta` (BIGINT), `ingredient_id`, `quantity_milli`, `is_default`, `available`, `sort_order` | FK `option_group_id` | `D03` | `A03`, `B01`, `C03` |
| `product_option_groups` | `product_id`, `option_group_id` | PK `(product_id, option_group_id)` | `D03` | `A03`, `B01` |
| `combo_deals` | `id`, `code` (unique), `name`, `price` (BIGINT), `description`, `starts_at`, `ends_at`, `channels` (json), `choice_groups` (json), `version`, `active` | Unique `code` | `D04` | `A03`, `B01`, `D13` |
| `combo_items` | `id`, `combo_id`, `product_id`, `quantity` | Unique `(combo_id, product_id)` | `D04` | `A03`, `B01`, `C04` |

### 2.3. Nhóm Bàn, Đặt bàn, Giỏ hàng, Đơn hàng, POS, Thanh toán, Hóa đơn & Ca/Két (`A04`–`A07`, `B01`–`B06`, `C07`–`C08`)
| Bảng | Cột chính & Kiểu | Ràng buộc chính | Sở hữu | Được đọc |
|---|---|---|---|---|
| `areas` | `id`, `branch_id`, `code`, `floor`, `name`, `description`, `sort_order`, `active` | FK `branch_id` | `B02` | `A07`, `C07`, `D13` |
| `cafe_tables` | `id`, `branch_id`, `area_id`, `area`, `code`, `name`, `live_name`, `capacity`, `pos_x`, `pos_y`, `qr_token` (unique), `active`, `lock_reason`, `locked_at`, `joined_session_id`, `is_demo`, `deleted_at` | Unique `qr_token` | `B02` | `A05`, `B01`, `C07`, `D12` |
| `table_sessions` | `id`, `cafe_table_id`, `opened_by`, `closed_by`, `session_token`, `guests_count`, `status` (`pending`/`active`/`closed`), `closed_at` | FK `cafe_table_id` | `B02`, `A05` | `B01`, `B03`, `D12`, `D13` |
| `service_requests` | `id`, `cafe_table_id`, `table_session_id`, `type`, `status`, `handled_by`, `handled_at` | FK `cafe_table_id` | `A05`, `B02` | `F03`, `D12` |
| `carts` & `cart_items` | `carts`: `cart_token` (unique), `customer_id`, `branch_id`, `channel`, `voucher_code`, `expires_at`; `cart_items`: `cart_id`, `product_id`, `product_size_id`, `topping_ids`, `option_value_ids`, `quantity`, `unit_price_estimate`, `note` | Unique `cart_token` | `A04` | `A05`, `A06` |
| `pos_drafts` | `id`, `user_id`, `cart_key`, `lines` (json), `request_key` | Unique `(user_id, cart_key)` | `B01` | `F09` |
| `orders` | `id`, `order_code` (unique), `branch_id`, `table_session_id`, `customer_id`, `waiter_id`, `channel` (`dine_in`/`takeaway`/`delivery`), `source` (`pos`/`qr`/`web`), `status` (`open`/`completed`/`cancelled`), `discount_amount`, `discount_reason`, `discount_by`, `surcharge_amount`, `tax_amount`, `delivery_fee`, `voucher_id`, `voucher_code`, `voucher_discount`, `points_redeemed`, `points_discount`, `deposit_amount`, `loyalty_points_awarded`, `pickup_date`, `pickup_number`, `pickup_at`, `contact_name`, `contact_phone`, `pay_method`, `tracking_token`, `version`, `note`, `is_demo`, `completed_at` | Unique `order_code`, `tracking_token` | `B03`, `A05`, `A06` | Toàn hệ thống |
| `order_batches` | `id`, `order_id`, `request_key` (unique), `receipt_token` (unique), `source`, `status` (`pending`/`confirmed`/`rejected`), `rejection_reason`, `confirmed_by`, `confirmed_at` | Unique `request_key`, `receipt_token` | `B03`, `A05` | `C01`, `B01` |
| `order_items` | `id`, `order_batch_id`, `product_id`, `product_size_id`, `name_snapshot`, `size_name_snapshot`, `unit_price` (BIGINT), `quantity`, `line_total` (BIGINT), `discount_allocated` (BIGINT), `topping_ids` (json), `toppings_snapshot` (json), `option_value_ids` (json), `options_snapshot` (json), `recipe_version`, `cogs_amount` (BIGINT), `note`, `status` (`pending`/`preparing`/`ready`/`served`/`cancelled`), `station_code`, `priority`, `started_by`, `started_at`, `ready_at`, `served_by`, `served_at`, `cancel_reason`, `cancelled_by`, `cancelled_at`, `reprepare_count`, `reprepare_reason`, `reprepare_at` | FK `order_batch_id` | `B03`, `C01` | `B04`, `B05`, `C04`, `D12`, `D13` |
| `order_status_histories` | `id`, `order_id`, `order_item_id`, `actor_id`, `action`, `from_status`, `to_status`, `reason`, `snapshot` (json) | FK `order_id` | `B03` | `F04` |
| `payments` | `id`, `order_id`, `user_id`, `cash_shift_id`, `reservation_id`, `method` (`cash`/`transfer`/`card`/`ewallet`), `amount` (BIGINT), `tendered` (BIGINT), `change_given` (BIGINT), `reference`, `bank_transaction_id` (unique), `request_key` (unique), `status` (`pending`/`succeeded`/`failed`/`cancelled`), `failure_reason`, `reconciled_at`, `reconciled_by`, `reconcile_status` | Unique `request_key`, `bank_transaction_id` | `B04` | `B05`, `B06`, `D08`, `D09`, `D12`, `D13` |
| `refunds` | `id`, `order_id`, `order_item_id`, `cash_shift_id`, `user_id`, `approved_by`, `method`, `amount` (BIGINT), `revenue_adjustment` (BIGINT), `reason`, `status`, `request_key` (unique) | Unique `request_key` | `B04` | `B06`, `D08`, `D09`, `D12`, `D13` |
| `receipt_snapshots` | `id`, `order_id` (unique), `payload` (json) | Unique `order_id` | `B05` | `A08` |
| `invoices` | `id`, `invoice_code` (unique), `order_id`, `branch_id`, `status`, `einvoice_provider`, `einvoice_ref`, `einvoice_status`, `adjusted_from_id`, `emailed_to`, `emailed_at`, `payload_snapshot` (json), `issued_by`, `issued_at` | Unique `invoice_code` | `B05` | `A08`, `D13`, `F06` |
| `print_jobs` | `id`, `job_key` (unique), `printer_name`, `job_type`, `reference_type`, `reference_id`, `paper_mm`, `status`, `attempts`, `last_error`, `payload` (json), `created_by` | Unique `job_key` | `B05`, `F06` | `F09` |
| `cash_shifts` | `id`, `branch_id`, `register_name`, `opened_by`, `opened_at`, `opening_cash` (BIGINT), `closed_by`, `closed_at`, `expected_cash` (BIGINT), `counted_cash` (BIGINT), `difference` (BIGINT), `close_note`, `handover_to`, `handover_amount` (BIGINT), `approved_by`, `approved_at`, `approval_note`, `status` (`open`/`closed`), `open_marker` (unique), `close_snapshot` (json) | Unique `open_marker` | `B06` | `B04`, `D09`, `D13` |
| `cash_movements` | `id`, `cash_shift_id`, `user_id`, `type` (`in`/`out`), `amount` (BIGINT), `reason` | FK `cash_shift_id` | `B06` | `D09`, `D13` |
| `cash_shift_adjustments` | `id`, `cash_shift_id`, `amount_delta` (BIGINT), `reason`, `status`, `requested_by`, `approved_by`, `approved_at` | FK `cash_shift_id` | `B06` | `D09`, `F04` |
| `reservations` | `id`, `code` (unique), `branch_id`, `customer_id`, `area_id`, `cafe_table_id`, `table_session_id`, `name`, `phone`, `email`, `reserved_at`, `guests`, `deposit_required`, `deposit_paid`, `note`, `status`, `staff_note`, `checked_in_at`, `no_show_at`, `reminded_at`, `handled_by`, `handled_at`, `staff_request_key` | Unique `code` | `A07`, `C07` | `B02`, `B04` |
| `waiting_guests` | `id`, `name`, `phone`, `guests`, `status` | PK `id` | `C07` | `B02` |
| `delivery_zones` & `deliveries` | `delivery_zones`: `name` (unique), `fee` (BIGINT), `active`; `deliveries`: `order_id` (unique), `delivery_zone_id`, `assigned_to`, `recipient`, `phone`, `address`, `status`, `failure_reason`, `cod_received` (BIGINT), `dispatched_at`, `delivered_at`, `reconciled_at` | Unique `deliveries.order_id` | `C08`, `A06` | `B03`, `B04`, `D13` |

### 2.4. Nhóm Pha chế KDS, Nguyên liệu, BOM, Kho & Mua hàng (`C01`–`C06`)
| Bảng | Cột chính & Kiểu | Ràng buộc chính | Sở hữu | Được đọc |
|---|---|---|---|---|
| `kitchen_stations` | `id`, `code` (unique), `name`, `branch_id`, `sla_minutes`, `active` | Unique `code` | `C01` | `D02`, `F05` |
| `kitchen_events` | `id`, `order_item_id`, `actor_id`, `event_type`, `reason`, `duration_seconds` | FK `order_item_id` | `C01` | `D05`, `D13` |
| `warehouses` | `id`, `code` (unique), `name` (unique), `branch_id`, `is_default`, `active` | Unique `name`, `code` | `C04` | `C02`, `C06`, `F08` |
| `ingredients` | `id`, `code`, `name`, `category`, `unit`, `purchase_unit`, `purchase_factor`, `stock_milli` (BIGINT), `stock_decimal` (DECIMAL 12,3), `reserved_milli` (BIGINT), `low_stock_milli` (BIGINT), `max_stock_milli` (BIGINT), `avg_cost` (DECIMAL), `storage_location`, `storage_condition`, `image_path`, `is_packaging`, `is_semi_finished`, `shelf_life_days`, `active` | PK `id` | `C02` | `C03`, `C04`, `C05`, `C06`, `D12`, `D13` |
| `product_recipes` | `id`, `product_id`, `product_size_id`, `ingredient_id`, `quantity_milli` (BIGINT), `quantity_decimal` (DECIMAL 12,3), `waste_percent`, `version`, `takeaway`, `instructions`, `sla_seconds`, `media_path` | FK `product_id`, `ingredient_id` | `C03` | `C01`, `C04`, `D02` |
| `topping_recipes` | `id`, `product_topping_id`, `ingredient_id`, `quantity_milli` (BIGINT) | FK `product_topping_id` | `C03` | `C04` |
| `recipe_versions` | `id`, `product_id`, `product_size_id`, `version`, `payload` (json), `reason`, `created_by` | Unique `(product_id, product_size_id, version)` | `C03` | `F04` |
| `stock_reservations` | `id`, `order_item_id`, `ingredient_id`, `quantity_milli` (BIGINT), `status` (`reserved`/`consumed`/`released`) | FK `order_item_id` | `C04`, `Shared` | `B03`, `C01` |
| `stock_movements` | `id`, `ingredient_id`, `warehouse_id`, `stock_document_id`, `order_batch_id`, `order_item_id`, `user_id`, `type` (`purchase`/`consume`/`reprepare`/`waste`/`stocktake`/`adjustment`), `change_milli` (BIGINT), `unit_cost`, `reason` | Append-only | `C04`, `Shared` | `D08`, `D12`, `D13` |
| `stock_documents` & `stock_document_lines` | `kind`, `status` (`draft`/`posted`/`reversed`), `warehouse_id`, `target_warehouse_id`, `purchase_order_id`, `supplier_id`, `request_key` (unique), `reason`, `posted_at`, `reversed_at` | Unique `request_key` | `C04`, `C06` | `D10`, `D13`, `F08` |
| `stock_lots` | `id`, `ingredient_id`, `warehouse_id`, `stock_document_id`, `code`, `expires_on`, `quantity_milli` (BIGINT) | FEFO | `C02`, `C04` | `C06`, `D12`, `D13` |
| `stocktakes` & `stocktake_lines` | `stocktakes`: `code` (unique), `warehouse_id`, `kind`, `status`, `request_key` (unique), `approved_by`, `posted_at`; `stocktake_lines`: `ingredient_id`, `system_milli`, `counted_milli`, `delta_milli`, `value_delta` | Unique `code`, `request_key` | `C04` | `D13`, `F04` |
| `waste_classifications` | `id`, `order_item_id`, `ingredient_id`, `stock_movement_id`, `kind`, `quantity_milli`, `cost_amount` (BIGINT), `reason`, `source_key` (unique), `recorded_by` | Unique `source_key` | `C04`, `Shared` | `D08`, `D13` |
| `suppliers`, `supplier_quotes`, `supplier_evaluations`, `supplier_payments` | Hồ sơ NCC, bảng giá, đánh giá chất lượng, thanh toán NCC | Unique `suppliers.code` | `C05` | `C06`, `D10`, `D13` |
| `purchase_requests`, `purchase_orders`, `purchase_order_lines` | Yêu cầu mua hàng, đơn đặt hàng NCC, dòng đặt hàng | Unique `request_key`, `code` | `C06` | `C04`, `D10`, `D13` |

### 2.5. Nhóm Nhân sự, Chấm công, Lương, Thu chi, Sổ quỹ, Công nợ, Tài sản (`D05`–`D11`)
| Bảng | Cột chính & Kiểu | Sở hữu | Được đọc |
|---|---|---|---|
| `employees` | `code` (unique), `user_id` (unique), `branch_id`, `full_name`, `phone`, `email`, `hire_date`, `resigned_at`, `position`, `department`, `employment_type`, `hourly_rate`, `shift_rate`, `monthly_salary`, `status` | `D05` | `A02`, `D06`, `D07`, `D13` |
| `work_shifts`, `work_schedules`, `leave_requests`, `attendance_records`, `attendance_adjustments` | Lịch ca, phân ca, nghỉ phép/đổi ca, chấm công vào/ra, điều chỉnh chấm công có duyệt | `D06` | `D07`, `D12`, `D13`, `F03` |
| `payroll_runs`, `payroll_items`, `salary_payments` | Bảng lương kỳ (`YYYY-MM`), dòng lương chi tiết (BIGINT), lịch sử chi trả lương | `D07` | `D08`, `D13` |
| `finance_categories`, `finance_vouchers`, `business_expenses` | Danh mục thu/chi, chứng từ thu/chi đã post (`source_key` unique), chi phí kinh doanh | `D08`, `Shared` | `D09`, `D12`, `D13` |
| `finance_accounts`, `finance_cash_book`, `fund_transfers` | Quỹ tiền mặt/ngân hàng, sổ quỹ chạy (`source_key` unique), chuyển quỹ 2 vế | `D09`, `Shared` | `B06`, `D08`, `D12`, `D13` |
| `business_debts`, `debt_payments` | Khoản phải thu/phải trả, phân bổ thanh toán công nợ (`source_key` unique) | `D10` | `C05`, `C06`, `D13`, `F03` |
| `business_assets`, `asset_maintenances` | Tài sản/thiết bị quán, lịch bảo trì & sửa chữa | `D11` | `D08`, `F06` |

### 2.6. Nhóm Khách hàng CRM, Loyalty, Khuyến mãi, Voucher, Chiến dịch, CSKH, CMS & SEO (`E01`–`E08`, `A08`–`A09`)
| Bảng | Cột chính & Kiểu | Sở hữu | Được đọc |
|---|---|---|---|
| `customers`, `customer_addresses`, `customer_favorites`, `crm_segments`, `crm_segment_members`, `crm_interactions` | Hồ sơ khách, địa chỉ giao, món yêu thích, phân nhóm khách, lịch sử tương tác | `E01`, `A08` | `B01`, `B03`, `E02`–`E06`, `D13` |
| `membership_tiers`, `customer_loyalty`, `loyalty_transactions` | Hạng thành viên, số dư điểm, sổ cái điểm bất biến (`source_key` unique) | `E02`, `Shared` | `A08`, `B01`, `B04`, `D13` |
| `promotions`, `promotion_versions` | Chương trình khuyến mãi (%, tiền, mua X tặng Y, Happy Hour...), phiên bản rule | `E03` | `A01`, `A04`, `B01`, `D13` |
| `marketing_vouchers`, `voucher_redemptions` | Mã giảm giá, trần giảm `max_discount`, gán khách/nhóm, lượt sử dụng (`source_key` unique) | `E04`, `Shared` | `A04`, `A08`, `B01`, `B04`, `D13` |
| `marketing_campaigns`, `marketing_campaign_recipients` | Chiến dịch Email/SMS/Zalo/Web có lọc consent | `E05` | `D08`, `D13` |
| `reviews`, `contact_messages`, `support_tickets` | Đánh giá món/dịch vụ, liên hệ, ticket khiếu nại & SLA | `E06`, `A09` | `A01`, `D13` |
| `cms_banners`, `cms_pages`, `cms_page_versions`, `site_posts`, `site_photos` | Banner, trang tĩnh draft/published, bài viết/sự kiện/FAQ/chính sách, thư viện ảnh | `E07` | `A01`, `A02`, `A09` |
| `seo_redirects`, `analytics_events` | Redirect 301/302 chống vòng lặp, sự kiện phân tích tuân thủ cookie consent | `E08` | `A01`–`A09` |

### Chỉ mục tốc độ (`2026_12_23_200000_add_speed_indexes`)

| Bảng | Chỉ mục |
|---|---|
| `orders` | `(status, completed_at)`, `(created_at)` |
| `order_batches` | `(order_id, status)` |
| `order_items` | `(order_batch_id, status)`, `(product_id, status)` |
| `payments` | `(order_id, status)`, `(status, created_at)`, `(cash_shift_id)` |
| `stock_movements` | `(ingredient_id, created_at)`, `(order_item_id)` |
| `audit_logs` | `(subject_type, subject_id)` |
| `cash_movements` | `(cash_shift_id)` |

---

## 3. Chữ ký hàm dùng chung trong `App\Domains\Shared`

Tất cả các Controller của 54 module kế thừa `App\Domains\Shared\DomainController` và sử dụng các dịch vụ chuẩn sau:

### 3.1. `App\Domains\Shared\MoneyService`
- `MoneyService::priceLines(array $lines, bool $isDemo = false, string $channel = 'dine_in', ?int $branchId = null): array`
- `MoneyService::allocateDiscount(iterable $lines, int $discount): array`
- `MoneyService::summarizeOrder(object|int $order): array` → trả về `subtotal`, `discount`, `delivery_fee`, `surcharge`, `tax`, `points_discount`, `payable`, `revenue_refunds`, `paid`, `refunded`, `net_paid`, `outstanding`, `credit`, `status`
- `MoneyService::tryCompleteOrder(int $orderId): bool`
- `MoneyService::formatVnd(int $amount): string`

### 3.2. `App\Domains\Shared\InventoryService`
- `InventoryService::decimalToMilli(string|int $decimal): int`
- `InventoryService::milliToDecimal(int $milli): string`
- `InventoryService::format(int $milli): string`
- `InventoryService::requirementsForItem(object $item): array`
- `InventoryService::reserveForBatch(int $batchId): void`
- `InventoryService::consumeForItem(int $itemId): void`
- `InventoryService::releaseForItem(int $itemId): bool`
- `InventoryService::classifyCancelledAfterPrep(int $itemId, string $reason, ?int $actorId = null): int`
- `InventoryService::consumeReprepareForItem(int $itemId, string $reason = 'Pha lại món', ?string $idempotencyKey = null): void`
- `InventoryService::recordPurchase(object $ingredient, int $quantityMilli, int $totalCost, string $reason, array $links = []): string`
- `InventoryService::estimatedCost(int $productId, ?int $sizeId = null, array $toppingIds = []): int`

### 3.3. `App\Domains\Shared\PaymentService`
- `PaymentService::recordPayment(int $orderId, array $data, ?int $actorId = null): array`
- `PaymentService::recordRefund(int $orderId, array $data, ?int $actorId = null): int`
- `PaymentService::postFinanceVoucher(string $direction, string $categoryCode, int $amount, string $fund, string $description, string $sourceKey, ?int $userId = null): int`

### 3.4. `App\Domains\Shared\IdempotencyService`
- `IdempotencyService::run(string $scope, string $key, array $payload, callable $callback, ?int $actorId = null, string $guard = 'web', int $ttlHours = 72): array`
- `IdempotencyService::hashPayload(array $payload): string`

### 3.5. `App\Domains\Shared\AuditService`
- `AuditService::record(string $action, string $subjectType, int $subjectId, array $details = [], ?array $before = null, ?array $after = null, ?string $reason = null, ?int $branchId = null, ?int $actorId = null): int`
- `AuditService::diff(object|array $before, array $after): array`
- `AuditService::maskSensitive(array $data): array`

### 3.6. `App\Domains\Shared\RbacService`
- `RbacService::rolesOf(?object $user = null): array`
- `RbacService::hasAnyRole(array $allowedRoles, ?object $user = null): bool`
- `RbacService::allowed(string $permission, ?object $user = null): bool`
- `RbacService::requireRoles(array $allowedRoles): void`
- `RbacService::requirePermission(string $permission): void`
- `RbacService::defaultBranchId(): int`
- `RbacService::canAccessBranch(int $branchId, ?object $user = null): bool`
- `RbacService::requireBranchAccess(int $branchId): void`

### 3.7. `App\Domains\Shared\DocumentSequenceService` & `OutboxService`
- `DocumentSequenceService::next(string $prefix, ?int $branchId = null, ?string $period = null, int $pad = 5): string`
- `OutboxService::publish(string $eventType, string $aggregateType, int $aggregateId, array $payload = [], ?int $branchId = null): string`

---

## 4. Quy ước Route, Tên Route & Middleware (Chống xung đột 100%)

> **QUY TẮC BẤT KHẢ XÂM PHẠM:** Tuyệt đối KHÔNG định nghĩa lại các URI hoặc `->name(...)` đã tồn tại trong `app/routes/web.php`! Mỗi module `<MÃ>` sử dụng đúng namespace URI và tên route riêng của mình bên dưới.

| Phân hệ | File đích của Lead | Prefix URI chuẩn cho module `<mã>` | Prefix tên route | Middleware mặc định |
|---|---|---|---|---|
| **A (Website & QR)** | `app/routes/domain_a.php` | `/web/a01` … `/web/a09` | `a01.*` … `a09.*` | Công khai (`web`); riêng thao tác tài khoản `A08` dùng `auth:customer` |
| **B (Bán hàng POS)** | `app/routes/domain_b.php` | `/pos/b01` … `/pos/b06` | `b01.*` … `b06.*` | `['auth:web', \App\Http\Middleware\EnsureOwnerTwoFactor::class]` |
| **C (Vận hành KDS & Kho)** | `app/routes/domain_c.php` | `/ops/c01` … `/ops/c08` | `c01.*` … `c08.*` | `['auth:web', \App\Http\Middleware\EnsureOwnerTwoFactor::class]` |
| **D (Quản trị & Báo cáo)** | `app/routes/domain_d.php` | `/mgmt/d01` … `/mgmt/d13` | `d01.*` … `d13.*` | `['auth:web', \App\Http\Middleware\EnsureOwnerTwoFactor::class]` |
| **E & F (CRM & Hệ thống)** | `app/routes/domain_ef.php` | `/sys/e01` … `/sys/e08`, `/sys/f01` … `/sys/f10` | `e01.*` … `f10.*` | `['auth:web', \App\Http\Middleware\EnsureOwnerTwoFactor::class]` (trừ health-check công khai `/sys/f09/health`, login/recovery `F01`, SEO `E08` công khai) |

- Trong mỗi Controller action, luôn gọi `$this->requireRoles([...])` và/hoặc `$this->requirePermission('...')` ở ngay đầu hàm để đảm bảo kiểm tra phân quyền tại Server (`403 Forbidden` khi không đủ quyền).
