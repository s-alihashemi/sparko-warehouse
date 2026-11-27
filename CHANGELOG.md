# Changelog

All notable changes to **Sparko Warehouse** are documented in this file.

## [1.4.0] - 2026-11-27 (First Public Open-Source Release)
### Added
- Public repository release under GPL-2.0-or-later after 12 months of internal production deployments.
- Complete English developer documentation, schema reference, and WordPress.org `readme.txt`.
- Opt-in WooCommerce order stock sync (`woocommerce_reduce_order_stock` / `woocommerce_restore_order_stock`) with order-meta idempotency guards.

## [1.3.0] - 2026-08-14
### Added
- Stocktake reconciliation workflow (`انبارگردانی`) calculating count variance and posting approved adjustment documents.
- Printable RTL document & Kardex stylesheets (`@media print`).
- UTF-8 BOM CSV export and bulk initial-stock CSV importer.

## [1.2.0] - 2026-05-03
### Added
- Custom WordPress roles (`sparko_warehouse_manager`, `sparko_storekeeper`, `sparko_viewer`) and granular capability enforcement.
- Idempotency transient guard preventing duplicate form submissions on slow connections.
- Immutable Audit Log (`sparko_audit_log`) tracking item, document, warehouse, and settings mutations.

## [1.1.0] - 2026-02-19
### Added
- Algorithmic Gregorian-to-Jalali calendar converter (`Sparko_WH_Jalali`) and Persian/Arabic numeral normalization.
- 7-day inbound vs. outbound dashboard bar chart and low-stock / out-of-stock KPI cards.
- Reversal documents (`سند معکوس اصلاحی`) replacing direct editing/deletion of finalized documents.

## [1.0.0] - 2025-11-30
### Added
- Initial internal production release: custom `dbDelta` schema (`warehouses`, `items`, `contacts`, `documents`, `ledger`), atomic `START TRANSACTION` document posting, and negative-stock prevention.
