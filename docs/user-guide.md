# Hosts tree – user guide

How the **Monitoring → Hosts tree** page works. For installation and configuration see the [README](../README.md).

## Tree

- Folders come from a host tag (default `tree`, separator `/`); empty segments and surrounding spaces are ignored
  (`" Milano / LAN//Server "` → `Milano/LAN/Server`). A host with several `tree` tags appears in each folder.
  Hosts without the tag are grouped under **Unclassified**.
- Square **+ / −** expanders and dashed connector lines show the hierarchy; the hosts of a folder are shown as
  tiles side by side, above its sub-folders.
- Folders are sorted naturally (case-insensitive); each folder shows the number of hosts below it.
- Expanded and collapsed folders are saved in your user profile, so the tree reopens the way you left it. Until you
  change anything, top-level folders are expanded. **Expand all** / **Collapse all** and kiosk mode are in the page
  header.
- Only hosts you can read are shown: the module uses the Zabbix API with your session, so it follows user roles and
  host group permissions exactly.

## Problems and status

![Problem badges](screenshots/severities.png)

- **Problem badges** on hosts and folders, in the same style as Monitoring → Hosts: one badge split into coloured
  segments with the number of active problems per severity, worst first. Colours and names follow
  *Administration → General → Trigger displaying options*.
- Problems are counted like Monitoring → Hosts does: symptom problems, problems of triggers that depend on another
  trigger in problem state and problems of disabled triggers or items are left out (Monitoring → Problems still
  lists them).
- A folder's badge sums all hosts below it (each host counted once) and is shown only while the folder is closed:
  when it is open, the problems are already visible on its hosts and sub-folders.
- Hover a badge for the severity names and how many problems are acknowledged; click it to open
  Monitoring → Problems for that host, or for the folder's hosts with problems (<kbd>Ctrl</kbd>/<kbd>Cmd</kbd>+click
  opens a new tab).
- Disabled hosts are greyed out (dashed tile) and their problems are not counted; hosts in maintenance show the
  wrench icon (hover for the maintenance type). Problems suppressed by maintenance are not counted unless enabled in
  the settings.
- Clicking a host name opens the standard Zabbix host menu (dashboards, problems, latest data, graphs, scripts,
  configuration links according to your permissions).

  ![Host menu](screenshots/host-menu.png)

## Refresh

Hosts and problems are reloaded periodically with a single request, without losing the expanded folders or the
selection (the server makes a fixed number of API calls, see [performance](performance.md)). Polling pauses in
background tabs and resumes when the tab is visible again. Failures are reported with a message and the "Updated"
time turns red until the next successful refresh.

## Search and filters

![Search and filters](screenshots/filter-search.png)

The filter panel above the tree works like the other Zabbix list filters and can be collapsed from its *Filter*
tab:

- **Name** searches host names and folder names (case-insensitive, matches highlighted); a matching folder shows
  all the hosts inside it.
- **Minimum severity** shows monitored hosts whose worst problem is at least that severity.
- **Status** (Any / Enabled / Disabled) and **Maintenance** (Any / In maintenance / Not in maintenance).
- **Unacknowledged only** counts only problems nobody has acknowledged yet: badges, the severity filter and the
  Problems links follow it.

Folders containing results open automatically, counts show `matching/total` and the summary shows "N of M hosts".
Folders you close while filtering do not change your saved tree. **Reset**, or <kbd>Esc</kbd> in the search box,
clears the filter.

Filtering runs in the browser on the loaded data as you type or click (no extra API calls): **Apply** and
<kbd>Enter</kbd> do not reload the page. The filter and the open/collapsed state of the panel are saved in your user
profile.

## Moving hosts

Moving a host rewrites its folder tag with `host.update`; its other tags are kept. Moving to **Unclassified**
removes the tag, moving out of Unclassified adds it.

- **Drag & drop** a host tile onto a folder: dropping anywhere inside a folder (its row or its contents) targets
  that folder. Automatic refresh is paused while dragging.

  ![Drag and drop](screenshots/drag-and-drop.png)

- **Several hosts at once**: click tiles to select them (<kbd>Ctrl</kbd>/<kbd>Cmd</kbd>+click also works on the
  host name, <kbd>Shift</kbd>+click selects a range in the same folder, <kbd>Esc</kbd> clears), then drag one of
  them or use **Move to…** in the selection bar. All hosts are updated with one `host.update`; hosts that cannot be
  moved (no permission, changed in the meantime) are skipped and listed in a warning.

  ![Selected hosts](screenshots/multi-select.png)

- **Keyboard**: <kbd>Tab</kbd> to a host name and press <kbd>Space</kbd> to select it (<kbd>Enter</kbd> opens the
  host menu as usual), then **Move to…** opens a dialog where you pick an existing folder (with suggestions), type a
  new path, or choose Unclassified.

Rules:

- Only users who may edit the host can move it: Admin and Super admin users with access to
  *Data collection → Hosts* and write permission on the host's groups. Other tiles are not draggable, and the
  server checks again.
- A host listed in several folders is moved only out of the folder it was dragged from.
- Every failure is reported: no write permission, host changed by someone else in the meantime (the tree is
  refreshed to the current state), folder tag created by host discovery (cannot be changed), API errors.

## Folders

![Folder menu](screenshots/folder-menu.png)

The folder menu opens with the ⋯ button on a folder row, a right click, or the context menu key /
<kbd>Shift</kbd>+<kbd>F10</kbd> on a focused folder. It offers:

- **Problems** and **Hosts**: Monitoring → Problems / Hosts filtered by the folder;
- **Select hosts**: selects the hosts of the folder, to move them together;
- **New subfolder…**, **Rename…**, **Move to…** and **Delete** (empty folders only).

**New folder** in the page header creates a top-level folder. Folders can also be dragged onto another folder.
The name of a new folder or subfolder can be a path, such as `Genova/LAN/Server`: every missing level is created
and the new folder is shown open.

- Renaming or moving a folder rewrites the tag of every host inside it, sub-folders included, in one
  `host.update`. It is all or nothing: if you cannot change every host in the folder, or a tag inside was created
  by host discovery, nothing is changed and the hosts are listed.
- A folder exists as long as hosts are in it. A new folder starts empty and is kept in your user profile (visible
  only to you) until you move hosts into it.
- Deleting an empty folder removes that level only: its parent stays, even when it is empty too.

## Limitations

- Which hosts are draggable is determined when the page is loaded; a host whose permissions change, or that is
  created later, becomes draggable after a page reload (the server always checks permissions on the move).
- Empty folders are per user (stored in the user profile) until hosts are moved into them.
- The folder menu's Hosts link (and the Problems link of a folder with more than 200 hosts with problems) filters
  Monitoring → Hosts / Problems by the folder tag: one "equals" condition per folder path, or "contains" the folder
  path when the folder has more than 50 sub-folders (which can also match lookalike names). Tag values with extra
  spaces around the separators (`Milano / LAN`) are shown in the tree but not matched by these "equals" filters.
