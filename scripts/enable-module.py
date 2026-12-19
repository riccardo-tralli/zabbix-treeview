#!/usr/bin/env python3
"""Register and enable the Hosts tree module (same as Administration → General → Modules → Scan directory + Enable).

Usage: scripts/enable-module.py [--disable]
"""

import argparse
import sys

from zbxapi import ZabbixApi

MODULE_ID = 'hoststree'
RELATIVE_PATH = 'modules/hoststree'


def main():
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument('--disable', action='store_true')
	parser.add_argument('--user', default='Admin')
	parser.add_argument('--password', default='zabbix')
	args = parser.parse_args()

	api = ZabbixApi().login(args.user, args.password)
	status = 0 if args.disable else 1

	try:
		found = api.module.get({'output': ['moduleid', 'status'], 'filter': {'id': MODULE_ID}})

		if found:
			api.module.update({'moduleid': found[0]['moduleid'], 'status': status})
		else:
			api.module.create({'id': MODULE_ID, 'relative_path': RELATIVE_PATH, 'status': status})

		print(f"module {MODULE_ID}: {'disabled' if args.disable else 'enabled'}")
	finally:
		api.logout()

	return 0


if __name__ == '__main__':
	sys.exit(main())
