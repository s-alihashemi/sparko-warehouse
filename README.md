# Sparko Warehouse (`انبار اسپارکو`)

![WordPress](https://img.shields.io/badge/WordPress-6.0%2B-21759B)
![PHP](https://img.shields.io/badge/PHP-8.0%2B-777BB4)
![License](https://img.shields.io/badge/License-GPL--2.0--or--later-green)
![Version](https://img.shields.io/badge/Release-v1.4.0-orange)

**Sparko Warehouse** is a standalone, ledger-backed multi-warehouse inventory management plugin for WordPress, crafted with a native **Persian (RTL)** interface, **Jalali (Solar Hijri) calendar** support, **item Kardex**, **stocktake reconciliation**, and an optional **WooCommerce SKU bridge**.

> **Why we built and open-sourced this:** Over the past year, we developed and hardened Sparko Warehouse across real Persian e-commerce and distribution operations that needed reliable multi-warehouse stock control inside WordPress—without turning their site into a bloated ERP or relying exclusively on WooCommerce stock meta. After stabilizing `v1.4.0` in production, we are releasing the codebase publicly for the WordPress and Persian developer community.

---

## Key Features

- **Immutable Double-Entry Stock Ledger**
  - Every stock change flows through numbered documents (`initial`, `receipt`, `issue`, `transfer`, `adjustment`, `return_in`, `return_out`, `reversal`).
  - Draft documents do not mutate stock balances; finalization executes inside an atomic SQL transaction (`START TRANSACTION` / `FOR UPDATE`) with negative-stock prevention.
  - Finalized documents cannot be edited or deleted directly—corrections are recorded cleanly via **Reversal Documents** with audit reasons.
- **Multi-Warehouse & Inter-Warehouse Transfers**
  - Manage multiple warehouses (`انبار مرکزی`, regional hubs, retail stockrooms) with independent per-warehouse stock balances and single-operation atomic transfers.
- **Native Persian RTL UX & Jalali Calendar**
  - Scoped Navy / White / Orange admin UI that leaves standard WordPress screens untouched.
  - Built-in Gregorian-to-Jalali converter (`Sparko_WH_Jalali`), Persian/Arabic digit input normalization, Rial/Toman currency formatting, and keyboard shortcut (`/`) barcode scanner focus.
- **Stocktake (`انبارگردانی`) & Item Kardex (`کاردکس کالا`)**
  - Physical count sheets automatically compute system variance and post adjustment documents upon approval.
  - Per-item, per-warehouse Kardex ledger with running balances, printable RTL layouts, and **UTF-8 BOM CSV export/import** compatible with Microsoft Excel.
- **Granular Roles, Security & Audit Trail**
  - Custom roles (`sparko_warehouse_manager`, `sparko_storekeeper`, `sparko_viewer`), strict capability checks, WordPress nonces, `$wpdb->prepare()` queries, idempotency tokens against double-clicks, and an immutable `audit_log` table.
- **Optional WooCommerce Bridge**
  - Works 100% independently of WooCommerce. When enabled in settings, automatically syncs WooCommerce order stock reductions and restorations (`woocommerce_reduce_order_stock` / `woocommerce_restore_order_stock`) by SKU with order-meta deduplication.

---

## Architecture Overview

```text
sparko-warehouse/
├── sparko-warehouse.php            # Plugin bootstrap, activation/deactivation lifecycle
├── uninstall.php                   # Opt-in data removal (preserves ledger by default)
├── includes/
│   ├── class-sparko-db.php         # Versioned dbDelta schema (6 custom tables + indexes)
│   ├── class-sparko-jalali.php     # Jalali calendar conversion & bilingual digit helpers
│   ├── class-sparko-roles.php      # Roles, capabilities, nonces & idempotency guard
│   ├── class-sparko-inventory.php  # Core ledger, documents, stocktake, Kardex & CSV engine
│   ├── class-sparko-woocommerce.php# Optional SKU-matched WooCommerce order sync
│   └── class-sparko-admin.php      # Scoped Persian RTL admin dashboard & views
└── assets/
    ├── css/admin.css               # Responsive RTL styling + @media print rules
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
3. Open **انبار اسپارکو** in the admin sidebar—the default `WH-MAIN` warehouse (`انبار مرکزی`) and default settings are seeded automatically.

---

## Roadmap & Contributions

Pull requests, issue reports, and RTL UX improvements are welcome. Planned milestones include REST API endpoints for external ERP integration, batch/expiry tracking, and barcode label printing templates.

## License

Licensed under the [GPL-2.0-or-later](LICENSE).
