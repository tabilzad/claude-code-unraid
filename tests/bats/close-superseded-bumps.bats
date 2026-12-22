#!/usr/bin/env bats
# scripts/close-superseded-bumps against a fake gh that serves a list of open
# pull requests and records which ones get closed.

load '../helpers/fixtures'

SCRIPT="$REPO_ROOT/scripts/close-superseded-bumps"

setup() {
  mkdir -p "$BATS_TEST_TMPDIR/bin"
  export GH_PRS="$BATS_TEST_TMPDIR/prs" GH_CALLS="$BATS_TEST_TMPDIR/gh-calls"
  : >"$GH_CALLS"
  # "pr list" prints GH_PRS (what the script's --jq would produce from the API);
  # "pr close" is recorded, and fails for the number in GH_FAIL_CLOSE.
  cat >"$BATS_TEST_TMPDIR/bin/gh" <<'STUB'
#!/usr/bin/env bash
printf '%s\n' "$*" >>"$GH_CALLS"
case "$1 $2" in
  "pr list") cat "$GH_PRS" ;;
  "pr close") [ "$3" != "${GH_FAIL_CLOSE:-}" ] ;;
  *) exit 1 ;;
esac
STUB
  chmod 0755 "$BATS_TEST_TMPDIR/bin/gh"
  export PATH="$BATS_TEST_TMPDIR/bin:$PATH"
}

# prs LINE...: the open pull requests, "number head-branch is-cross-repository"
prs() { printf '%s\n' "$@" >"$GH_PRS"; }
closed() { sed -n 's/^pr close \([0-9]*\) .*/\1/p' "$GH_CALLS" | tr '\n' ' '; }

@test "bump PRs older than the candidate are closed and point at its PR; the candidate stays open" {
  prs "15 claude-bump/2.1.332 false" "17 claude-bump/2.1.345 false" "21 claude-bump/2.1.352 false"
  run "$SCRIPT" --current 2.1.331 --candidate 2.1.352
  [ "$status" -eq 0 ]
  [ "$(closed)" = "15 17 " ]
  assert_contains "$(cat "$GH_CALLS")" "pr close 15 --comment Closed automatically by the Claude Code bump workflow: the stable channel is at 2.1.352 now (proposed in #21), which supersedes 2.1.332."
  assert_contains "$output" "closed #15 (2.1.332)"
  assert_contains "$output" "closed #17 (2.1.345)"
  assert_contains "$(cat "$GH_CALLS")" "pr list --state open --base main"
}

@test "without a candidate, bump PRs at or below the pinned version are closed" {
  prs "14 claude-bump/2.1.331 false" "15 claude-bump/2.1.332 false" "21 claude-bump/2.1.352 false"
  run "$SCRIPT" --current 2.1.352
  [ "$status" -eq 0 ]
  [ "$(closed)" = "14 15 21 " ]
  assert_contains "$(cat "$GH_CALLS")" "main already pins Claude Code 2.1.352, so this pull request for 2.1.352 has nothing left to do."
}

@test "versions compare numerically, not as text" {
  prs "30 claude-bump/2.1.99 false" "31 claude-bump/2.1.100 false"
  run "$SCRIPT" --current 2.1.98 --candidate 2.1.100
  [ "$status" -eq 0 ]
  [ "$(closed)" = "30 " ]
}

@test "a bump PR newer than the candidate is left for a maintainer" {
  prs "40 claude-bump/2.1.360 false" "41 claude-bump/2.1.352 false"
  run "$SCRIPT" --current 2.1.340 --candidate 2.1.352
  [ "$status" -eq 0 ]
  [ -z "$(closed)" ]
  assert_contains "$output" "#40 pins 2.1.360, newer than 2.1.352; left open for a maintainer"
}

@test "other branches, forks and branches that are not versions are never closed" {
  prs "23 fix/tmux-ncurses-crash false" "50 claude-bump/2.1.300 true" "51 claude-bump/latest false" "52 dependabot/docker/php false"
  run "$SCRIPT" --current 2.1.352
  [ "$status" -eq 0 ]
  [ -z "$(closed)" ]
  assert_contains "$output" "#51 (claude-bump/latest) is not a version branch; left open"
}

@test "nothing open: nothing to do" {
  : >"$GH_PRS"
  run "$SCRIPT" --current 2.1.352 --candidate 2.1.355
  [ "$status" -eq 0 ]
  [ -z "$(closed)" ]
}

@test "--dry-run closes nothing" {
  prs "15 claude-bump/2.1.332 false" "21 claude-bump/2.1.352 false"
  run "$SCRIPT" --current 2.1.331 --candidate 2.1.352 --dry-run
  [ "$status" -eq 0 ]
  [ -z "$(closed)" ]
  assert_contains "$output" "would close #15 (2.1.332)"
}

@test "a PR that cannot be closed fails the run after the others are handled" {
  prs "15 claude-bump/2.1.332 false" "17 claude-bump/2.1.345 false"
  export GH_FAIL_CLOSE=15
  run "$SCRIPT" --current 2.1.331 --candidate 2.1.352
  [ "$status" -eq 1 ]
  assert_contains "$output" "could not close #15 (2.1.332)"
  assert_contains "$output" "closed #17 (2.1.345)"
}

@test "a failing pr list fails the run" {
  rm -f "$GH_PRS"
  run "$SCRIPT" --current 2.1.352
  [ "$status" -ne 0 ]
  [ -z "$(closed)" ]
}

@test "versions are validated" {
  prs "15 claude-bump/2.1.332 false"
  run "$SCRIPT" --current 'main; rm -rf /'
  [ "$status" -eq 64 ]
  run "$SCRIPT" --current 2.1.352 --candidate v2
  [ "$status" -eq 64 ]
  run "$SCRIPT" --candidate 2.1.352
  [ "$status" -eq 64 ]
  run "$SCRIPT" --current
  [ "$status" -eq 64 ]
  [ -z "$(closed)" ]
}
