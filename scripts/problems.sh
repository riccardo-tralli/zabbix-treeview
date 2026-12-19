#!/usr/bin/env bash
# Generate and resolve test problems with zabbix_sender (runs inside the zbx-server container).
#
#   scripts/problems.sh raise   <host> <severity>   # severity: 0-5 or na|info|warning|average|high|disaster
#   scripts/problems.sh resolve <host> <severity|all>
#   scripts/problems.sh demo                         # a fixed spread of problems over the tree
#   scripts/problems.sh clear                        # resolve every test problem on every seeded host
set -euo pipefail

CONTAINER=${ZBX_SERVER_CONTAINER:-zbx-server}
HOSTS=(mi-srv-01 mi-srv-02 mi-srv-03 mi-srv-04 mi-prn-01 mi-prn-02 mi-web-01 mi-web-02 mi-ap-01 mi-ap-02
	mi-ap-03 rm-web-01 rm-web-02 rm-web-03 rm-mail-01 rm-srv-01 rm-srv-02 rm-srv-03 rm-sw-01 rm-sw-02
	to-srv-01 to-srv-02 to-plc-01 to-plc-02 to-plc-03 na-srv-01 na-srv-02 lab-test-01 legacy-box new-device-01)

severity() {
	case "$1" in
		0|na|not_classified) echo 0 ;;
		1|info|information) echo 1 ;;
		2|warning) echo 2 ;;
		3|average) echo 3 ;;
		4|high) echo 4 ;;
		5|disaster) echo 5 ;;
		*) echo "unknown severity: $1" >&2; exit 2 ;;
	esac
}

# Reads "<host> <key> <value>" lines on stdin and sends them in one batch.
# zabbix_sender exits with 2 when only some values were accepted (e.g. items of the disabled host):
# that is expected here, so only other non-zero codes are errors.
send() {
	local output status=0
	output=$(docker exec -i "$CONTAINER" zabbix_sender -z 127.0.0.1 -i -) || status=$?
	grep -E '^(Response|sent)' <<<"$output" | sed -E 's/^Response from "[^"]*": //'
	[[ $status -eq 0 || $status -eq 2 ]]
}

line() { printf '%s treeview.problem[%s] %s\n' "$1" "$2" "$3"; }

case "${1:-}" in
	raise)
		line "${2:?host}" "$(severity "${3:?severity}")" 1 | send ;;
	resolve)
		if [[ "${3:?severity|all}" == all ]]; then
			for s in 0 1 2 3 4 5; do line "${2:?host}" "$s" 0; done | send
		else
			line "${2:?host}" "$(severity "$3")" 0 | send
		fi ;;
	demo)
		{
			line mi-srv-01 5 1      # Milano/LAN/Server -> disaster
			line mi-srv-02 2 1
			line mi-srv-02 3 1
			line mi-web-01 4 1      # Milano/DMZ/Web -> high
			line mi-ap-02 1 1       # Milano/WiFi/AP -> information
			line rm-web-02 3 1      # Roma/DMZ/Web -> average
			line rm-mail-01 2 1     # Roma/DMZ/Mail -> warning
			line rm-srv-03 4 1      # host in maintenance
			line to-plc-01 0 1      # Torino/Factory/PLC -> not classified
			line to-plc-03 2 1
			line legacy-box 3 1     # Unclassified -> average
		} | send ;;
	clear)
		for h in "${HOSTS[@]}"; do for s in 0 1 2 3 4 5; do line "$h" "$s" 0; done; done | send ;;
	*)
		sed -n '2,7p' "$0" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
