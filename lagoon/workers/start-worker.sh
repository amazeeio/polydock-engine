#!/bin/sh

# Scaling the worker to 0 may not survive a deploy. POLYDOCK_WORKER_ENABLED=false does
# (so does any other value except "true", so a typo can't start it):
# the container runs, but no queue, schedule or polling process is started.
if [ "${POLYDOCK_WORKER_ENABLED:-true}" != "true" ]; then
  echo "Worker is off: POLYDOCK_WORKER_ENABLED is $POLYDOCK_WORKER_ENABLED"
  exec tail -f /dev/null
fi

exec supervisord --nodaemon --configuration /etc/supervisord.conf
