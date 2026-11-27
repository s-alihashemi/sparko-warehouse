## Summary
Describe what this pull request changes and why.

## Checklist
- [ ] All PHP files pass `php -l`
- [ ] `python -m unittest tests/verify_plugin.py -v` passes
- [ ] All new POST handlers enforce capability checks and `wp_verify_nonce()`
- [ ] Database queries use `$wpdb->prepare()`
- [ ] Stock ledger mutations remain atomic and reversible only via reversal documents
