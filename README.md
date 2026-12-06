# Community Connect website

WordPress code for community-connect.cc.

| Folder | What it is |
|---|---|
| `cc-fleet/` | The CC Fleet plugin: bikes, riders, loans, calendar, request form, emails, bike pages. |
| `community-connect/` | The block theme (Mobile 2027 design). Content and images are edited in Appearance → Editor. |
| `community-connect/inc/shop/` | The shop (WooCommerce + Yoco): Standert-style shop and product pages, size pills, sponsorship amounts, cart drawer, checkout rules and the one-click store setup (WooCommerce → CC store setup). Only loads when WooCommerce is active. |
| `community-connect/inc/report/` | The private Report 2026 page at `/report-2026/`: two passwords (Standert view, partner view) in Settings → Report 2026. Its words and figures live in the site's database, never in this public repository; only the page's code, style, script and photos are here. |
| `community-connect/inc/legal/` | Imprint and privacy policy (created as drafts), the cookie notice and Google Analytics 4 (Settings → General → Measurement ID). |
| `tools/landing/` | Source of the home-page fragments (`build.py` writes into `cc-fleet/`). |
| `tools/theme/` | Generator for the theme's templates and patterns. |

## Releasing an update

1. Raise the version: `Version:` in `cc-fleet/cc-fleet.php` (and `CC_FLEET_VERSION`) and/or `Version:` in `community-connect/style.css`.
2. Commit and push to `main`.
3. The **Release** workflow sees the new version, builds `cc-fleet-<version>.zip` and `community-connect-<version>.zip` and publishes a release (it can also be run by hand under Actions → Release → Run workflow).
4. The site checks every 12 hours (or immediately via Fleet Manager → Updates → *Save and check now*) and shows the update under Plugins / Themes.

Never commit rider data, exports or passwords. Test data uses `example.org` addresses and `082 555 …` numbers.
