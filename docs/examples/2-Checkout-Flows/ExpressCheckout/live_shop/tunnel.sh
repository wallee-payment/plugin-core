#!/usr/bin/env bash
#
# Exposes the live shop to the internet. run.sh calls this once the shop is running.
#
# THIS IS THE FILE TO EDIT if you use something other than ngrok. The contract is:
#
#   - The shop listens on the local address given as $1 (for example 127.0.0.1:8000).
#   - It must be reachable from the internet at exactly $PLUGINCORE_DEMO_PUBLIC_URL, over HTTPS.
#     The WhitelabelMachineName Portal calls that URL for shipping options and sends the customer
#     back to it after approval.
#   - Run in the foreground for as long as the tunnel should stay open, writing to stdout rather
#     than drawing a terminal interface: run.sh starts it in the background, sends its output to
#     tunnel.log, and stops it with the shop.
#
# The default below uses ngrok. Every ngrok account, free ones included, has a static domain;
# set PLUGINCORE_DEMO_PUBLIC_URL to it (https://<your-domain>) once and it works on every run.
#
# Alternatives, replacing the ngrok line:
#
#   - cloudflared with a named tunnel whose hostname is PLUGINCORE_DEMO_PUBLIC_URL:
#
#         exec cloudflared tunnel run --url "http://$1" <tunnel-name>
#
#   - A tunnel you start yourself, in another terminal: replace the ngrok line with
#
#         exit 0
#
#     For a tunnel whose URL changes on every start (cloudflared quick tunnels, ngrok without a
#     domain), start it first, then set PLUGINCORE_DEMO_PUBLIC_URL to the URL it printed.

set -euo pipefail

LOCAL_ADDRESS="$1"

if ! command -v ngrok >/dev/null 2>&1; then
    echo "ngrok is not installed. Install it, or edit $0 to use another tunnel." >&2
    exit 1
fi

exec ngrok http --url="$PLUGINCORE_DEMO_PUBLIC_URL" --log=stdout "$LOCAL_ADDRESS"
