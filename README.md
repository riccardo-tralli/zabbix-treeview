# Hosts tree – Zabbix frontend module

Adds **Monitoring → Hosts tree** to the Zabbix frontend: hosts are shown in collapsible folders built
from a host tag. A host tagged `tree = Milano/LAN/Server` appears in the folder *Milano › LAN › Server*.
Hosts without the tag are grouped under **Unclassified**.

![Hosts tree](docs/screenshots/tree.png)

## Features

- Folder tree from a host tag (default `tree`, separator `/`); empty segments and surrounding spaces are ignored
  (`" Milano / LAN//Server "` → `Milano/LAN/Server`). A host with several `tree` tags appears in each folder.
- Real tree layout: square **+ / −** expanders and dashed connector lines show the hierarchy; the hosts of a
  folder are shown as tiles side by side, above its sub-folders.
- Folders sorted naturally (case-insensitive); each folder shows the number of hosts below it.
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

Settings live in the module configuration (`module.config` in the database, defaults in `manifest.json`):

| Key | Default | Description |
|---|---|---|
| `tag` | `tree` | Host tag whose value is the folder path |

Change it through the API (`module.update` as Super admin), for example:

```json
{"jsonrpc": "2.0", "method": "module.update", "id": 1,
 "params": {"moduleid": "<id>", "config": {"tag": "location"}}}
```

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
