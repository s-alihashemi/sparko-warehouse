# Contributing to Sparko Warehouse

Thank you for contributing to **Sparko Warehouse**!

## Development Workflow

1. Fork the repository and create a feature branch from `main`.
2. Keep changes focused and preserve our core ledger invariants:
   - Never edit or delete finalized inventory documents directly; always emit a reversal document.
   - Enforce `Sparko_WH_Roles::verify_request()` on all admin POST actions.
   - Parameterize every dynamic SQL value with `$wpdb->prepare()`.
   - Escape all HTML output using `esc_html()`, `esc_attr()`, and `esc_url()`.
3. Run the structural test suite and PHP syntax lint before opening a PR:

```bash
find . -name "*.php" -print0 | xargs -0 -n1 php -l
python -m unittest tests/verify_plugin.py -v
```

4. Open a Pull Request describing your change and test coverage.
