# Third-party notices

SecDesk itself is licensed under the MIT License. See [LICENSE](LICENSE).

## Bundled runtime assets

| Component | Location | License | Notes |
| --- | --- | --- | --- |
| Bootstrap 5.3.3 | `public/assets/vendor/bootstrap/` | MIT | Copyright The Bootstrap Authors. Full text in `public/assets/vendor/bootstrap/LICENSE`. The minified CSS/JS files also carry the MIT header. |
| Lucide icons | `public/assets/icons/` | ISC | Copyright (c) 2026 Lucide Icons and Contributors. Only the SVG files used by the interface are stored. Full text in `public/assets/icons/LICENSE`. |

No Composer runtime PHP packages are required beyond PHP extensions listed in `composer.json`.

## Development-only Composer packages

These packages are used for local and CI quality checks. They are not included in portable release ZIPs built with `composer install --no-dev`.

| Package | License |
| --- | --- |
| phpunit/phpunit | BSD-3-Clause |
| phpstan/phpstan | MIT |
| squizlabs/php_codesniffer | BSD-3-Clause |

Their own dependency trees remain under their published licenses when installed for development.
