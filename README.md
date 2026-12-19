# Hosts tree – Zabbix frontend module

Adds **Monitoring → Hosts tree** to the Zabbix frontend: hosts are shown in collapsible folders built
from a host tag. A host tagged `tree = Milano/LAN/Server` appears in the folder *Milano › LAN › Server*.
Hosts without the tag are grouped under **Unclassified**.

![Hosts tree](docs/screenshots/severities.png)

## Features

- Folder tree from a host tag, with problem badges per severity on hosts and closed folders, disabled and
  maintenance status, and automatic refresh.
- Search and filters (name, minimum severity, status, maintenance, unacknowledged problems) in a standard Zabbix
  filter panel.
- Reorganize hosts by drag & drop, one by one or several at once, or from the keyboard: the module rewrites
  the host tag through the Zabbix API.
- Folder menu: create, rename, move and delete folders; open Problems or Hosts for a folder.
- Standard Zabbix host menu on every host; only hosts the user can read are shown, and only hosts the user can
  edit can be moved.

Details: [user guide](docs/user-guide.md) · [performance](docs/performance.md) ·
[development](docs/development.md).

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
3. Give your hosts a folder tag (*Data collection → Hosts → host → Tags*), for example `tree` =
   `Milano/LAN/Server`; nested folders are separated by `/`. The tag can also be set by host prototypes or with
   `host.update`, or later by dragging hosts in the tree.
4. Open **Monitoring → Hosts tree**.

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

Who can move hosts and folders: Admin and Super admin users with access to *Data collection → Hosts*, on the hosts
they have write permission for. See the [user guide](docs/user-guide.md) for the full behaviour and limitations.

On large installations, adding `application/json` to nginx `gzip_types` makes the refresh response much smaller
(see [performance](docs/performance.md)).
