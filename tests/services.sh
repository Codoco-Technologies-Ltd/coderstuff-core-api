#!/bin/sh
# Starts the Cerbos and RabbitMQ the tests talk to; Cerbos holds the app's policies and the test-only ones. CI runs this
# before the tests.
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

broker=core-api-test-rabbitmq
docker rm -f "$broker" >/dev/null 2>&1 || true
docker run -d --name "$broker" --network "${NETWORK:-bridge}" -p 127.0.0.1:5673:5672 \
    -e RABBITMQ_DEFAULT_USER=coderstuff -e RABBITMQ_DEFAULT_PASS=localdev rabbitmq:4.4.1-alpine >/dev/null

# wait_for <container> <check...>
wait_for() {
    container=$1
    shift
    for _ in $(seq 60); do
        docker exec "$container" "$@" >/dev/null 2>&1 && return 0
        sleep 1
    done
    docker logs "$container"
    exit 1
}

wait_for "$name" /cerbos healthcheck
# A port check: rabbitmqctl run this early writes a cookie the broker then cannot read.
wait_for "$broker" nc -z 127.0.0.1 5672
