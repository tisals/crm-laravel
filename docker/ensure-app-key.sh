#!/bin/sh
# Says whether the .env already has an APP_KEY that can be used.
#
# Exit 0: the key is there and it is usable (the caller does nothing).
# Exit 1: there is NO usable key (the caller has to generate one).
# Exit 2: the file could not be read (the caller must NOT generate
#         anything: a key that changes without reason orphans every
#         encrypted value of the database).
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
#
# The formats it accepts are the ones phpdotenv accepts ("APP_KEY=...",
# "APP_KEY = ...", "export APP_KEY=...", '"APP_KEY"=...' and with spaces
# around the name): a key that Laravel reads fine has to be recognized
# here too, or this script would ask for a new one and orphan the data.

set -u

ARCHIVO="${1:-.env}"

if [ ! -f "$ARCHIVO" ]; then
    echo "ensure-app-key: no existe el archivo $ARCHIVO" >&2
    exit 2
fi

# The verdict comes from PHP (the same language that reads the .env):
#   usable  -> there is a key that Laravel accepts
#   missing -> there is no APP_KEY line at all
#   invalid -> there is a line, but the value is not a usable key
#   (an error in the script itself lands in "error")
VEREDICTO=$(php -r "
\$line = null;
foreach (file(\$argv[1], FILE_IGNORE_NEW_LINES) ?: [] as \$l) {
    if (preg_match('/^\s*(export\s+)?[\"\x27]?APP_KEY[\"\x27]?\s*=\s*(.*)$/i', \$l, \$m)) {
        \$line = trim(\$m[2]);
        break;
    }
}
if (\$line === null) { echo 'missing'; exit; }
\$line = trim(\$line, \"\\\"'\");
if (! preg_match('/^base64:(.+)\$/', \$line, \$m)) { echo 'invalid'; exit; }
\$crudo = base64_decode(\$m[1], true);
echo (\$crudo !== false && strlen(\$crudo) === 32) ? 'usable' : 'invalid';
" "$ARCHIVO" 2>/dev/null) || VEREDICTO=error

case "$VEREDICTO" in
    usable)
        exit 0
        ;;
    missing|invalid)
        exit 1
        ;;
    *)
        echo "ensure-app-key: no se pudo leer el APP_KEY de $ARCHIVO" >&2
        exit 2
        ;;
esac
