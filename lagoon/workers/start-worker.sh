#!/bin/sh

# Scaling the worker to 0 may not survive a deploy. POLYDOCK_WORKER_ENABLED=false does:
# the container runs, but no queue, schedule or polling process is started.
if [ "$POLYDOCK_WORKER_ENABLED" = "false" ]; then
  echo "Worker is off: POLYDOCK_WORKER_ENABLED is false"
  exec tail -f /dev/null
fi

exec supervisord --nodaemon --configuration /etc/supervisord.conf
