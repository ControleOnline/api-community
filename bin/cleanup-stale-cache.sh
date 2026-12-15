#!/bin/sh
# Removes Symfony caches left behind by FTP deploys (var/cache/prod.old-<sha>).
# Scheduled once a day on web hosts where the deploy can only rename the live cache.
APP_ROOT="$(cd "$(dirname "$0")/.." && pwd)"
rm -rf "$APP_ROOT"/var/cache/prod.old-*
