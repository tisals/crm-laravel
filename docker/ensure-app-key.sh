#!/bin/sh
# Says whether the .env already has an APP_KEY that can be used.
#
# Exit 0: the key is there and it looks usable (the caller does nothing).
# Exit 1: there is no usable key (the caller has to generate one).
#
# WHY this exists:
#
# `php artisan key:generate --force` generates a NEW key ALWAYS, without
# looking at the one that is already in the .env. The entrypoint of the
# container ran it on every boot, so every restart of the container
# changed the key of the application:
#
#   - every ENCRYPTED value in the database was left orphaned (the
#     passwords of the mailboxes, among others): the accounts looked
#     ready on the screen and no mailbox could send.
#   - the .env is MOUNTED FROM THE HOST, so the change reached the file
#     of the developer and the worker (which shares the same file)
#     stopped being able to read the keys either.
#
# The key of Laravel is meant to be generated ONCE, at the install. This
# script is the check that keeps it that way.

set -u

ARCHIVO="${1:-.env}"

APP_KEY_ACTUAL=$(grep -m1 '^APP_KEY=' "$ARCHIVO" 2>/dev/null | cut -d= -f2- | tr -d '"' | tr -d "'" | tr -d ' ' || true)

# A usable key is "base64:" plus 44 characters of base64 (51 in total).
if [ "${APP_KEY_ACTUAL#base64:}" != "$APP_KEY_ACTUAL" ] && [ ${#APP_KEY_ACTUAL} -ge 50 ]; then
    exit 0
fi

exit 1
