# CLAUDE.md

Zabbix 8.0 frontend module **Hosts tree** (`Monitoring → Hosts tree`): shows hosts as a tree built from
a host tag (default `tree`, path separator `/`). All UI text, code and commits are in English.

## Status

- [x] Phase 1 – read-only tree (menu, tag tree, Unclassified, profile state, host menu)
- [ ] Phase 2 – severity colours, badges, AJAX refresh
- [ ] Phase 3 – drag & drop (host.update of the tag)

## Repository layout

```
module/                 the Zabbix module (mounted as /usr/share/zabbix/modules/hoststree)
  manifest.json         id hoststree, namespace HostsTree, actions, config defaults (tag)
  Module.php            menu entry, getTreeTag()
  actions/              controllers: HostsTreeView (page), HostsTreeStateUpdate (profile, JSON)
  includes/             TreeBuilder (pure, unit-tested), HostsTreeData (API), TreeState (CProfile)
  views/                hoststree.view.php + js/*.js.php (inlined: CHostsTree component, page `view`)
  assets/css/           hoststree.css (added by the view, not by the manifest)
docker-compose.yml      local Zabbix 8.0 stack (postgres + server + web)
scripts/                seed data / problem generator (API + zabbix_sender)
tests/                  run-unit.sh (PHP, php:cli container), e2e.mjs (Playwright + API + PHP log)
docs/screenshots/       README screenshots (`node tests/e2e.mjs --screenshots`)
.ref/zabbix/ui          Zabbix release/8.0 frontend sources, reference only (gitignored)
```

## Environment

| What | Value |
|---|---|
| Frontend | http://localhost:8080 |
| API | http://localhost:8080/api_jsonrpc.php |
| Containers | `zbx-db`, `zbx-server`, `zbx-web` (OrbStack, compose project `zbx-treeview`) |
| Images | `zabbix/zabbix-{server,web-nginx}-pgsql:8.0-alpine-latest` (8.0.0), `postgres:16-alpine` |

```sh
docker compose up -d            # start
docker compose stop             # stop (keeps data)
docker compose down -v          # destroy, including the database volume
docker logs -f zbx-web          # nginx + PHP-FPM errors (PHP error_log goes to stderr)
docker exec zbx-server zabbix_sender -z 127.0.0.1 -s <host> -k <key> -o <value>
```

The module folder is mounted read-only; PHP/JS/CSS edits are live, no restart needed.
Never modify Zabbix files outside `module/`.

Reference sources: `git -C .ref/zabbix pull` (sparse checkout of `ui/` from branch `release/8.0`).
If `.ref/` is missing: `git clone --depth 1 --filter=blob:none --sparse --branch release/8.0
https://git.zabbix.com/scm/zbx/zabbix.git .ref/zabbix && git -C .ref/zabbix sparse-checkout set ui`.

## Test credentials

| User | Password | Role |
|---|---|---|
| Admin | zabbix | Super admin (default) |
| viewer | ReadOnly#2026 | role "Treeview viewer role" (User type + API), read on Sites/* |
| operator | ReadWrite#2026 | role "Treeview operator role" (Admin type + API), RW Milano/Roma/Unclassified, R Torino/Napoli |

Default 8.0 "User role"/"Admin role" have API access disabled, hence the dedicated roles.

## Setup from scratch / verification

```sh
docker compose up -d && python3 scripts/seed.py && python3 scripts/enable-module.py
scripts/problems.sh demo | clear | raise <host> <sev> | resolve <host> <sev|all>
tests/run-unit.sh
cd tests && npm install && node e2e.mjs            # must end with "0 failed"
```

`seed.py` is idempotent and resets the hosts' tree tags (useful after drag & drop tests).

## Zabbix 8.0 frontend facts used by the module

- Module = `manifest.json` (`manifest_version` 2) + optional `Module.php`; namespace becomes
  `Modules\<Namespace>`; action classes live in `Modules\<Namespace>\Actions\...` (`actions/` dir),
  views in `views/`, JS views in `views/js/*.js.php` (inlined via `$this->includeJsFile()`).
- Manifest `assets` are loaded on **every** page; page-specific CSS/JS go through the view instead.
- Menu: `Module::init()` → `APP::Component()->get('menu.main')->find(_('Monitoring'))->getSubMenu()->insertAfter(_('Hosts'), …)`; guard with `CWebUser::isLoggedIn()` and `APP::Component()->has('menu.main')` (modules are initialised for logged-out requests too).
- CSRF for module controllers is checked against the **full action name**:
  `CCsrfTokenHelper::get('<action.name>')`, sent as `_csrf_token` in POST. GET/read actions call
  `disableCsrfValidation()`.
- `CProfile::update()/updateArray()` persist automatically at shutdown (`idx` ≤ 96 chars, string value ≤ 255).
- Host context menu: any element with `data-menu-popup='{"type":"host","data":{"hostid":"…"}}'`
  (handled globally in `js/init.js`).
- Severity colours: CSS variables `--severity-color-{na,info,warning,average,high,disaster}-bg`
  (respect Administration → General custom colours).
- `problem.get` has no `selectHosts`; map problem `objectid` (triggerid) → host via
  `host.get` with `selectTriggers: ['triggerid']`.

## Data model

- Folder key = normalized path (`TreeBuilder::normalizePath`); Unclassified key = `/` (cannot collide).
- Payload to JS: `{tree: {name, path, unclassified, folders[], hostids[]}, hosts: {hostid: {...}}}`.
- Profile: `web.hoststree.expanded` (array of paths, PROFILE_TYPE_STR) + `web.hoststree.expanded.saved`
  (int flag; absent → top-level folders expanded by default).

## UI notes

- Markup: nested `ul.hoststree-list > li.hoststree-node` (`.hoststree-folder` with `.hoststree-row`, or
  `.hoststree-hosts` holding `.hoststree-tiles > .hoststree-host` tiles). Hosts of a folder come first,
  then sub-folders. Connector lines are `::before`/`::after` on nested nodes, joined at `--hoststree-joint`.
- Theme `button` rules set `min-width: 24px`; module buttons need selectors scoped under `.hoststree`.
- CSS URL is cache-busted with the file mtime (`?v=`).

## Conventions

- Commits: small, atomic, English, prefix `feat|fix|ui|core|docs|test|chore|refactor: short description`,
  details in the body. No references to AI tools. No push.
- PHP: `declare(strict_types = 0)` like Zabbix core, tabs, Zabbix coding style; JS: ES2020 classes, tabs.
- Keep README.md (install, config, compatibility, screenshots) and this file updated each phase.
