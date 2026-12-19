# Hosts tree – Zabbix frontend module

Adds **Monitoring → Hosts tree** to the Zabbix frontend: hosts are shown in collapsible folders built
from a host tag. A host tagged `tree = Milano/LAN/Server` appears in the folder *Milano › LAN › Server*.
Hosts without the tag are grouped under **Unclassified**.

![Hosts tree](docs/screenshots/severities.png)

## Features

- Folder tree from a host tag (default `tree`, separator `/`); empty segments and surrounding spaces are ignored
  (`" Milano / LAN//Server "` → `Milano/LAN/Server`). A host with several `tree` tags appears in each folder.
- Real tree layout: square **+ / −** expanders and dashed connector lines show the hierarchy; the hosts of a
  folder are shown as tiles side by side, above its sub-folders.
- Folders sorted naturally (case-insensitive); each folder shows the number of hosts below it.
- **Problem badges** on folders and hosts, in the same style as Monitoring → Hosts: one badge split into coloured
  segments with the number of active problems per severity, worst first. A folder's badge sums all hosts below
  it (each host counted once) and is shown only while the folder is closed: when it is open, the problems are
  already visible on its hosts and sub-folders. Hover for severity names; click to open Monitoring → Problems
  filtered by that host, or by the folder's hosts with problems (Ctrl/Cmd-click opens a new tab). The hint also
  says how many problems are acknowledged. Colours and names follow Administration → General → Trigger displaying
  options.
- Disabled hosts are greyed out (dashed tile, their problems are not counted); hosts in maintenance show the
  wrench icon. Problems suppressed by maintenance are not counted unless enabled in the settings.
- **AJAX refresh**: hosts and problems are reloaded periodically with a single request (a fixed number of API
  calls on the server, see *Performance*) without losing the expanded folders. Polling pauses in background tabs and resumes
  when the tab is visible again; failures are reported with a clear message and the "Updated" time turns red.
- **Search and filters** in a standard Zabbix filter panel above the tree (collapsible from its *Filter* tab,
  like Monitoring → Hosts):
  - **Name**: search by host name or folder name (case-insensitive, matches highlighted); a matching folder
    shows all the hosts inside it;
  - **Minimum severity**, **Status** (Any / Enabled / Disabled) and **Maintenance** (Any / In maintenance /
    Not in maintenance);
  - **Unacknowledged only** counts only problems nobody has acknowledged yet (badges, severity filter
    and the Problems links follow it);
  - folders containing results open automatically, counts show `matching/total`, the summary shows
    "N of M hosts"; folders closed while filtering do not change your saved tree; **Reset** or <kbd>Esc</kbd>
    in the search box clears it;
  - filtering runs in the browser on the loaded data (no extra API calls) as you type or click: **Apply** and
    <kbd>Enter</kbd> do not reload the page; the filter and the open/collapsed state of the panel are saved in
    your user profile.

  ![Search](docs/screenshots/filter-search.png)
- **Drag & drop** a host tile onto another folder to move it: the module rewrites the host's folder tag with
  `host.update` (other tags are kept). Dropping on **Unclassified** removes the tag; dragging out of Unclassified
  adds it. Dropping anywhere inside a folder (row or contents) targets that folder.
  - Only for users who may edit the host: Admin/Super admin users with access to *Data collection → Hosts* and
    write permission on the host's groups. Other tiles are simply not draggable, and the server checks again.
  - The request carries the CSRF token and is validated (host IDs, normalized folder paths ≤ 255 characters).
  - Clear messages for every failure: no write permission, host changed by someone else in the meantime (the
    tree is refreshed to the current state), folder tag created by host discovery (cannot be changed), API errors.
  - A host listed in several folders is moved only out of the folder it was dragged from.
  - Automatic refresh is paused while dragging.

  ![Drag and drop](docs/screenshots/drag-and-drop.png)
- **Move several hosts at once**: click tiles to select them (<kbd>Ctrl</kbd>/<kbd>Cmd</kbd>+click also works on
  the host name, <kbd>Shift</kbd>+click selects a range in the same folder, <kbd>Esc</kbd> clears), then drag one
  of them or use **Move to…** in the selection bar. All hosts are updated with one `host.update`; hosts that
  cannot be moved (no permission, changed meanwhile) are skipped and listed in a warning.

  ![Selected hosts](docs/screenshots/multi-select.png)
- **Folder menu** (the ⋯ button that appears on a folder row, or right click): open Problems or Monitoring → Hosts
  for the folder, select its hosts, **New subfolder…**, **Rename…**, **Move to…** and **Delete** (empty folders).
  Folders can also be dragged onto another folder.
  - Renaming or moving a folder rewrites the tag of every host inside it, sub-folders included, in one
    `host.update`. It is all or nothing: if you cannot change every host in the folder, or a tag inside was created
    by host discovery, nothing is changed and the hosts are listed.
  - A folder exists as long as hosts are in it. A new folder starts empty and is kept in your user profile
    (visible only to you) until you move hosts into it; empty folders can be deleted.
  - **New folder** in the page header creates a top-level folder.

  ![Folder menu](docs/screenshots/folder-menu.png)
- **Keyboard**: <kbd>Tab</kbd> to a host name and press <kbd>Space</kbd> to select it (<kbd>Enter</kbd> opens the
  host menu as usual), then **Move to…** opens a dialog where you pick an existing folder (suggestions) or type a
  new path, or choose Unclassified. The folder menu button is reachable with <kbd>Tab</kbd>; the context menu key
  or <kbd>Shift</kbd>+<kbd>F10</kbd> on a folder also opens it.
- Expanded/collapsed folders are saved in the user profile, so the tree reopens the way you left it.
  Until you change anything, top-level folders are expanded.
- **Expand all** / **Collapse all**, kiosk mode.
- Clicking a host opens the standard Zabbix host menu (dashboards, problems, latest data, graphs, scripts,
  configuration links according to your permissions).
- Only hosts you can read are shown; the module uses the Zabbix API with your session, so it follows
  user roles and host group permissions exactly.

![Host menu](docs/screenshots/host-menu.png)

## Compatibility

| Zabbix | Status |
|---|---|
| 8.0.x | Supported (developed and tested on 8.0.0, PHP 8.5, PostgreSQL 16) |
| 7.0 LTS | Supported (the full end-to-end suite passes on 7.0.32) |
| 7.2, 7.4 | Not tested |
| 6.x and older | Not supported (the page uses 7.0+ frontend components and icons) |

## Installation

1. Copy the `module/` directory to the frontend modules directory, naming it `hoststree`:

   ```sh
   cp -r module /usr/share/zabbix/modules/hoststree
   ```

2. In Zabbix go to **Administration → General → Modules**, click **Scan directory** and enable **Hosts tree**.
3. Open **Monitoring → Hosts tree**.

Access follows the user role: the page requires *Monitoring → Hosts* UI access, and the module can be
allowed or denied per role (Users → User roles → Access to modules).

## Configuration

Super admins configure the module with the **gear button** on the Hosts tree page:

![Settings](docs/screenshots/settings.png)

| Setting | Config key | Default | Description |
|---|---|---|---|
| Tag name | `tag` | `tree` | Host tag whose value is the folder path |
| Refresh interval | `refresh_interval` | `0` | Seconds between refreshes (10, 30, 60, 120, 300, 600, 900); `0` uses the refresh setting of each user's profile |
| Count suppressed problems | `show_suppressed` | `0` | Also count problems suppressed by maintenance |

The values are stored in the module configuration in the database (`module.update`), so they can also be set
through the API, for example:

```json
{"jsonrpc": "2.0", "method": "module.update", "id": 1,
 "params": {"moduleid": "<id>", "config": {"tag": "location", "refresh_interval": 60, "show_suppressed": 0}}}
```

### Limitations

- Which hosts are draggable is determined when the page is loaded; a host whose permissions change, or that is
  created later, becomes draggable after a page reload (the server always checks permissions on the move).
- Empty folders are per user (stored in the user profile) until hosts are moved into them.
- The folder menu's Hosts link (and the Problems link of a folder with more than 200 hosts with problems) filters
  Monitoring → Hosts / Problems by the folder tag: one "equals" condition per folder path, or "contains" the folder
  path when the folder has more than 50 sub-folders (which can also match lookalike names). Tag values with extra
  spaces around the separators (`Milano / LAN`) are shown in the tree but not matched by these "equals" filters.

### Performance

A refresh makes three API calls whatever the number of hosts: `host.get` (with tags), `problem.get` and
`trigger.get` on the triggers of the active problems only, to find their hosts (`problem.get` cannot return hosts;
the third call is skipped when there are no problems). The page load adds one `host.get` with `editable: true` for
Admin users, to know which tiles can be moved. Filtering, search and folder statistics run in the browser.

Measured on the development stack (laptop, Docker) with 10 031 hosts, 1 245 folders, 63 850 triggers
(`tests/perf.mjs`, medians):

| | 1 012 problems | 6 904 problems |
|---|---|---|
| Page load until the tree is shown (Super admin) | 140 ms | 284 ms |
| Refresh request (server + transfer), JSON size | 92 ms, 787 KiB | 229 ms, 920 KiB |
| Refresh as an Admin user with partial permissions | 159 ms | – |
| Expand all (10 031 tiles) / collapse all | 139 ms / 13 ms | 210 ms / 17 ms |
| Search | 6 ms | – |
| Rename a folder with 484 hosts / move 200 selected hosts | 83 ms / 41 ms | – |

Selecting the trigger IDs of every host instead (`host.get` with `selectTriggers`) took 1.3 s per refresh on the
same data. The official frontend image compresses only `text/html` and `text/plain`: adding `application/json`
to nginx `gzip_types` shrinks the refresh response to a fraction of its size.

## Development

The repository contains a complete local environment (official Zabbix 8.0 Docker images) with sample data.

```sh
docker compose up -d                 # PostgreSQL + Zabbix server + frontend on http://localhost:8080
python3 scripts/seed.py              # 30 sample hosts, template, maintenance, test users
python3 scripts/enable-module.py     # register and enable the module
scripts/problems.sh demo             # raise sample problems with zabbix_sender
```

| User | Password | Access |
|---|---|---|
| Admin | zabbix | Super admin |
| viewer | ReadOnly#2026 | Read-only on all sample hosts |
| operator | ReadWrite#2026 | Read-write on Milano, Roma, Unclassified; read-only on Torino, Napoli |

Tests:

```sh
tests/run-unit.sh                    # PHP unit tests (php:cli container)
cd tests && npm install && node e2e.mjs [--screenshots]   # API + headless browser + PHP log checks
```

Benchmark on a large installation:

```sh
python3 scripts/perf.py create       # 10 000 hosts in "Perf hosts", 1 000 problems
cd tests && node perf.mjs
python3 scripts/perf.py clean && python3 scripts/seed.py
```

Zabbix 7.0 LTS stack, next to the 8.0 one (frontend on http://localhost:8081):

```sh
docker compose -f docker-compose.70.yml up -d
export ZBX_URL=http://localhost:8081/api_jsonrpc.php
python3 scripts/seed.py && python3 scripts/enable-module.py
cd tests && ZBX_BASE=http://localhost:8081 ZBX_WEB_CONTAINER=zbx70-web ZBX_SERVER_CONTAINER=zbx70-server node e2e.mjs
```

See [CLAUDE.md](CLAUDE.md) for architecture notes and conventions.
