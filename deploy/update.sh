#!/usr/bin/env bash
# Puts the newest version from GitHub live:  sudo bash deploy/update.sh
source "$(dirname "$0")/lib.sh"

main() {
  [ -f "$APP/backend/.env" ] || fail 'this server is not set up yet. Run deploy/install.sh first.'
  bash "$APP/deploy/backup.sh"
  say 'Getting the newest version'
  git -C "$APP" fetch origin
  trap 'echo; echo "The update did not finish and the software is paused. Correct the problem above and run this script again."' ERR
  artisan down --retry=30
  git -C "$APP" merge --ff-only '@{upstream}'
  # From here on use the new version of the shared steps.
  source "$APP/deploy/lib.sh"
  build
  artisan up
  trap - ERR
  say 'The newest version is live'
  git -C "$APP" log -1 --format='%h %s'
}
main "$@"
exit
