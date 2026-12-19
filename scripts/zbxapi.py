"""Minimal Zabbix JSON-RPC client (standard library only)."""

import json
import os
import urllib.request

DEFAULT_URL = os.environ.get('ZBX_URL', 'http://localhost:8080/api_jsonrpc.php')


class ZabbixApiError(Exception):
	def __init__(self, method, error):
		self.method = method
		self.error = error
		super().__init__(f"{method}: {error.get('message')} {error.get('data')}")


class ZabbixApi:
	def __init__(self, url=DEFAULT_URL, token=None, timeout=30):
		self.url = url
		self.token = token
		self.timeout = timeout
		self._id = 0

	def call(self, method, params=None):
		self._id += 1
		body = json.dumps({'jsonrpc': '2.0', 'method': method, 'params': params or {}, 'id': self._id}).encode()
		headers = {'Content-Type': 'application/json-rpc'}

		if self.token and method not in ('apiinfo.version', 'user.login'):
			headers['Authorization'] = f'Bearer {self.token}'

		request = urllib.request.Request(self.url, data=body, headers=headers)

		with urllib.request.urlopen(request, timeout=self.timeout) as response:
			payload = json.loads(response.read())

		if 'error' in payload:
			raise ZabbixApiError(method, payload['error'])

		return payload['result']

	def login(self, username, password):
		self.token = self.call('user.login', {'username': username, 'password': password})
		return self

	def logout(self):
		if self.token:
			self.call('user.logout')
			self.token = None

	def __getattr__(self, name):
		# api.host.get(...) -> call('host.get', ...)
		return _Namespace(self, name)


class _Namespace:
	def __init__(self, api, name):
		self._api = api
		self._name = name

	def __getattr__(self, method):
		return lambda params=None: self._api.call(f'{self._name}.{method}', params)
