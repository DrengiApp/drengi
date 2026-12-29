#!/bin/bash
# Exercise the actual CLI and its ordering without touching a Docker daemon or the user's .env.
set -euo pipefail
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
mkdir "$work/bin"
cp bin/drengi "$work/bin/"
cd "$work"
echo 1.2.3 > VERSION
export HOME="$work" PATH="$work/bin:$PATH" DOCKER_HOST=unix:///test
cat > bin/docker <<'DOCKER'
#!/bin/bash
set -eu
case "$*" in
  'context inspect '*) echo unix:///test ;;
  'image ls '*)
    [[ $* == *'--all'* && $* == *'--no-trunc'* ]] || exit 1
    [[ $* == *'label=com.docker.compose.project=drengi-clean'* && $* == *'label=com.docker.compose.service=app'* ]] || exit 1
    test ! -f built
    echo listed >> log
    echo 'current replaced old busy snapshot shared digest other' ;;
  'image inspect '*)
    [[ -f started && $* == *'current replaced old busy snapshot shared digest other' ]] || exit 1
    echo "current 0 $DRENGI_IMAGE
replaced 0
old 0 drengi-clean:1.2.2
busy 0 drengi-clean:1.0.0
snapshot 0 drengi-clean:1.2.2-before-test
shared 0 drengi-clean:1.2.1 keep:latest
digest 1
other 0 other:1.0.0" ;;
  'ps -aq --filter ancestor=busy') echo stopped ;;
  'ps -aq --filter ancestor='*) ;;
  'image rm --no-prune '*) echo "$4" >> log; exit "${FAIL_RM:-0}" ;;
  'compose '*" build app") touch built ;;
  'compose '*" --wait app "*) test "${FAIL_START:-0}" == 0; touch started ;;
  'compose '*|run\ *|info\ *) ;;
  *) echo "Unexpected Docker command: $*" >&2; exit 1 ;;
esac
DOCKER
chmod +x bin/docker
run() {
  rm -f built started
  : >log
  bin/drengi "$@" >/dev/null
}
run update
test ! -s log
run sandbox setup
test ! -s log
if FAIL_START=1 run sandbox update; then exit 1; fi
test "$(cat log)" == listed
run sandbox update
test "$(cat log)" == $'listed\nreplaced\nold'
echo COMPOSE_PROJECT_NAME=drengi-clean > .env
FAIL_RM=1 run update 2>warning
grep -q 'Песочница обновлена' warning
echo 'Sandbox image cleanup OK'
