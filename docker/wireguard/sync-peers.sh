#!/bin/bash
# Rebuilds /etc/wireguard/wg0.conf from the hub's [Interface] section plus the router peers that
# XentiBill writes to storage/wireguard/peers.conf, then applies it without dropping tunnels.
# Run from root's crontab every minute:
#   * * * * * /opt/xentibill/docker/wireguard/sync-peers.sh /opt/xentibill/storage/wireguard/peers.conf
set -euo pipefail

PEERS="${1:-/opt/xentibill/storage/wireguard/peers.conf}"
IFACE_CONF=/etc/wireguard/wg0.interface   # [Interface] section only, written once by hand
OUT=/etc/wireguard/wg0.conf

[ -f "$IFACE_CONF" ] || { echo "missing $IFACE_CONF" >&2; exit 1; }
[ -f "$PEERS" ] || exit 0

TMP=$(mktemp)
trap 'rm -f "$TMP"' EXIT
cat "$IFACE_CONF" "$PEERS" > "$TMP"
if ! cmp -s "$TMP" "$OUT"; then
    install -m 600 "$TMP" "$OUT"
    wg syncconf wg0 <(wg-quick strip wg0)
fi
