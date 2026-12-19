#!/usr/bin/env python3
"""Large installation data set for benchmarking the Hosts tree module (tests/perf.mjs).

create: N hosts in host group "Perf hosts", tag tree = Site-XX/Area-YY/<role> (20 sites x 10 areas x 5 roles =
        1000 folders), 3% without the tag, 1% disabled, all linked to the "Treeview trapper" template (6 triggers
        each); problems on P random hosts (zabbix_sender); RW access for the "Treeview operators" user group.
clean:  delete the hosts and the group (scripts/seed.py restores the operator rights).

Usage: scripts/perf.py create [--hosts 10000] [--problems 1000]
       scripts/perf.py clean
Requires scripts/seed.py to have run (template, users).
"""

import argparse
import random
import subprocess
import sys
import time

from zbxapi import ZabbixApi

GROUP = 'Perf hosts'
PREFIX = 'perf-'
ROLES = ['Server', 'Switch', 'AP', 'Printer', 'Camera']
BATCH = 250


def host_name(i):
	return f'{PREFIX}{i:05d}'


def path_of(i):
	leaf = i % 1000
	return f'Site-{leaf // 50 + 1:02d}/Area-{leaf // 5 % 10 + 1:02d}/{ROLES[leaf % 5]}'


def create(api, count, problems):
	random.seed(42)
	groups = api.hostgroup.get({'output': ['groupid'], 'filter': {'name': GROUP}})
	groupid = groups[0]['groupid'] if groups else api.hostgroup.create({'name': GROUP})['groupids'][0]
	templateid = api.template.get({'output': ['templateid'], 'filter': {'host': 'Treeview trapper'}})[0]['templateid']

	existing = {h['host'] for h in api.host.get({'output': ['host'], 'groupids': [groupid]})}
	todo = [i for i in range(count) if host_name(i) not in existing]

	started = time.time()

	for start in range(0, len(todo), BATCH):
		hosts = []

		for i in todo[start:start + BATCH]:
			tags = [] if i % 33 == 0 else [{'tag': 'tree', 'value': path_of(i)}]
			hosts.append({
				'host': host_name(i),
				'groups': [{'groupid': groupid}],
				'templates': [{'templateid': templateid}],
				'tags': tags,
				'status': 1 if i % 100 == 7 else 0
			})

		api.host.create(hosts)
		print(f'created {min(start + BATCH, len(todo))}/{len(todo)} hosts ({time.time() - started:.0f}s)', flush=True)

	usrgrp = api.usergroup.get({'output': ['usrgrpid'], 'selectHostGroupRights': ['id', 'permission'],
		'filter': {'name': 'Treeview operators'}})[0]
	rights = [r for r in usrgrp['hostgroup_rights'] if r['id'] != groupid] + [{'id': groupid, 'permission': 3}]
	api.usergroup.update({'usrgrpid': usrgrp['usrgrpid'], 'hostgroup_rights': rights})

	if problems:
		print('waiting for the server configuration cache...', flush=True)
		time.sleep(25)
		monitored = [i for i in range(count) if i % 100 != 7]
		lines = ''.join(f'{host_name(i)} treeview.problem[{random.randint(0, 5)}] 1\n'
			for i in random.sample(monitored, min(problems, len(monitored))))
		result = subprocess.run(['docker', 'exec', '-i', 'zbx-server', 'zabbix_sender', '-z', '127.0.0.1', '-i', '-'],
			input=lines, text=True, capture_output=True)
		print(result.stdout.strip().splitlines()[-1] if result.stdout else result.stderr, flush=True)


def clean(api):
	groups = api.hostgroup.get({'output': ['groupid'], 'filter': {'name': GROUP}})

	if not groups:
		return

	hostids = [h['hostid'] for h in api.host.get({'output': ['hostid'], 'groupids': [groups[0]['groupid']]})]

	for start in range(0, len(hostids), 1000):
		api.host.delete(hostids[start:start + 1000])
		print(f'deleted {min(start + 1000, len(hostids))}/{len(hostids)} hosts', flush=True)

	usrgrp = api.usergroup.get({'output': ['usrgrpid'], 'selectHostGroupRights': ['id', 'permission'],
		'filter': {'name': 'Treeview operators'}})[0]
	api.usergroup.update({'usrgrpid': usrgrp['usrgrpid'],
		'hostgroup_rights': [r for r in usrgrp['hostgroup_rights'] if r['id'] != groups[0]['groupid']]})
	api.hostgroup.delete([groups[0]['groupid']])


def main():
	parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
	parser.add_argument('command', choices=['create', 'clean'])
	parser.add_argument('--hosts', type=int, default=10000)
	parser.add_argument('--problems', type=int, default=1000)
	args = parser.parse_args()

	api = ZabbixApi(timeout=600).login('Admin', 'zabbix')

	if args.command == 'create':
		create(api, args.hosts, args.problems)
	else:
		clean(api)


if __name__ == '__main__':
	sys.exit(main())
