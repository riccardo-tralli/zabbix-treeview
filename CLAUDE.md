# CLAUDE.md

Zabbix 8.0 frontend module **Hosts tree** (`Monitoring → Hosts tree`), also compatible with 7.0 LTS: shows hosts
as a tree built from a host tag (default `tree`, path separator `/`). All UI text, code and commits are in English.

## Status

- [x] Phase 1 – read-only tree (menu, tag tree, Unclassified, profile state, host menu)
- [x] Phase 2 – severity badges, disabled/maintenance, AJAX refresh, settings dialog
- [x] Extra – search and filters (client-side, saved in the profile)
- [x] Phase 3 – drag & drop (host.update of the tag), CSRF, validation, write permission only
- [x] Extra – multi-select move, folder menu (create/rename/move/delete, links), keyboard move, acknowledgement
- [x] Extra – benchmark on 10k hosts (refresh via trigger.get), Zabbix 7.0 LTS compatibility (e2e green on 7.0.32)

## Repository layout

```
module/                 the Zabbix module (mounted as /usr/share/zabbix/modules/hoststree)
  manifest.json         id hoststree, namespace HostsTree, actions, config defaults
  Module.php            menu entry, config getters (tag, refresh interval, show suppressed)
  actions/              HostsTreeView (page), HostsTreeViewRefresh (JSON, GET), HostsTreeStateUpdate (profile),
                        HostsTreeFilterUpdate (profile), HostsTreeEditBase (abstract, write actions):
                        HostsTreeHostMove (hosts[] → target), HostsTreeFolderMove (rename/move folder),
                        HostsTreeFolderCreate/Delete (empty folders in the profile),
                        HostsTreeSettingsEdit/Update (popup, Super admin, module.update via setConfig)
  includes/             TreeBuilder, ProblemAggregator, TagMover (pure, unit-tested), HostsTreeData (API),
                        TreeState (CProfile)
  views/                hoststree.view.php + js/*.js.php (inlined: CHostsTree component, page `view`)
  assets/css/           hoststree.css (added by the view, not by the manifest)
docker-compose.yml      local Zabbix 8.0 stack (postgres + server + web)
scripts/                seed data / problem generator (API + zabbix_sender), perf.py (10k hosts benchmark data)
tests/                  run-unit.sh (PHP, php:cli container), e2e.mjs (Playwright + API + PHP log), perf.mjs
docs/                   user-guide.md, performance.md, development.md; screenshots/ (cropped,
                        `node tests/e2e.mjs --screenshots`)
.ref/zabbix/ui          Zabbix release/8.0 frontend sources, reference only (gitignored)
```

## Environment

| What | Value |
|---|---|
| Frontend | http://localhost:8080 |
| API | http://localhost:8080/api_jsonrpc.php |
| Containers | `zbx-db`, `zbx-server`, `zbx-web` (OrbStack, compose project `zbx-treeview`) |
| Images | `zabbix/zabbix-{server,web-nginx}-pgsql:8.0-alpine-latest` (8.0.0), `postgres:16-alpine` |
| 7.0 LTS stack | `docker-compose.70.yml`: http://localhost:8081, containers `zbx70-db`, `zbx70-server`, `zbx70-web` (7.0.32) |

```sh
docker compose up -d            # start
docker compose stop             # stop (keeps data)
docker compose down -v          # destroy, including the database volume
docker logs -f zbx-web          # nginx + PHP-FPM errors (PHP error_log goes to stderr)
docker exec zbx-server zabbix_sender -z 127.0.0.1 -s <host> -k <key> -o <value>
```

The module folder is mounted read-only; PHP/JS/CSS edits are live, no restart needed.
Never modify Zabbix files outside `module/`.

7.0 stack: `docker compose -f docker-compose.70.yml up -d`; scripts take `ZBX_URL=http://localhost:8081/api_jsonrpc.php`,
the e2e suite also `ZBX_BASE`, `ZBX_WEB_CONTAINER=zbx70-web`, `ZBX_SERVER_CONTAINER=zbx70-server` (see the compose
file header). Run the e2e suite on both stacks before committing UI changes.

Reference sources: `git -C .ref/zabbix pull` (sparse checkout of `ui/` from branch `release/8.0`; it is newer than
the 8.0.0 image: check what the running image really has), `.ref/zabbix70` (branch `release/7.0`).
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

`zabbix_sender` exits with 2 when some values are rejected (items of the disabled host); problems.sh accepts it.
The e2e suite raises/resolves problems itself and resets the module config to `{}` at the end.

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
- `problem.get` has no `selectHosts`; map problem `objectid` (triggerid) → host via `trigger.get` with
  `selectHosts` on the problem triggers only (see Data model).

### 7.0 vs 8.0 differences handled by the module

- Global JS constants differ between versions (7.0 lacks `ZBX_STYLE_LINK_ACTION`, `ZBX_STYLE_GREY`,
  `HOST_STATUS_MONITORED`, ...; 8.0.0 lacks `HOST_MAINTENANCE_STATUS_OFF`): module JS uses CSS class strings and
  `<?= PHP_CONSTANT ?>` instead.
- Hint boxes: 8.0 reads `data-hintbox-html`, 7.0 `data-hintbox-contents` (hover and static): `CHostsTree.#setHint`
  sets both.
- `overlayDialogue(properties, options)` in 8.0, `overlayDialogue(params, trigger_element)` in 7.0: pass
  `element: trigger_element` in the properties too.
- Everything else used (manifest v2, CCsrfTokenHelper, CHtmlPage, menu API, menuPopup, PopUp, API calls and
  fields) is the same.

## Data model

- Folder key = normalized path (`TreeBuilder::normalizePath`); Unclassified key = `/` (cannot collide).
- Payload to JS: `{tree: {name, path, unclassified, folders[], hostids[]}, hosts: {hostid: {hostid, name, status,
  maintenance_status, maintenance_type, problems: [6 counts], unacknowledged: [6 counts], severity: -1..5}}}`.
  Folder aggregation (distinct hosts, counts, worst severity) is done in JS (`CHostsTree.#getFolderStats`);
  disabled hosts never count. The JS recomputes severity from `problems` or `unacknowledged` (`#hostProblems`).
- Refresh = `HostsTreeData::get()`: `host.get` (selectTags) + `problem.get` (`suppressed: false` unless configured)
  + `trigger.get` (problem triggerids, selectHosts) when there are problems. Counting = Monitoring → Hosts
  (`CControllerHost`): `problem.get symptom: false`, `trigger.get monitored + skipDependent` (applied to the problem
  triggers: skipDependent checks each trigger's own dependencies). A dependent trigger only has an open problem if it
  fired before its dependency (the server does not raise it afterwards). Do not go back to `host.get
  selectTriggers`: 1.3 s vs 0.1 s with 10k hosts / 60k triggers (`tests/perf.mjs`).
- Payload omits defaults (`maintenance_*` when 0, `problems` without problems, `unacknowledged` when equal to
  `problems`); `CHostsTree.setData()` fills them in. JS constants: use `<?= PHP_CONST ?>` when a JS define may be
  missing in 8.0.0 (e.g. `HOST_MAINTENANCE_STATUS_OFF` is not defined there).
- Module config: DB `module.config` **replaces** manifest `config` entirely (empty `{}` after module.create),
  so every getter in Module.php must keep its own default.
- Profile: `web.hoststree.expanded` (array of paths, PROFILE_TYPE_STR) + `web.hoststree.expanded.saved`
  (int flag; absent → top-level folders expanded by default), `web.hoststree.filter.*` (see Filters),
  `web.hoststree.folders` (empty folders created by the user; removed when hosts are moved in, see
  `TreeState::removeAncestorPaths`). Only leaf paths are stored: "New folder" accepts a path (`a/b/c`) and the
  parents exist as its ancestors; deleting a leaf stores its parent if nothing else keeps it
  (`TreeState::keepParentPath`). `TreeBuilder::build($hosts, $tag, $extra_paths)` adds them to the tree.

## Filters

- Client-side only (`CHostsTree.setFilter` → `#filterFolder` prunes a copy of the tree); refresh stays 2 API calls.
- Search matches host names and folder labels; a folder match includes its whole subtree (still subject to the
  severity/status/maintenance filters). Severity filter = monitored hosts with worst severity ≥ value.
- While filtering: all folders open, user closes go to `#filter_collapsed` (reset on filter change), no
  `hoststree:toggle` → saved expanded state untouched. Badges/counts are computed on the filtered tree;
  counts show `filtered/total` using `#total_counts` from the full tree.
- Markup: Zabbix `CFilter` (id `hoststree-filter`, one tab, `hideFilterButtons()`, own Apply/Reset footer) with two
  `CFormGrid` columns: Name (text), Minimum severity (CSelect) | Status, Maintenance (`CRadioButtonList` modern =
  horizontal selector), Unacknowledged only (CCheckBox). The `zbx_filter` form submit is prevented: Apply/Enter
  filter client-side; Reset is always enabled, like Zabbix filters.
- Profile: `web.hoststree.filter.{search,severity,status,maintenance,acknowledgement,active}`; default values are
  deleted. `active` = filter tab open (default 1), saved on jQuery UI `tabsactivate`: `CFilter::setProfile()` cannot
  be used because `profile.update` whitelists its idx values.
- `acknowledgement` (0 all, 1 unacknowledged only) changes counts only: it is not part of `isFiltering()` (no
  auto-expand).
- `hoststree:render` event carries `{shown, total, filtering, modified}` for the summary ("N of M hosts" in the
  toolbar).

## Drag & drop

- Client: tiles of editable hosts get `draggable=true` (`editable` from HostsTreeView: `{enabled, all, hostids}`;
  Super admin → all; Admin with UI_CONFIGURATION_HOSTS → `host.get editable`; others → none). Drop target =
  `e.target.closest('.hoststree-folder')` (`#getDropFolder`). `hoststree:move` {hosts: [{hostid, source}], target}
  → page POSTs `hoststree.host.move` (`hosts[i][hostid|source]`, target, `_csrf_token`), then refreshes. Refresh is
  paused between `hoststree:dragstart` and `hoststree:dragend` (re-render would detach the dragged node).
- Selection: `#selection` keyed by `"<path>\n<hostid>"` (a host can be in several folders); pruned in `setData`.
  Tile click / Ctrl-click (stops the host menu via stopPropagation before the document handler) / Shift range /
  Space on the name. Dragging a selected tile drags the whole selection (custom drag image "N hosts").
- Folder drag: rows of folders whose hosts are all editable (`canEditFolder`) are draggable (not while filtering);
  not onto itself, its sub-folders, its parent or Unclassified → `hoststree:foldermove` {source, target}.
- Folder menu: Zabbix `jQuery(el).menuPopup(sections, new jQuery.Event(e), {position})` with clickCallbacks →
  `hoststree:folderaction`; dialogs are client-side `overlayDialogue` (`view.#openDialog`, submit rejects with
  `{title, messages}` to keep the dialog open with the error).
- Server: `HostsTreeEditBase::checkPermissions` = user type ≥ Admin + UI_CONFIGURATION_HOSTS (else "Access
  denied"). HostMove: per-host `host.get editable`, `TagMover::move()` (manual tags only; automatic source tag →
  refuse), skipped hosts reported with `success.warning`. FolderMove: `getFolderHosts()` (tag LIKE first segment,
  exact match in PHP), all hosts must be editable, `TagMover::moveFolder()`, one `host.update` with all hosts.
- Tests: Playwright `dragTo` cannot scroll during a drag, so `showOnly()` opens only the folders involved; the suite
  runs `scripts/seed.py` before and after to reset tags. Wait ~150 ms after opening a Zabbix menu before closing
  it: menuPopup binds its document handlers in a setTimeout, an earlier Escape leaves a stale handler that closes
  the next menu.
- Tests: Playwright `dragTo` cannot scroll during a drag, so `showOnly()` opens only the folders involved; the suite
  runs `scripts/seed.py` before and after to reset tags.

## UI notes

- Severity is shown **only by badges** (user decision: coloured folders/tiles were too noisy). Badge = Zabbix
  `.problem-icon-link` wrapper + `.problem-icon-list-item.status-*-bg` segments: joined, white text, outer radius.
  Do not restyle them (no colour/border/gap overrides) so they match Monitoring → Hosts.
  Folder badges only on **closed** folders (user decision); tests read folder badges level by level
  (`closedFolderStats`). `data-severity`
  on folders/tiles keeps the worst severity for tests and future use.
- Hints: `data-hintbox`, `data-hintbox-static`, `data-hintbox-html|contents`; `hintBox.deleteAll()` on re-render.
  The global hintbox handler returns false on click of any `[data-hintbox=1]`, so a link with a hint does not
  navigate: badges (hover hint, user decision) are followed in `CHostsTree.#onClick` (Ctrl/Cmd/Shift → new tab).
  Badge links: `problem.view` with `hostids[]` (host, or folder hosts with problems) + `show_suppressed` if configured.
- Settings dialog: `PopUp('hoststree.settings.edit', {}, {dialogueid: 'hoststree-settings'})`; the overlay turns
  Enter into a click on the `isSubmit` button, so do not add a form submit listener.
- Markup: nested `ul.hoststree-list > li.hoststree-node` (`.hoststree-folder` with `.hoststree-row`, or
  `.hoststree-hosts` holding `.hoststree-tiles > .hoststree-host` tiles). Hosts of a folder come first,
  then sub-folders. Connector lines are `::before`/`::after` on nested nodes, joined at `--hoststree-joint`.
- Theme `button` rules set `min-width: 24px`; module buttons need selectors scoped under `.hoststree`.
- CSS URL is cache-busted with the file mtime (`?v=`).

## Conventions

- Commits: small, atomic, English, prefix `feat|fix|ui|core|docs|test|chore|refactor: short description`,
  details in the body. No references to AI tools. No push.
- PHP: `declare(strict_types = 0)` like Zabbix core, tabs, Zabbix coding style; JS: ES2020 classes, tabs.
- README.md holds only the overview, compatibility, installation and configuration; feature details go to
  docs/user-guide.md, benchmark results to docs/performance.md, the dev environment and tests to
  docs/development.md. Keep them and this file updated each phase.
- Screenshots: `shot(page, name, targets, options)` in e2e.mjs crops to the given elements (content narrowed to
  `width` while capturing); no full-page screenshots.
