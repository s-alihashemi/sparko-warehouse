"""Static & structural verification suite for Sparko Warehouse PHP plugin."""

from __future__ import annotations

import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent


class TestSparkoPluginStructure(unittest.TestCase):
    def test_required_files_exist(self) -> None:
        required = [
            "sparko-warehouse.php",
            "uninstall.php",
            "README.md",
            "CHANGELOG.md",
            "CONTRIBUTING.md",
            "SECURITY.md",
            "readme.txt",
            "LICENSE",
            ".github/workflows/ci.yml",
            ".github/PULL_REQUEST_TEMPLATE.md",
            "includes/class-sparko-db.php",
            "includes/class-sparko-jalali.php",
            "includes/class-sparko-roles.php",
            "includes/class-sparko-inventory.php",
            "includes/class-sparko-woocommerce.php",
            "includes/class-sparko-admin.php",
            "assets/css/admin.css",
            "assets/js/admin.js",
        ]
        for rel in required:
            self.assertTrue((ROOT / rel).exists(), f"Missing required file: {rel}")

    def test_php_files_have_abspath_guard_and_balanced_braces(self) -> None:
        php_files = list(ROOT.glob("*.php")) + list((ROOT / "includes").glob("*.php"))
        for path in php_files:
            text = path.read_text(encoding="utf-8")
            self.assertTrue(text.startswith("<?php"), f"{path.name} must start with <?php")
            if path.name == "uninstall.php":
                self.assertIn("WP_UNINSTALL_PLUGIN", text)
            else:
                self.assertIn("ABSPATH", text, f"{path.name} missing ABSPATH guard")

            # Strip single/double quoted strings and comments roughly to verify brace balance.
            stripped = re.sub(r"//.*?$|/\*.*?\*/|'(?:\\.|[^'])*'|\"(?:\\.|[^\"])*\"", "", text, flags=re.S | re.M)
            self.assertEqual(stripped.count("{"), stripped.count("}"), f"Unbalanced braces in {path.name}")
            self.assertEqual(stripped.count("("), stripped.count(")"), f"Unbalanced parens in {path.name}")

    def test_admin_post_actions_enforce_nonces_and_caps(self) -> None:
        admin_code = (ROOT / "includes/class-sparko-admin.php").read_text(encoding="utf-8")
        post_block = admin_code.split("private function handle_post_actions()", 1)[1].split(
            "private function handle_result(", 1
        )[0]
        actions = re.findall(r"case '([a-z_]+)':", post_block)
        self.assertGreaterEqual(len(actions), 8)
        for act in actions:
            pattern = rf"case '{act}':.*?Sparko_WH_Roles::verify_request\("
            self.assertRegex(post_block, re.compile(pattern, re.S), f"Action {act} missing verify_request")


if __name__ == "__main__":
    unittest.main()
