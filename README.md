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
  filtered by that host, or by the folder's hosts with problems (Ctrl/Cmd-click opens a new tab). Colours and names follow Administration → General → Trigger displaying options.
- Disabled hosts are greyed out (dashed tile, their problems are not counted); hosts in maintenance show the
  wrench icon. Problems suppressed by maintenance are not counted unless enabled in the settings.
- **AJAX refresh**: hosts and problems are reloaded periodically with a single request (one `host.get` and one
  `problem.get` on the server) without losing the expanded folders. Polling pauses in background tabs and resumes
  when the tab is visible again; failures are reported with a clear message and the "Updated" time turns red.
- **Search and filters** above the tree:
  - search by host name or folder name (case-insensitive, matches highlighted); a matching folder shows all
    the hosts inside it;
  - minimum severity, status (enabled/disabled) and maintenance filters;
  - folders containing results open automatically, counts show `matching/total`, the summary shows
    "N of M hosts"; folders closed while filtering do not change your saved tree; **Reset** or <kbd>Esc</kbd>
    in the search box clears it;
  - filtering runs in the browser on the loaded data (no extra API calls) and the filter is saved in your
    user profile.

  ![Search](docs/screenshots/filter-search.png)
- **Drag & drop** a host tile onto another folder to move it: the module rewrites the host's folder tag with
  `host.update` (other tags are kept). Dropping on **Unclassified** removes the tag; dragging out of Unclassified
  adds it. Dropping anywhere inside a folder (row or contents) targets that folder.
  - Only for users who may edit the host: Admin/Super admin users with access to *Data collection → Hosts* and
    write permission on the host's groups. Other tiles are simply not draggable, and the server checks again.
  - The request carries the CSRF token and is validated (host ID, normalized folder paths ≤ 255 characters).
  - Clear messages for every failure: no write permission, host changed by someone else in the meantime (the
    tree is refreshed to the current state), folder tag created by host discovery (cannot be changed), API errors.
  - A host listed in several folders is moved only out of the folder it was dragged from.
  - Automatic refresh is paused while dragging.

  ![Drag and drop](docs/screenshots/drag-and-drop.png)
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
| 7.x and older | Not supported (manifest v2 and 8.0 frontend APIs) |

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

- Drop targets are existing folders; to create a new folder, set the tag on a host in the host configuration.
- Which hosts are draggable is determined when the page is loaded; a host whose permissions change, or that is
  created later, becomes draggable after a page reload (the server always checks permissions on the move).
- Moving is mouse-based (HTML5 drag & drop); there is no keyboard alternative yet.

### Performance note

`problem.get` cannot return hosts, so problems are matched to hosts through the trigger IDs returned by
`host.get` (`selectTriggers: ["triggerid"]`). This keeps a refresh at exactly two API calls (the page load adds one `host.get` with `editable: true` for
Admin users, to know which tiles are draggable); on installations
with a very large number of triggers per host the `host.get` result grows accordingly (it stays on the server,
only aggregated counts are sent to the browser).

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

See [CLAUDE.md](CLAUDE.md) for architecture notes and conventions.
