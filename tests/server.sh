#!/usr/bin/env bash
# Starts or stops the test site's PHP server on localhost:8098.
#   tests/server.sh stop
#   tests/server.sh start /tmp/pronb-site    # the folder that holds site/ and router.php
# Tracks the server by a PID file, so it works where pkill is missing (slim CI images).
PIDFILE=/tmp/cls-server-8098.pid
up() { curl -s -o /dev/null --max-time 2 http://localhost:8098/wp-login.php; }
case "${1:-}" in
  stop)
    [ -f "$PIDFILE" ] && kill "$(cat "$PIDFILE")" 2>/dev/null
    command -v pkill > /dev/null && pkill -f '^php -S (localhost|127.0.0.1):8098 ' 2>/dev/null
    rm -f "$PIDFILE"
    for _ in $(seq 1 50); do up || exit 0; sleep 0.1; done
    echo "Something else still answers on localhost:8098; stop it first." >&2; exit 1 ;;
  start)
    cd "$2" || exit 1
    setsid nohup php -S 127.0.0.1:8098 -t site router.php >> "$2/server.log" 2>&1 < /dev/null &
    echo $! > "$PIDFILE"
    for _ in $(seq 1 100); do up && exit 0; sleep 0.1; done
    echo "The test server did not start; see $2/server.log" >&2; exit 1 ;;
  *) echo "usage: $0 stop | start <root>" >&2; exit 2 ;;
esac
