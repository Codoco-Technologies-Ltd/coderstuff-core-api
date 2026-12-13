#!/bin/sh
# Starts the Cerbos the tests talk to, holding the app's policies and the test-only ones. CI runs this before the tests.
# Also runs the policies' own tests. NETWORK joins it to a Docker network, for tests that run in a container.
set -eu
cd "$(dirname "$0")/.."
image=ghcr.io/cerbos/cerbos:0.58.0
name=core-api-test-cerbos

load() {
    docker cp policies/. "$1:/policies"
    docker cp tests/Fixtures/policies/. "$1:/policies"
}

docker rm -f "$name" "$name-compile" >/dev/null 2>&1 || true

docker create --name "$name-compile" "$image" compile /policies >/dev/null
load "$name-compile"
docker start -a "$name-compile"
docker rm "$name-compile" >/dev/null

docker create --name "$name" --network "${NETWORK:-bridge}" -p 127.0.0.1:3593:3592 "$image" server --set=telemetry.disabled=true >/dev/null
load "$name"
docker start "$name" >/dev/null

for _ in $(seq 30); do
    docker exec "$name" /cerbos healthcheck >/dev/null 2>&1 && exit 0
    sleep 1
done
docker logs "$name"
exit 1
