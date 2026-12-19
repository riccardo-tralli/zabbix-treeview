# Hosts tree – development

## Local environment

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

## Tests

```sh
tests/run-unit.sh                    # PHP unit tests (php:cli container)
cd tests && npm install && node e2e.mjs [--screenshots]   # API + headless browser + PHP log checks
```

The end-to-end suite resets the sample hosts' tags with `scripts/seed.py` before and after running, and must end
with "0 failed". `--screenshots` also writes the documentation images to `docs/screenshots/`, cropped to the part
of the page they show.

## Benchmark

Large installation data set and measurements ([results](performance.md)):

```sh
python3 scripts/perf.py create       # 10 000 hosts in "Perf hosts", 1 000 problems
cd tests && node perf.mjs
python3 scripts/perf.py clean && python3 scripts/seed.py
```

## Zabbix 7.0 LTS stack

Next to the 8.0 one (frontend on http://localhost:8081):

```sh
docker compose -f docker-compose.70.yml up -d
export ZBX_URL=http://localhost:8081/api_jsonrpc.php
python3 scripts/seed.py && python3 scripts/enable-module.py
cd tests && ZBX_BASE=http://localhost:8081 ZBX_WEB_CONTAINER=zbx70-web ZBX_SERVER_CONTAINER=zbx70-server node e2e.mjs
```

See [CLAUDE.md](../CLAUDE.md) for architecture notes and conventions.
