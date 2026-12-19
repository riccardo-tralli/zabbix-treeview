#!/usr/bin/env python3
"""Create the sample data set for the Hosts tree module (idempotent).

- host groups "Sites/<city>" and "Sites/Unclassified"
- template "Treeview trapper": one trapper item and one trigger per severity
- ~30 hosts with a 3-level "tree" tag, some without the tag, one disabled, one in maintenance
- user group + user with read-only access, user group + user with write access

Usage: scripts/seed.py [--url http://localhost:8080/api_jsonrpc.php]
"""

import argparse
import sys
import time

from zbxapi import ZabbixApi, ZabbixApiError

TREE_TAG = 'tree'
TEMPLATE = 'Treeview trapper'
TEMPLATE_GROUP = 'Templates/Treeview'
MAINTENANCE = 'Treeview demo maintenance'

SEVERITIES = ['Not classified', 'Information', 'Warning', 'Average', 'High', 'Disaster']

# host name -> (tree path or None, extra tags)
HOSTS = {
	'mi-srv-01': ('Milano/LAN/Server', {'env': 'prod'}),
	'mi-srv-02': ('Milano/LAN/Server', {'env': 'prod'}),
	'mi-srv-03': ('Milano/LAN/Server', {}),
	'mi-srv-04': ('Milano/LAN/Server', {'env': 'test'}),
	'mi-prn-01': ('Milano/LAN/Printer', {}),
	'mi-prn-02': ('Milano/LAN/Printer', {}),
	'mi-web-01': ('Milano/DMZ/Web', {'env': 'prod'}),
	'mi-web-02': ('Milano/DMZ/Web', {'env': 'prod'}),
	'mi-ap-01': ('Milano/WiFi/AP', {}),
	'mi-ap-02': ('Milano/WiFi/AP', {}),
	'mi-ap-03': ('Milano/WiFi/AP', {}),
	'rm-web-01': ('Roma/DMZ/Web', {'env': 'prod'}),
	'rm-web-02': ('Roma/DMZ/Web', {'env': 'prod'}),
	'rm-web-03': ('Roma/DMZ/Web', {'env': 'staging'}),
	'rm-mail-01': ('Roma/DMZ/Mail', {}),
	'rm-srv-01': ('Roma/LAN/Server', {}),
	'rm-srv-02': ('Roma/LAN/Server', {}),
	'rm-srv-03': ('Roma/LAN/Server', {}),
	'rm-sw-01': ('Roma/LAN/Switch', {}),
	'rm-sw-02': ('Roma/LAN/Switch', {}),
	'to-srv-01': ('Torino/LAN/Server', {}),
	'to-srv-02': ('Torino/LAN/Server', {}),
	'to-plc-01': ('Torino/Factory/PLC', {'vendor': 'siemens'}),
	'to-plc-02': ('Torino/Factory/PLC', {'vendor': 'siemens'}),
	'to-plc-03': ('Torino/Factory/PLC', {'vendor': 'abb'}),
	'na-srv-01': ('Napoli/LAN/Server', {}),
	'na-srv-02': ('Napoli/LAN/Server', {}),
	'lab-test-01': (None, {'env': 'lab'}),
	'legacy-box': (None, {}),
	'new-device-01': (None, {}),
}

DISABLED_HOSTS = {'mi-prn-02'}
MAINTENANCE_HOSTS = {'rm-srv-03'}

# Dedicated roles: same as the default "User role"/"Admin role" but with API access enabled, which the
# test suite needs to compare the tree with what host.get returns for the user.
ROLES = {
	'Treeview viewer role': 1,  # USER_TYPE_ZABBIX_USER
	'Treeview operator role': 2,  # USER_TYPE_ZABBIX_ADMIN
}

# Read-only user sees everything; the operator can write Milano, Roma and Unclassified only.
USERS = {
	'viewer': {
		'password': 'ReadOnly#2026',
		'role': 'Treeview viewer role',
		'usrgrp': 'Treeview readers',
		'rights': {'Milano': 2, 'Roma': 2, 'Torino': 2, 'Napoli': 2, 'Unclassified': 2},
	},
	'operator': {
		'password': 'ReadWrite#2026',
		'role': 'Treeview operator role',
		'usrgrp': 'Treeview operators',
		'rights': {'Milano': 3, 'Roma': 3, 'Torino': 2, 'Napoli': 2, 'Unclassified': 3},
	},
}


def site_of(path):
	return path.split('/')[0] if path else 'Unclassified'


def ensure_host_groups(api):
	names = [f'Sites/{s}' for s in ('Milano', 'Roma', 'Torino', 'Napoli', 'Unclassified')]
	existing = {g['name']: g['groupid'] for g in api.hostgroup.get({'output': ['groupid', 'name'], 'filter': {'name': names}})}
	missing = [n for n in names if n not in existing]

	if missing:
		ids = api.hostgroup.create([{'name': n} for n in missing])['groupids']
		existing.update(zip(missing, ids))

	return {name.split('/', 1)[1]: groupid for name, groupid in existing.items()}


def ensure_template(api):
	found = api.template.get({'output': ['templateid'], 'filter': {'host': TEMPLATE}})

	if found:
		return found[0]['templateid']

	groups = api.templategroup.get({'output': ['groupid'], 'filter': {'name': TEMPLATE_GROUP}})
	groupid = groups[0]['groupid'] if groups else api.templategroup.create({'name': TEMPLATE_GROUP})['groupids'][0]

	templateid = api.template.create({
		'host': TEMPLATE,
		'groups': [{'groupid': groupid}],
		'description': 'Trapper items and triggers used to simulate problems for the Hosts tree module.'
	})['templateids'][0]

	items = [{
		'hostid': templateid,
		'name': f'Treeview test: {name}',
		'key_': f'treeview.problem[{severity}]',
		'type': 2,  # Zabbix trapper
		'value_type': 3,  # numeric unsigned
		'history': '1d',
		'trends': '0'
	} for severity, name in enumerate(SEVERITIES)]
	api.item.create(items)

	triggers = [{
		'description': f'{name} test problem on {{HOST.NAME}}',
		'expression': f'last(/{TEMPLATE}/treeview.problem[{severity}])>0',
		'priority': severity,
		'manual_close': 1
	} for severity, name in enumerate(SEVERITIES)]
	api.trigger.create(triggers)

	return templateid


def ensure_hosts(api, groups, templateid):
	existing = {h['host']: h['hostid'] for h in api.host.get({'output': ['hostid', 'host'], 'filter': {'host': list(HOSTS)}})}
	created = updated = 0

	for host, (path, extra_tags) in HOSTS.items():
		tags = [{'tag': k, 'value': v} for k, v in extra_tags.items()]

		if path is not None:
			tags.insert(0, {'tag': TREE_TAG, 'value': path})

		data = {
			'groups': [{'groupid': groups[site_of(path)]}],
			'templates': [{'templateid': templateid}],
			'tags': tags,
			'status': 1 if host in DISABLED_HOSTS else 0
		}

		if host in existing:
			api.host.update({'hostid': existing[host], **data})
			updated += 1
		else:
			existing[host] = api.host.create({'host': host, **data})['hostids'][0]
			created += 1

	print(f'hosts: {created} created, {updated} reset to the initial tree')
	return existing


def ensure_maintenance(api, hostids):
	now = int(time.time())
	ids = [{'hostid': hostids[h]} for h in MAINTENANCE_HOSTS]
	found = api.maintenance.get({'output': ['maintenanceid'], 'filter': {'name': MAINTENANCE}})
	data = {
		'active_since': now - 3600,
		'active_till': now + 365 * 86400,
		'hosts': ids,
		'description': 'Demo maintenance for the Hosts tree module.',
		'timeperiods': [{'timeperiod_type': 0, 'start_date': now - 3600, 'period': 364 * 86400}]
	}

	if found:
		api.maintenance.update({'maintenanceid': found[0]['maintenanceid'], **data})
	else:
		api.maintenance.create({'name': MAINTENANCE, 'maintenance_type': 0, **data})


def ensure_roles(api):
	roleids = {}

	for name, user_type in ROLES.items():
		found = api.role.get({'output': ['roleid'], 'filter': {'name': name}})
		data = {'type': user_type, 'rules': {'api.access': 1, 'api.mode': 0}}

		if found:
			roleids[name] = found[0]['roleid']
			api.role.update({'roleid': roleids[name], **data})
		else:
			roleids[name] = api.role.create({'name': name, **data})['roleids'][0]

	return roleids


def ensure_users(api, groups, roleids):
	for username, spec in USERS.items():
		rights = [{'id': groups[site], 'permission': perm} for site, perm in spec['rights'].items()]
		found = api.usergroup.get({'output': ['usrgrpid'], 'filter': {'name': spec['usrgrp']}})

		if found:
			usrgrpid = found[0]['usrgrpid']
			api.usergroup.update({'usrgrpid': usrgrpid, 'hostgroup_rights': rights})
		else:
			usrgrpid = api.usergroup.create({'name': spec['usrgrp'], 'hostgroup_rights': rights})['usrgrpids'][0]

		user = api.user.get({'output': ['userid'], 'filter': {'username': username}})
		data = {'roleid': roleids[spec['role']], 'usrgrps': [{'usrgrpid': usrgrpid}], 'passwd': spec['password']}

		if user:
			api.user.update({'userid': user[0]['userid'], **data})
		else:
			api.user.create({'username': username, 'name': username.capitalize(), **data})

		print(f"user {username} / {spec['password']} ({spec['usrgrp']})")


def main():
	parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
	parser.add_argument('--url', default=None)
	parser.add_argument('--user', default='Admin')
	parser.add_argument('--password', default='zabbix')
	args = parser.parse_args()

	api = ZabbixApi(args.url) if args.url else ZabbixApi()
	api.login(args.user, args.password)

	try:
		groups = ensure_host_groups(api)
		templateid = ensure_template(api)
		hostids = ensure_hosts(api, groups, templateid)
		ensure_maintenance(api, hostids)
		ensure_users(api, groups, ensure_roles(api))
	except ZabbixApiError as e:
		print(f'API error: {e}', file=sys.stderr)
		return 1
	finally:
		api.logout()

	print('done; the server picks up new items within ~10 s (CacheUpdateFrequency)')
	return 0


if __name__ == '__main__':
	sys.exit(main())
