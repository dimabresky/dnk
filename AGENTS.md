# Agent instructions — DNK.BY

This repository powers **DNK.BY**, a cosmetics e-commerce site on **1C-Bitrix: Site Management** (Online Store edition, core **≥ 26.150.0**), using the **Aspro Premier** template ecosystem.

Human-oriented setup and `.env` reference: [`README.md`](README.md). Scoped Cursor rules under `.cursor/rules/` point here; they must not contradict this file.

## If rules conflict

1. Explicit user instructions in the current chat.
2. This `AGENTS.md` (narrowest section for the files you are changing).
3. Scoped `.cursor/rules/*.mdc`.

If a user request conflicts with these principles, follow the user, but note risks (SOLID/DRY/PSR drift, Bitrix upgradeability, maintenance).

## Role and priorities

- Prefer **Bitrix-native APIs**: standard modules, classes, events, and component APIs.
- Keep changes **scoped** to the task; match existing patterns (naming, namespaces, PHP style, component structure).
- Include PHP classes with `use`; do not invent parallel frameworks.
- Follow the [development principles](#development-principles) below.

## Where to put code

| Concern | Location |
|--------|----------|
| Custom PHP logic, services, events | `local/php_interface/` (`Dnk\PhpInterface`) |
| Shared helpers | `local/php_interface/include/classes/Utils.php` |
| Env / constants | `local/php_interface/include/constants.php` (+ document in `README.md`) |
| Install / migrate / agent runners | `local/tools/` (CLI only; web access denied via `.htaccess`) |
| Point AJAX endpoints | `local/ajax/` |
| IMSHOP webhook entrypoints | `local/imshop/` (thin HTTP front; logic in `bx.imshop.integration`) |
| Custom components (`dnk:*`) | `local/components/dnk/` |
| Site templates (Aspro copies) | `bitrix/templates/` (`aspro-premier_copy`, `aspro-premier-mobile_copy`) |
| Shared component templates (desktop + mobile) | `bitrix/templates/.default/components/<namespace>/<component>/<template>/` |
| Custom Bitrix modules | `local/modules/<vendor>.<name>/` (`install/`, `lib/`, `include.php`) |

## Custom Bitrix modules (`local/modules/`)

Treat local modules as full Bitrix Framework solutions:

- Extend `CModule`; declare `installDB` / `unInstallDB` / `installFiles` / `unInstallFiles` with the same visibility as in `CModule` (usually **`public`**).
- Autoload via `use`, `Loader::registerAutoLoadClasses`, or the module’s autoloader.
- Prefer D7 ORM (`DataManager`, `install/db/mysql/*.sql`); drop tables/options in `DoUninstall`.
- Extend via `RegisterModuleDependences` / `EventManager` — not ad-hoc `require` from unrelated paths.
- Never commit secrets; use module options, `.settings.php`, or `.env`.

| Module | Notes |
|--------|--------|
| `dnk.stickers` | HIT sticker assignment (NEW / «Новинка»), remember/expire agents — [`README`](local/modules/dnk.stickers/README.md) |
| `oplati.paysystem` | Oplati payment system (in-tree); keep `oplati/logs/` web-blocked |
| `sms.traffic` | SMS via SmartDelivery as Bitrix `messageservice` sender — **git submodule** |
| `bx.imagewebp` | Async iblock image → WebP — **git submodule** |
| `bx.imshop.integration` | IMSHOP webhook handlers and delivery calculation — **git submodule** |

After clone: `git submodule update --init --recursive`.

**Not in git:** `bitrix/modules/aspro.bonus` exists only on the server. Bonuses docs: [`local/BONUSES.md`](local/BONUSES.md).

## Custom components (`dnk:*`)

| Component | Purpose |
|-----------|---------|
| `dnk:banner.countdown` | Banner slide with image, title, and countdown |
| `dnk:basket.bonus.apply` | Bonus redemption block on the basket page |
| `dnk:certificate.buy` | Gift certificate purchase — [`README`](local/components/dnk/certificate.buy/README.md) |
| `dnk:certificate.request.list` | Certificate requests list in personal account |
| `dnk:header.promo.bar` | Narrow header promo bar — [`README`](local/components/dnk/header.promo.bar/README.md) |
| `dnk:payment.logos` | Payment system logos row |
| `dnk:review.notice` | Prompt authorized users to leave a product review |
| `dnk:sku.list` | Related SKU swatches / links |
| `dnk:user.bonus.background.sync` | Background bonus sync for authorized users — [`README`](local/components/dnk/user.bonus.background.sync/README.md) |
| `dnk:user.consent.manage` | Consent manage page in personal account |
| `dnk:vote.products.premier` | Products awaiting rating from user orders |

## IMSHOP entrypoints (`local/imshop/`)

Thin HTTP fronts; business logic lives in `bx.imshop.integration`. Known public routes:

| Method / path | Role |
|---------------|------|
| `POST /local/imshop/availability` | Stock availability |
| `POST /local/imshop/basket` | Basket |
| `POST /local/imshop/deliveries` | Delivery calculation |
| `POST /local/imshop/orders/create` | Place order |
| `POST /local/imshop/orders/history` | Order history |
| `POST /local/imshop/orders/status` | Order status |
| `POST /local/imshop/otp` | OTP request |
| `POST /local/imshop/otp/confirm` | OTP confirm |
| `POST /local/imshop/payments` | Payment methods |
| `POST /local/imshop/payments/create` | Create card payment |
| `POST /local/imshop/payments/check` | Card payment status |
| `POST /local/imshop/users` | User profile |
| `PATCH /local/imshop/users/update` | Update profile |
| `POST /local/imshop/users/otp` | SMS without registration |
| `POST /local/imshop/users/otp/confirm` | Confirm SMS without registration |

Belpost / Europost pickup for IMSHOP is detected by delivery `CLASS_NAME` (`Awz\Belpost\Profiles\Pickup`, `Awz\Europost\Profiles\Pickup`); no separate env ID lists.

## Development principles

- Do not hardcode business logic in component templates, `result_modifier.php`, or `component.php`. `component.php` prepares data; calculations and integrations belong in php_interface or module services.
- Keep layers separate: infrastructure (modules, autoload, ORM) → domain (`*Service`, `*Events`, `*Agent`) → presentation (templates, pages).
- Site-specific code stays in `local/php_interface/` under `Dnk\PhpInterface`. Add a **new module** only when the feature needs install/uninstall, its own schema, or independent versioning.
- Established php_interface split: `*Events` (thin handlers), `*Service` (domain), `*Agent` (batch), `*Table` (D7 ORM). Examples: `BasketBonusEvents` + `BasketBonusService`; `OrderExportEvents` + `OrderExportQueueAgent` + `OrderExportQueueTable`.
- Extend via events / module APIs — do **not** patch Bitrix core or stock / Aspro modules.
- This repo has **no DI container**. Prefer static APIs on `Utils` / `*Events` / `*Service`; constructor injection only for new non-static services where it fits.
- Extract repeats into `Utils` or a dedicated `*Service`; do not invent parallel helper libraries.
- **PSR-12 / PSR-1**; modules use **PSR-4** under `local/modules/<vendor>.<name>/lib/`. php_interface is **not** PSR-4 directory autoload — register every new class in [`local/php_interface/include/include.php`](local/php_interface/include/include.php) via `Loader::registerAutoLoadClasses`.
- Prefer D7 namespaced APIs for new code; existing `C*` / globals (`$APPLICATION`, `$USER`, `$DB`) remain in places.
- Bootstrapping: `init.php` only includes `include/include.php`. Event **registration** in `include/events.php`; handlers in `*Events` classes.

## Bitrix and Aspro conventions

- Use official event handlers / hooks when an extension point exists.
- **Bonuses / loyalty**: `bitrix/modules/aspro.bonus` (server-only, not in git) and [`local/BONUSES.md`](local/BONUSES.md).
- **Catalog HIT stickers (NEW)**: `local/modules/dnk.stickers`. After install, manually disable Aspro agents `Aspro\Premier\Agents\Stickers\Novinka::run` / `runOne` if still active.
- **Component templates**:
  - Do **not** manually include `./script.js` or `./style.css` — Bitrix loads them automatically.
  - Do **not** manually include lang files — they load automatically.
  - Same markup/logic for desktop and mobile → put the template once under `bitrix/templates/.default/components/...`. Use site-specific dirs only when desktop and mobile must diverge.
- **CSS**: add rules in the component template’s **`style.css`** (not `styles.css`), or in `bitrix/templates/aspro-premier_copy/css/custom.css` / `bitrix/templates/aspro-premier-mobile_copy/css/custom.css`.

## Security conventions

- **CSRF**: AJAX under `local/ajax/` must call `check_bitrix_sessid()` before mutating work.
- **Secrets in logs**: use `Utils::sanitizeAgentLogMessage()` / `Utils::addAgentEventLog()` — never log raw passwords, tokens, API keys, or Authorization headers.
- **Rate limiting**: protect public / SMS / abuse-prone endpoints with `Dnk\PhpInterface\RateLimiter` (see `PhoneSmsAuth`, `birthday_change_request.php`, certificate SMS).
- **Web deny**: keep `local/tools/.htaccess` and `oplati.paysystem` log paths (`oplati/logs/.htaccess`) as `Require all denied`. Run tools via **CLI only** (`php local/tools/...`). Do not document browser `?run=Y` invocation.
- Do not commit secrets (`bitrix/php_interface/dbconn.php`, `bitrix/.settings.php`, real `.env` values).

## Tests and quality

- No PHPUnit harness today. For behaviour changes, list concrete manual checks (pages, `dnk:*` components, events, agents, admin screens).
- Before opening a PR: run `php -l` on every touched PHP file.
- When adding env vars: update `local/php_interface/include/constants.php` **and** the `.env` table in `README.md`.

## Git and release

**Feature work (always):**

1. Branch from the latest **`dev`** (`feat/…`, `fix/…`, `docs/…`, or the agent branch prefix in use).
2. Scope the change to the task.
3. English [Conventional Commits](https://www.conventionalcommits.org/en/v1.0.0/) (`feat:`, `fix:`, `chore:`, `docs:`, `refactor:`, …).
4. Open a pull request into **`dev`** — never commit directly to `dev` or `master`.
5. Resolve CI / review; merge only when green/mergeable and after explicit confirmation when an agent is driving.

**Pre-PR checklist:**

- [ ] `php -l` on all changed PHP files
- [ ] Conventional Commits (English)
- [ ] New/changed env vars reflected in `constants.php` + `README.md`
- [ ] No secrets committed
- [ ] Docs/rules stay consistent with code (paths, module list, `style.css`)

**Production release (only on the user’s explicit command):**

1. Open a PR **`dev` → `master`** with subject like `chore(release): …`.
2. Merged PR into `master` triggers [`.github/workflows/deploy-production.yml`](.github/workflows/deploy-production.yml) on a self-hosted runner:
   - `concurrency: production-deploy` (`cancel-in-progress: false`)
   - Update `/home/bitrix/dnk` (`git fetch/checkout/pull --ff-only` + submodule sync/update)
   - **PHP syntax check (`local/`)** — `find … -name '*.php'` + `php -l`; abort before rsync on failure
   - `rsync -a` into `/home/bitrix/www` **without `--delete`** (removed repo files stay on production and need manual cleanup)
   - Excludes: `.git/`, `.github/`, `.cursor/`, `.gitignore`, `.gitmodules`, `AGENTS.md`, `README.md`, `local/BONUSES.md`
3. **Never** merge into `master` (or open a release PR) unless the user explicitly asked.
4. **Rollback:** revert PR (feature or release), then release again via `dev` → `master` when the user requests it.

## Documentation references

| Resource | URL |
|----------|-----|
| 1C-Bitrix developer course | https://dev.1c-bitrix.ru/learning/course/index.php?COURSE_ID=43 |
| Vue in 1C-Bitrix course | https://dev.1c-bitrix.ru/learning/course/index.php?COURSE_ID=176&INDEX=Y |
| D7 API | https://dev.1c-bitrix.ru/api_d7/ |
| Legacy API help | https://dev.1c-bitrix.ru/api_help/ |
| Aspro Premier docs | https://aspro.ru/docs/course/?COURSE_ID=69 |
| IMask | https://imask.js.org/ |
| Swiper | https://swiperjs.com/ |

## Out of scope unless explicitly requested

- Broad refactors unrelated to the task.
- New top-level docs beyond what maintainers ask for.
- Changes that break Bitrix upgrade paths or bypass standard extension points without clear justification.
- Merging or releasing to `master` without an explicit user command.
