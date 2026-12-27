#!/bin/sh
# Run from the repository root with rootless Podman, or set ENGINE=docker. Needs no network and no server.
set -eu
${ENGINE:-podman} run --rm --network none --entrypoint sh \
    -v "$PWD:/tmm:ro" -e APP_ENV=local -e APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= \
    -e CACHE_STORE=array -e DB_CONNECTION=sqlite -e DB_DATABASE=/tmp/test.sqlite \
    ghcr.io/pelican/panel:v1.0.1 -ec '
        touch /tmp/test.sqlite
        php artisan migrate --force >/dev/null
        mkdir plugins/tmodloader-manager
        cp -r /tmm/database /tmm/src /tmm/lang /tmm/config /tmm/plugin.json plugins/tmodloader-manager/
        php artisan p:plugin:install tmodloader-manager
        # An uncaught exception ends PHP with exit code 0 here, so look for the last line.
        php /tmm/tests/panel.php | tee /tmp/out
        grep -qx "ALL OK" /tmp/out
    '
