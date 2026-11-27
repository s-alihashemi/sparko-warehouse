# Sparko Warehouse

[![CI](https://github.com/s-alihashemi/sparko-warehouse/actions/workflows/ci.yml/badge.svg)](https://github.com/s-alihashemi/sparko-warehouse/actions/workflows/ci.yml)
![WordPress](https://img.shields.io/badge/WordPress-6.0%2B-21759B)
![PHP](https://img.shields.io/badge/PHP-8.0%2B-777BB4)
![License](https://img.shields.io/badge/License-GPL--2.0--or--later-green)
![Release](https://img.shields.io/badge/Release-v1.4.0-orange)

**Sparko Warehouse** is a standalone, double-entry ledger multi-warehouse inventory management plugin for WordPress. It includes item Kardex history, stocktake reconciliation, atomic inter-warehouse transfers, native LTR & RTL support (including optional Jalali / Solar Hijri calendar), and an opt-in WooCommerce SKU sync bridge.

> **Open-Source Release Note:** Over the past year, we developed and hardened Sparko Warehouse across real e-commerce and distribution operations that needed reliable multi-warehouse stock control inside WordPress—without turning their site into a bloated ERP or relying exclusively on WooCommerce postmeta. Following internal stabilization of `v1.4.0`, we are releasing the codebase publicly under GPL-2.0-or-later.

---

## Key Features

- **Immutable Double-Entry Stock Ledger**
  - Every stock change flows through numbered documents (`initial`, `receipt`, `issue`, `transfer`, `adjustment`, `return_in`, `return_out`, `reversal`).
  - Draft documents do not mutate stock balances; finalization executes inside an atomic SQL transaction (`START TRANSACTION` / `FOR UPDATE`) with negative-stock prevention.
  - Finalized documents cannot be edited or deleted directly—corrections are recorded cleanly via **Reversal Documents** with audit reasons.
- **Multi-Warehouse & Inter-Warehouse Transfers**
  - Manage multiple warehouses (`WH-MAIN`, regional hubs, retail stockrooms) with independent per-warehouse stock balances and single-operation atomic transfers.
- **LTR + Automatic RTL & Optional Jalali Calendar**
  - Scoped Navy / White / Orange admin UI that leaves standard WordPress screens untouched and adapts automatically to LTR and RTL WordPress locales (`is_rtl()`).
  - Supports both Gregorian (ISO) and Jalali (Solar Hijri) calendars (`Sparko_WH_Jalali`), bilingual numeral normalization, multi-currency display (`USD`, `EUR`, `IRT`, `IRR`), and keyboard shortcut (`/`) barcode scanner focus.
- **Stocktake & Item Kardex**
  - Physical count sheets automatically compute system variance and post adjustment documents upon approval.
  - Per-item, per-warehouse Kardex ledger with running balances, print stylesheets, and **UTF-8 BOM CSV export/import** compatible with Microsoft Excel.
- **Granular Roles, Security & Audit Trail**
  - Custom roles (`sparko_warehouse_manager`, `sparko_storekeeper`, `sparko_viewer`), strict capability checks, WordPress nonces, `$wpdb->prepare()` queries, idempotency tokens against double-clicks, and an immutable `audit_log` table.
- **Optional WooCommerce Bridge**
  - Works 100% independently of WooCommerce. When enabled in settings, automatically syncs WooCommerce order stock reductions and restorations (`woocommerce_reduce_order_stock` / `woocommerce_restore_order_stock`) by SKU with order-meta deduplication.

---

## Architecture Overview

```text
sparko-warehouse/
├── .github/
│   ├── workflows/ci.yml            # PHP 8.0–8.3 syntax lint + verification suite
│   ├── ISSUE_TEMPLATE/             # Bug report & feature request templates
│   └── PULL_REQUEST_TEMPLATE.md
├── sparko-warehouse.php            # Plugin bootstrap, activation/deactivation lifecycle
├── uninstall.php                   # Opt-in data removal (preserves ledger by default)
├── includes/
│   ├── class-sparko-db.php         # Versioned dbDelta schema (6 custom tables + indexes)
│   ├── class-sparko-jalali.php     # Gregorian/Jalali date & numeral helpers
│   ├── class-sparko-roles.php      # Roles, capabilities, nonces & idempotency guard
│   ├── class-sparko-inventory.php  # Core ledger, documents, stocktake, Kardex & CSV engine
│   ├── class-sparko-woocommerce.php# Optional SKU-matched WooCommerce order sync
│   └── class-sparko-admin.php      # Scoped admin dashboard & management views
└── assets/
    ├── css/admin.css               # Responsive LTR/RTL styling + @media print rules
    └── js/admin.js                 # Dynamic line items, barcode shortcut & submit guard
```

### Custom Database Schema

| Table | Purpose |
| :--- | :--- |
| `{prefix}sparko_warehouses` | Warehouse directory, unique codes, and active status |
| `{prefix}sparko_items` | SKU-indexed catalog, barcodes, units, min-stock & unit cost |
| `{prefix}sparko_contacts` | Suppliers and recipients directory |
| `{prefix}sparko_documents` | Numbered inventory documents (`draft` / `finalized` / `reversed`) |
| `{prefix}sparko_ledger` | Double-entry posted/unposted quantity movements per item & warehouse |
| `{prefix}sparko_audit_log` | Append-only operational audit trail |

---

## Installation

1. Clone or download this repository into your WordPress plugins directory:
   ```bash
   cd wp-content/plugins
   git clone https://github.com/s-alihashemi/sparko-warehouse.git
   ```
2. Activate **Sparko Warehouse** from **WordPress Admin → Plugins**.
3. Open **Sparko Warehouse** in the admin sidebar—the default `WH-MAIN` warehouse (`Main Warehouse`) and default settings are seeded automatically.

---

## Contributing & Security

- See [CONTRIBUTING.md](CONTRIBUTING.md) for development guidelines and local lint/test commands.
- See [SECURITY.md](SECURITY.md) for responsible vulnerability reporting.
- See [CHANGELOG.md](CHANGELOG.md) for the full version history (`v1.0.0` through `v1.4.0`).

## License

Licensed under the [GPL-2.0-or-later](LICENSE).
