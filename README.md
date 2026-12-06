# ErgoFishing

![ErgoFishing: a pixel angler on a pier at sunset, fish swimming in the pond](public/img/banner.png)

A project made to **learn ErgoScript** (eUTXO, registers, commit-reveal, contract-to-contract, block deadlines, context extension), not a casino. The `/about` page explains each concept.

Fishing on Ergo: the player casts bait (ERG) into their own Bait box, the house adds ERG to the shared line, and the line is revealed about 2 blocks later; the pond is open 24/7.
The contract computes the result from `hash(the line's own secret ++ the player's salt)`. Full design: [DESIGN.md](DESIGN.md). Box diagram: [docs/box-flow.html](docs/box-flow.html).

- `contracts/*.es`: Bait, Cast, Revealed. `contracts.mjs` compiles them; `npm test` runs every path (honest and cheating) with sigmastate on a mock chain.
- `app/Commands/Run.php`: `php spark fishing:run`, cron every minute (reveal, settle, match, reconcile: reveal comes first because it has a deadline and needs a house box to pay the fee).
- `app/Commands/Send.php`: `php spark fishing:send <address> <ERG> | --keep <ERG> [--dry-run] [--yes]`, withdraws ERG from the house wallet (game + treasury), asks before sending.
- `app/Controllers/Pond.php` + `app/Views/pond.php` + `public/js/fishing-tx.js`: the page and API (`/api/state`, `/api/casts`, `/api/salt`, `/api/box/<id>`). One line at a time; the basket shows 3 steps and tx links; the angler on the pond scene (`public/js/scene.js`) follows the player's state.
- Pages `/rules` (rules, contract source), `/about` (learning ErgoScript, projects by the same author), `/sitemap.xml`. Every page shares
  `app/Views/_head.php` (SEO, Open Graph, JSON-LD); `public/img/banner.png` (1536×864) is the share image (`og:image`, `twitter:image`).
- Sprites: `resources/sprites/sheet*.png` (made with NanoGPT from the banner) → `python3 bin/sprites.py` (needs Pillow) →
  `public/js/sprites.js` (rows of 32-colour PICO-8 palette keys), drawn by `public/js/scene.js`;
  the catch dialog's big portraits come from `resources/sprites/catch.png` → `public/img/catch/*.png`;
  the logo and the app icons (favicon, home screen, `public/manifest.webmanifest`) from `resources/sprites/logo.png` → `public/img/logo.png`, `icon-*.png`.
- `npm run test:e2e`: the real app + cron + the page's JS on ergo_php's fake node (needs a checkout of `../ergo_php`, or `ERGO_PHP_DIR`).

Setup: `composer install`, `npm ci` (only for tests / building assets), configure `.env` from `env` (HOUSE_MNEMONIC, ERGO_NODE_URL with
extraIndex, FISHING_MAX_BAIT), fund the house wallet's index 0 address with ERG, then cron:
`* * * * * cd /var/www/ergo_fishing && php spark fishing:run >> writable/logs/fishing-run.log 2>&1`.
Back up `writable/fishing.sqlite` (the salts players have sent); each line's secret can be recomputed from HOUSE_MNEMONIC.
