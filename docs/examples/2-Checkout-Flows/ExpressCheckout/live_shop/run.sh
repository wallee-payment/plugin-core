#!/usr/bin/env bash
#
# Starts the live shop: a one-product shop running the whole Express Checkout flow against the
# WhitelabelMachineName Portal, in the test environment.
#
#     ./run.sh
#
# Needs, in the environment:
#
#   PLUGINCORE_DEMO_SPACE_ID     the space, with Express Checkout and the Bogus Pay test wallet on
#   PLUGINCORE_DEMO_USER_ID      an application user of that space
#   PLUGINCORE_DEMO_API_SECRET   its authentication key
#   PLUGINCORE_DEMO_PUBLIC_URL   the HTTPS URL at which the internet reaches this shop
#
# Optional: PLUGINCORE_DEMO_LOCAL_PORT, the local port the shop listens on (8000).
#
# The shop runs on PHP's built-in server; tunnel.sh then exposes it at PLUGINCORE_DEMO_PUBLIC_URL.
# Edit tunnel.sh to use something other than ngrok. Stop everything with Ctrl+C.

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PORT="${PLUGINCORE_DEMO_LOCAL_PORT:-8000}"
LOCAL_ADDRESS="127.0.0.1:$PORT"

missing=()
for name in PLUGINCORE_DEMO_SPACE_ID PLUGINCORE_DEMO_USER_ID PLUGINCORE_DEMO_API_SECRET PLUGINCORE_DEMO_PUBLIC_URL; do
    if [ -z "${!name:-}" ]; then
        missing+=("$name")
    fi
done

if [ "${#missing[@]}" -gt 0 ]; then
    echo "Missing environment variables: ${missing[*]}" >&2
    echo "PLUGINCORE_DEMO_PUBLIC_URL is the HTTPS URL your tunnel exposes this shop at; see tunnel.sh." >&2
    exit 1
fi

case "$PLUGINCORE_DEMO_PUBLIC_URL" in
    https://*) ;;
    *)
        echo "PLUGINCORE_DEMO_PUBLIC_URL must start with https://, got: $PLUGINCORE_DEMO_PUBLIC_URL" >&2
        exit 1
        ;;
esac

if lsof -iTCP:"$PORT" -sTCP:LISTEN >/dev/null 2>&1; then
    echo "Port $PORT is already in use. Stop whatever listens there, or set PLUGINCORE_DEMO_LOCAL_PORT." >&2
    exit 1
fi

# Every run starts with an empty log and no stored sessions.
PLUGINCORE_DEMO_LIVE_SHOP_RUN_DIR="$(php -r 'echo sys_get_temp_dir();')/plugincore-live-shop"
export PLUGINCORE_DEMO_LIVE_SHOP_RUN_DIR
rm -rf "$PLUGINCORE_DEMO_LIVE_SHOP_RUN_DIR"
mkdir -p "$PLUGINCORE_DEMO_LIVE_SHOP_RUN_DIR"

# Inside the PluginCore repository the SDK is installed under its upstream namespace, and this
# bootstrap maps it to the one PluginCore uses. A shop plugin's own installation needs nothing.
php_options=()
REPOSITORY_BOOTSTRAP="$HERE/../../../../../dev-scripts/example_bootstrap.php"
if [ -f "$REPOSITORY_BOOTSTRAP" ]; then
    php_options+=(-d "auto_prepend_file=$REPOSITORY_BOOTSTRAP")
fi

# Several workers: the Portal's shipping callback arrives while the page polls its log.
PHP_CLI_SERVER_WORKERS=4 php "${php_options[@]}" -S "$LOCAL_ADDRESS" "$HERE/router.php" \
    >"$PLUGINCORE_DEMO_LIVE_SHOP_RUN_DIR/server.log" 2>&1 &
SERVER_PID=$!
trap 'kill "$SERVER_PID" 2>/dev/null || true' EXIT INT TERM

for _ in $(seq 1 50); do
    if curl -fs -o /dev/null "http://$LOCAL_ADDRESS/log"; then
        break
    fi
    if ! kill -0 "$SERVER_PID" 2>/dev/null; then
        echo "The shop did not start:" >&2
        cat "$PLUGINCORE_DEMO_LIVE_SHOP_RUN_DIR/server.log" >&2
        exit 1
    fi
    sleep 0.2
done

# The tunnel runs in the background, with its own log; the terminal shows the shop's log.
"$HERE/tunnel.sh" "$LOCAL_ADDRESS" >"$PLUGINCORE_DEMO_LIVE_SHOP_RUN_DIR/tunnel.log" 2>&1 &
TUNNEL_PID=$!
trap 'kill "$TUNNEL_PID" "$SERVER_PID" 2>/dev/null || true' EXIT INT TERM

sleep 2
if ! kill -0 "$TUNNEL_PID" 2>/dev/null && ! grep -q . "$PLUGINCORE_DEMO_LIVE_SHOP_RUN_DIR/tunnel.log"; then
    echo "  tunnel.sh returned without output: expecting a tunnel managed elsewhere." >&2
elif ! kill -0 "$TUNNEL_PID" 2>/dev/null; then
    echo "The tunnel did not start:" >&2
    cat "$PLUGINCORE_DEMO_LIVE_SHOP_RUN_DIR/tunnel.log" >&2
    exit 1
fi

cat <<EOF

  Live shop running on http://$LOCAL_ADDRESS
  Open: $PLUGINCORE_DEMO_PUBLIC_URL/

  Tunnel log: $PLUGINCORE_DEMO_LIVE_SHOP_RUN_DIR/tunnel.log
  Server log: $PLUGINCORE_DEMO_LIVE_SHOP_RUN_DIR/server.log

  The shop's log follows. Ctrl+C stops the tunnel and the shop.

EOF

# Everything but the built-in server's per-request lines: the shop's log, and any PHP error.
tail -n +1 -f "$PLUGINCORE_DEMO_LIVE_SHOP_RUN_DIR/server.log" \
    | grep --line-buffered -vE 'Accepted$|Closing$|\]: (GET|POST|HEAD) |Development Server .* started'
