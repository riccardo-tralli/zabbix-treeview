# Hosts tree – performance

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

The data set and the measurement script are described in [Development](development.md#benchmark).
