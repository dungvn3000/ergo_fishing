# ErgoFishing

![ErgoFishing: a pixel angler on a pier at sunset, fish swimming in the pond](public/img/banner.png)

A project made to **learn ErgoScript** (eUTXO, registers, commit-reveal, contract-to-contract, block deadlines, context extension), not a casino. The `/about` page explains each concept.

Fishing on Ergo: the player casts bait (ERG) into their own Bait box, the house adds ERG to the shared line, and the line is revealed about 2 blocks later; the pond is open 24/7.
The contract computes the result from `hash(the line's own secret ++ the player's salt)`. Full design: [DESIGN.md](DESIGN.md). Box diagram: [docs/box-flow.html](docs/box-flow.html).

- `contracts/*.es`: Bait, Cast, Revealed. `contracts.mjs` compiles them; `npm test` runs every path (honest and cheating) with sigmastate on a mock chain.
- `app/Commands/Run.php`: `php spark fishing:run`, cron every minute (reveal, settle, match, reconcile: reveal comes first because it has a deadline and needs a house box to pay the fee).
- `app/Commands/Split.php`: `php spark fishing:split [--size <ERG>] [--max-boxes <n>] [--if-below <n>] [--dry-run]`, splits the house wallet into equal boxes (default: one line of the biggest bait + fee, at least 1 ERG) in one tx, so a match does not lock all the funds until its change confirms; cron it with `--if-below`.
- `app/Commands/Send.php`: `php spark fishing:send <address> <ERG> | --keep <ERG> [--dry-run] [--yes]`, withdraws ERG from the house wallet (game + treasury), asks before sending.
- `app/Controllers/Pond.php` + `app/Views/pond.php` + `public/js/fishing-tx.js`: the page and API (`/api/state`, `/api/casts`, `/api/salt`, `/api/box/<id>`). One line at a time; the basket shows 3 steps and tx links; the angler on the pond scene (`public/js/scene.js`) follows the player's state.
- Pages `/rules` (rules, contract source), `/about` (learning ErgoScript, projects by the same author), `/sitemap.xml`. Every page shares
  `app/Views/_head.php` (SEO, Open Graph, JSON-LD); `public/img/banner.png` (1536×864) is the share image (`og:image`, `twitter:image`).
- Sprites: `resources/sprites/sheet*.png` (made with NanoGPT from the banner) → `python3 bin/sprites.py` (needs Pillow) →
  `public/js/sprites.js` (rows of 32-colour PICO-8 palette keys), drawn by `public/js/scene.js`;
  the catch dialog's big portraits come from `resources/sprites/catch.png` → `public/img/catch/*.png`;
  the logo from `resources/sprites/logo2.png` → `public/img/logo.png`; the app icons (favicon, home screen, `public/manifest.webmanifest`) from `resources/sprites/logo.png` → `public/img/icon-*.png`.
- `npm run test:e2e`: the real app + cron + the page's JS on ergo_php's fake node (needs a checkout of `../ergo_php`, or `ERGO_PHP_DIR`).

Setup: `composer install`, `npm ci` (only for tests / building assets), configure `.env` from `env` (HOUSE_MNEMONIC, ERGO_NODE_URL with
extraIndex, FISHING_MAX_BAIT), fund the house wallet's index 0 address with ERG, then cron.

**Cron runs as the web server's user** (the one PHP-FPM runs as, `www-data` on Debian/Ubuntu), never root: `fishing.sqlite` is
created owner-only (0600) and the cache files belong to whoever writes them first, so a root cron locks the page out
(`/api/state` fails, salts cannot be sent) or makes every request recompile the contracts. Before opening the game:
```
chown -R www-data:www-data /var/www/ergo_fishing/writable
crontab -u www-data -e
* * * * * cd /var/www/ergo_fishing && php spark fishing:run >> writable/logs/fishing-run.log 2>&1
*/10 * * * * cd /var/www/ergo_fishing && php spark fishing:split --if-below 5 >> writable/logs/split.log 2>&1
```
Run `php spark fishing:send` as that user too (`sudo -u www-data php spark fishing:send ...`).
That user must be able to run Node (the wallet CLI): with Node under root's nvm or outside cron's short PATH, set
`NODE_BIN` in `.env` to an absolute path it can read, e.g. `/usr/bin/node`; check with `sudo -u www-data php spark fishing:run`.
**Alerts:** set `NOTIFY_EMAIL` and `email.*` (see `env`): `fishing:run` mails when a line is 20 blocks past castEnd and still not
revealed (at 30 its player may take the whole Cast box) or after 5 failed runs in a row. Those mails need the job to run at all,
so also point `FISHING_PING_URL` at an uptime monitor (e.g. healthchecks.io, alert after ~10 minutes without a ping).
Back up `writable/fishing.sqlite` (the salts players have sent); each line's secret can be recomputed from HOUSE_MNEMONIC.
