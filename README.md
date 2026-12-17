# Development tools for OpenTelemetry PHP

[![CI Build](https://github.com/opentelemetry-php/dev-tools/actions/workflows/php.yaml/badge.svg?branch=main)](https://github.com/opentelemetry-php/dev-tools/actions/workflows/php.yaml?query=branch%3Amain)
[![codecov](https://codecov.io/gh/opentelemetry-php/dev-tools/branch/main/graph/badge.svg)](https://codecov.io/gh/opentelemetry-php/dev-tools)
[![PHP version](https://img.shields.io/packagist/dependency-v/open-telemetry/dev-tools/php?version=dev-main)](https://packagist.org/packages/open-telemetry/dev-tools#dev-main)
[![Slack](https://img.shields.io/badge/slack-@cncf/otel--php-brightgreen.svg?logo=slack)](https://cloud-native.slack.com/archives/C01NFPCV44V)

`dev-tools` is the command line tool the OpenTelemetry PHP maintainers use to check and release the
packages in the two monorepos,
[opentelemetry-php](https://github.com/open-telemetry/opentelemetry-php) (core) and
[opentelemetry-php-contrib](https://github.com/open-telemetry/opentelemetry-php-contrib).

Each monorepo is split by [gitsplit](https://github.com/jderusse/gitsplit) into read-only package
repositories under [opentelemetry-php](https://github.com/opentelemetry-php), one per entry in its
`.gitsplit.yml`. Packages are released by tagging those split repositories. `dev-tools` works out
which packages have changed, what their next versions should be, and the order to tag them in. Then
it tags them, with release notes taken from each package's `CHANGELOG.md`.

It also checks changelogs and service provider dependencies in pull requests, keeps composer branch
aliases up to date, and prepares releases of the
[opentelemetry extension](https://github.com/open-telemetry/opentelemetry-php-instrumentation) for
PECL.

## Contents

- [Commands](#commands)
- [Run the tool](#run-the-tool)
  - [Create a GitHub token](#create-a-github-token)
- [Release a monorepo, step by step](#release-a-monorepo-step-by-step)
- [Write changelog entries](#write-changelog-entries)
  - [Write a changelog fragment](#write-a-changelog-fragment)
- [Check changelogs in a pull request](#check-changelogs-in-a-pull-request)
  - [Run it in a pull request workflow](#run-it-in-a-pull-request-workflow)
  - [Run it before pushing](#run-it-before-pushing)
  - [Skip the check](#skip-the-check)
- [Prepare a release](#prepare-a-release)
  - [Start from an up-to-date checkout](#start-from-an-up-to-date-checkout)
  - [What release:prep changes](#what-releaseprep-changes)
  - [Compile changelog fragments](#compile-changelog-fragments)
  - [Tag order and constraint warnings](#tag-order-and-constraint-warnings)
  - [Packages versioned from a file](#packages-versioned-from-a-file)
  - [Read the suggestions as JSON](#read-the-suggestions-as-json)
  - [Render a release dashboard issue](#render-a-release-dashboard-issue)
- [Open a release pull request from CI](#open-a-release-pull-request-from-ci)
  - [What release:pr does](#what-releasepr-does)
  - [Change a version with the overrides block](#change-a-version-with-the-overrides-block)
  - [Approve breaking changes](#approve-breaking-changes)
  - [Mark the pull request stale](#mark-the-pull-request-stale)
  - [Tokens and permissions](#tokens-and-permissions)
- [Tag a release](#tag-a-release)
  - [Prepare the checkout](#prepare-the-checkout)
  - [How the split commit is found](#how-the-split-commit-is-found)
  - [Release interactively](#release-interactively)
  - [Release without asking, as in CI](#release-without-asking-as-in-ci)
  - [Read the result as JSON](#read-the-result-as-json)
- [Update branch aliases](#update-branch-aliases)
- [Check SPI package dependencies](#check-spi-package-dependencies)
- [Write the package badges](#write-the-package-badges)
- [Check PHP version support](#check-php-version-support)
  - [Write the supported versions into the docs](#write-the-supported-versions-into-the-docs)
  - [Open issues to drop or add a version](#open-issues-to-drop-or-add-a-version)
- [Validate each package's composer.json](#validate-each-packages-composerjson)
- [List the latest releases](#list-the-latest-releases)
- [Release the PECL extension](#release-the-pecl-extension)
- [Develop dev-tools](#develop-dev-tools)

## Commands

| Command | What it does | GitHub token |
|---|---|---|
| `changelog:check` | Checks that changed packages have a changelog fragment, `CHANGELOG.md` has no new entries, and changed changelogs and fragments parse | Not used |
| `release:prep` | Suggests each package's next version and prepares the changelogs, branch aliases and `replace` for tagging | Optional |
| `release:pr` | Opens or rebuilds the release pull request, from `release:prep` on main | Required |
| `release:pr:stale` | Marks the release pull request stale once main has moved past it | Required |
| `release:pr:check` | Checks that the release pull request may be merged, as a required check | Required |
| `release:run` | Tags and releases the split repositories | Required |
| `update:branch-alias` | Moves each package's `dev-main` alias to its latest release | Optional |
| `packages:spi:check` | Checks `#[PackageDependency]` constraints against the monorepo | Not used |
| `packages:badges` | Writes each split package's CI and coverage badges, and the root README's table of them | Not used |
| `php:support` | Shows the PHP versions a project supports, and writes them to its docs | Not used |
| `php:support:issues` | Opens issues to drop or add a PHP version, from Markdown templates | Required |
| `packages:composer:validate` | Runs `composer validate` on each package | Not used |
| `release:list` | Lists the latest release of each package | Optional |
| `release:pecl` | Prints an updated `package.xml` for a PECL release of the extension | Not used |
| `tag:pecl` | Tags a release of the extension | Required |

A token is optional where GitHub is only read. It raises the API rate limit.

Run `otel help <command>` for a command's options.

## Run the tool

`dev-tools` is a dev dependency of both monorepos, so from a monorepo checkout with `composer install`
run, use `vendor/bin/otel`:

```shell
cd opentelemetry-php
vendor/bin/otel release:prep --dry-run
```

Or run it from a `dev-tools` checkout, and point `--path` at the monorepo:

```shell
bin/otel release:prep --path=../opentelemetry-php --dry-run
```

`--path` defaults to the working directory, except for `release:run`, which requires it. It needs PHP
8.2 or later.

The checkout's `.gitsplit.yml` says which monorepo it is, through its `project_url`. A fork's checkout
names the upstream repository too, and the commands that tag or prepare a release check the checkout
against that repository's branch on GitHub. A root `composer.json` is optional. Core's carries the
`replace` entries and the `extra.spi` providers that `release:prep` and `packages:spi:check` read.

### Create a GitHub token

`release:run` and `tag:pecl` need a token that can write to the repositories they tag. You need to be
an administrator or owner of [opentelemetry-php](https://github.com/opentelemetry-php) to create
releases. A lower-privileged token can do everything else, but the release itself fails.

[Create a fine-grained token](https://github.com/settings/personal-access-tokens/new):

| For | Resource owner | Repository access | Permissions |
|---|---|---|---|
| The split packages (API, SDK, contrib) | `opentelemetry-php` | All repositories | Contents: read and write |
| The extension | `open-telemetry` | Only `open-telemetry/opentelemetry-php-instrumentation` | Contents: read and write |

Pass it in `GITHUB_TOKEN` (preferred) or with `--token`:

```shell
export GITHUB_TOKEN=<fine-grained-token>
```

## Release a monorepo, step by step

1. Each pull request that changes a package adds a [changelog fragment](#write-a-changelog-fragment).
   [changelog:check](#check-changelogs-in-a-pull-request) enforces this in CI.
2. Run [release:prep](#prepare-a-release) on an up-to-date checkout. It dates each changelog section
   and moves the branch aliases and the root `replace` to the new versions.
3. Review the changes with `git diff`, open a pull request, and merge it.
4. Pull, then run [release:run](#tag-a-release) on that checkout. It tags each changed package as the
   version in its changelog, in the order their dependencies need.
5. If `release:run` says branch aliases do not cover the versions tagged, run
   [update:branch-alias](#update-branch-aliases) and open a pull request. After a prepared release
   there is usually nothing to update.

## Write changelog entries

Each package keeps its pending changes under `## Unreleased`, in
[Keep a Changelog](https://keepachangelog.com) sections. The sections decide the version
`release:prep` suggests:

| Unreleased contains | Suggested version |
|---|---|
| Nothing | No release |
| Only `Fixed` or `Security` | Patch |
| `Added`, `Changed` or `Deprecated` | Minor |
| `Breaking changes` or `Removed` | Minor, and the entries are listed as warnings |

A major is never suggested. Some breaking changes ship in 1.x minors, so the maintainer decides.

Each entry is a `- ` bullet under one of the `###` sections above. An entry may wrap onto indented
lines, and hold nested `- ` bullets and fenced code blocks:

````markdown
## Unreleased

### Added

- A `timeout` option for the OTLP exporter, which
  defaults to 10 seconds:
  ```php
  $exporter = new SpanExporter($transport, timeout: 5);
  ```

### Fixed

- Spans are no longer dropped at shutdown.
````

Link definitions such as `[#12]: https://...` may go anywhere. A release's notes include the ones
its entries use.

Anything else under Unreleased is an error naming its line, rather than being left out of the
release: an unknown heading, a `*` bullet, an entry before the first section, a paragraph, a code
block that is not closed, or a second `## Unreleased`.

### Write a changelog fragment

Pull requests that all edit `## Unreleased` conflict with each other, and a rebase can move an entry
into a released section without a conflict. A fragment avoids both. Each pull request adds its own
file to the package's `.changelog/` directory, and only `release:prep` writes `CHANGELOG.md`.
[changelog:check](#check-changelogs-in-a-pull-request) fails a pull request that adds an entry to it.

A fragment holds what would go under `## Unreleased`, without the pull request link, as
`release:prep` adds it:

```markdown
### Fixed

- Spans are no longer dropped at shutdown.
```

Give it a succinct name that represents the work, such as `flush-on-shutdown.md`. The name hardly
matters, as the release deletes the fragment, and a name can be used again after that.

Every `*.md` file in `.changelog/` is a fragment. `release:prep` warns about any other file there
that isn't hidden, such as `fix.MD`, as it won't be released. The rules are those of Unreleased,
held more strictly: each section at most once and not empty, at least one entry, and no link
definitions. A fragment that breaks them fails `release:prep`, naming the file and line.

Fragments should not ship in the package, so its `.gitattributes` needs this line:

```text
/.changelog export-ignore
```

[changelog:check](#check-changelogs-in-a-pull-request) fails a pull request that adds a fragment to a
package without it. Only the package's own `.gitattributes` counts, as its split repository has no
other.

## Check changelogs in a pull request

`changelog:check` compares each changed package's fragments and `CHANGELOG.md` before and after a
pull request. It fails when:

- the package's source changed, but no fragment was added, changed or deleted, and its Unreleased
  entries didn't change. An entry added under a released heading doesn't count, nor does
  re-wrapping one,
- a released section changed or was removed. A new dated section, as `release:prep` adds, is fine,
- the package has no `CHANGELOG.md`, or it was deleted,
- an entry was added to Unreleased, or reworded, instead of written as a fragment. Each one is
  named,
- a changed changelog or fragment doesn't parse with the [rules above](#write-changelog-entries).
  The error names the file and line,
- a fragment was added or changed, and the package's `.gitattributes` doesn't
  [export-ignore](#write-a-changelog-fragment) `.changelog`.

It warns, without failing, about a file in `.changelog/` that isn't hidden and isn't a fragment,
such as `fix.MD`.

Source is what a package ships: a `.php` file or a `composer.json`. These don't count, with paths
relative to the package:

- `tests/`, `examples/` and `example/`
- the tool configs `.phan/`, `.php-cs-fixer.php` and `*.neon.php` at the package root
- everything that is not PHP or a `composer.json`, such as a README, `phpunit.xml.dist` or a
  Dockerfile

Only the package root is matched, so `src/tests/a.php` counts. A file moved from one package to
another changes both.

It reads only the checkout. For each package with changed files it prints one status:

| Status | Fails |
|---|---|
| `changed, fragment updated` | No |
| `changed, CHANGELOG.md updated` | No |
| `changed, CHANGELOG.md not updated` | Yes |
| `changed, Unreleased not updated` | Yes |
| `changed, has no CHANGELOG.md` | Yes |
| `CHANGELOG.md deleted` | Yes |
| `fragment updated` | No |
| `CHANGELOG.md updated` | No |
| `no source changed, no entry needed` | No |

Other problems, such as new entries in a `CHANGELOG.md` updated, are reported after the statuses,
one line each:

```text
src/SDK/CHANGELOG.md: released section 1.17.0 changed
src/SDK/CHANGELOG.md: new entry belongs in a fragment in src/SDK/.changelog/: Exclude requests by header.
src/SDK/.changelog/exclude-by-header.md: line 1: entries go under a ### heading
```

Under GitHub Actions (`GITHUB_ACTIONS` set), each failure is also printed as an `::error` workflow
command, and each warning as a `::warning`, which marks the file in the pull request.

### Run it in a pull request workflow

The arguments are revisions for `git diff`. A pull request workflow checks out its merge commit with
`fetch-depth: 2`, and compares it with its first parent, the base branch:

```yaml
- name: Check changelogs
  run: vendor/bin/otel changelog:check HEAD^1 HEAD
```

`--pr` is deprecated and ignored, so a workflow that passes it still works. `release:prep` links
each fragment to its pull request instead.

Changelogs and fragments are read as they are in the last revision, so the result doesn't depend on
what is checked out. Only the fragments the diff adds or changes are parsed. They are compared with
the first revision. `A..B` compares `A` with `B`, and `A...B` compares their merge base with `B`.
One revision is compared with the working tree, as `git diff` does.

A changelog that doesn't parse at the first revision counts as an empty Unreleased, so a pull request
that fixes it still has an entry. Each of its entries is then new, so the fix needs `skip-changelog`.

### Run it before pushing

Without arguments it checks everything since the merge base with `origin/main`, including uncommitted
and untracked files, and parses every changelog and fragment:

```shell
vendor/bin/otel changelog:check
```

### Skip the check

A change that doesn't affect users needs no entry. A maintainer can skip the check by adding the
`skip-changelog` label to the pull request, which the workflow tests in its `if:`. The same label
lets through a deliberate correction to `CHANGELOG.md`, such as a typo in an entry.

| Option | Meaning |
|---|---|
| `--path` | Monorepo checkout (default: working directory) |
| `--pr` | Deprecated and ignored |

## Prepare a release

`release:prep` picks the next version of each package from its `CHANGELOG.md`, and prepares the
checkout for tagging. Run it before `release:run`, so the tag carries the dated changelog.

```shell
vendor/bin/otel release:prep --dry-run
vendor/bin/otel release:prep --set=open-telemetry/sdk=2.0.0
```

| Option | Meaning |
|---|---|
| `--path` | Monorepo checkout (default: working directory) |
| `--branch` | Upstream branch the checkout must include (default: `main`) |
| `--token` | GitHub token (default: `GITHUB_TOKEN`, optional) |
| `--filter` | Only packages whose prefix matches |
| `--dry-run` | Report the suggestions without writing anything |
| `--date` | Release date as `YYYY-MM-DD` (default: today) |
| `--set=<package>=<version\|skip>` | Release a package as this version, or not at all, without prompting. Repeatable. The package is the composer name or the split repository name. |
| `--format` | `text` (default), `markdown` for a pull request description, `json`, or `dashboard` for an issue body |
| `--tracker` | With `--format=dashboard`, the `<org>/<project>` whose issue tracker holds the dashboard (default: the monorepo) |
| `-n`, `--no-interaction` | Accept every suggestion without prompting |

For each package with a `CHANGELOG.md`, it prints the latest release, the suggestion and the reason,
and lists any breaking entries. Then it asks for the version: blank accepts the suggestion, `skip`
skips, and a typed version overrides it. A forced major warns when Unreleased records no breaking
changes. With `--format=markdown`, references such as `[#12]` in those entries are made links, as
for the dashboard below.

A package with changes gets no suggestion when its latest tag is a pre-release or can't be parsed.
These are listed after the table. Choose a version at the prompt or with `--set`. After `1.0.0-RC1`,
that is the next pre-release, `1.0.0-RC2`, or the final `1.0.0`. A first pre-release is set the same
way, as in `--set=open-telemetry/sdk-configuration=1.0.0-RC1`.

The checkout needs `composer install` even for `--dry-run`, as the `#[PackageDependency]` attributes
are read through its autoloader. A checkout with no root `composer.json`, or one without `extra.spi`,
such as contrib, has no attributes to read, so it needs no install. Only the latest-release lookups
go to GitHub.

### Start from an up-to-date checkout

A checkout behind the upstream branch would date each release without the changelog entries it is
missing. Those entries would stay under the new `## Unreleased`, and the tag would not carry them. So
before reading anything, `release:prep` looks up the tip of `--branch` on GitHub and checks that the
checkout's `HEAD` includes it. Commits on top of the branch and uncommitted changes are fine, since
they are the prep. `--dry-run` warns instead of failing.

The tip is looked up on GitHub rather than through a local remote, because `origin` may be a fork.
When the check fails, fetch the branch from the upstream repository and rebase onto it:

```shell
git fetch https://github.com/open-telemetry/opentelemetry-php main
git rebase FETCH_HEAD
```

### What release:prep changes

For each package released, it:

- writes its [changelog fragments](#write-a-changelog-fragment) into `## Unreleased` and deletes
  them, as described [below](#compile-changelog-fragments)
- renames `## Unreleased` to `## X.Y.Z - YYYY-MM-DD`, and adds an empty `## Unreleased` above it
- moves its `dev-main` branch alias to the new version's line, such as `1.10.x-dev` to `1.11.x-dev`,
  unless the alias already covers it (`1.x-dev` covers 1.11.0)

The version is a decision, so an alias ahead of it is lowered rather than kept: sdk-configuration at
`1.0.x-dev`, released as 0.10.0, becomes `0.10.x-dev`. A lowered alias is printed as a warning.

Then it sets the root `composer.json` `replace` entry of every split package to that package's alias,
whether or not it is released this round. Inside the monorepo, composer resolves a split package to
its `replace` entry, so that is the version a `#[PackageDependency]` is checked against at runtime.
Entries with no split are left alone. Only the values are rewritten, so the rest of each file is
untouched. A checkout with no root `composer.json` has no `replace` to update.

A skipped package keeps its changelog, fragments and alias, and is reported as "skipped by --set".
`--dry-run` reports every change without writing it.

### Compile changelog fragments

A package's fragments count towards its suggested version, as if their entries were already under
Unreleased. A package with fragments but no `CHANGELOG.md` is an error, as they would never be
released.

When it writes, `release:prep` finds the pull request that added each fragment:

1. It takes the newest commit on the branch's first-parent history that added the file. For a
   branch merged with a merge commit, that is the merge. A fragment name used again after a
   release deleted it is matched to its new pull request, or to none until it is committed.
2. It asks GitHub which merged pull requests brought that commit in. When there are several, the
   one a commit subject ends with, as in `(#N)`, is used, otherwise the first. A subject alone is
   not trusted, as a backport or revert names another pull request.
3. A fragment with no pull request, or not committed yet, is written without a link.

Each entry gets a link before its final full stop, so `- A fix.` becomes `- A fix ([#12]).`, and
`CHANGELOG.md` gets the matching `[#12]: https://...` definition. When `[#12]` is already defined
as something else, such as a pull request of another repository, the link is written inline
instead. An entry that already links to its pull request is left as it is. Entries go in after those already under Unreleased, in the order
their pull requests merged, with uncommitted fragments last. A section missing from Unreleased is
added in the order of the table above.

The report lists each fragment and its pull request, and the deleted fragments are listed with the
changed files. Every pull request is found before any package is written, so a failed lookup
changes nothing. Finding the commits needs the full history, so a shallow clone with fragments
fails. A fragment that cannot be deleted fails its package, and leaves its `CHANGELOG.md`, alias
and fragments as they were, so the next run does not release it twice. Fragments are deleted, so
a `.changelog` directory or fragment that links outside the checkout is an error.
`--dry-run` reads no history and asks GitHub nothing, so it works in a shallow clone.

### Tag order and constraint warnings

Packages in a monorepo depend on each other's new versions. Once the versions are chosen,
`release:prep` checks the constraints between the packages being released: `require` and `conflict`
in each `composer.json`, and the `#[PackageDependency]` attributes on the service providers each
registers.

- It prints the order to tag the packages in. A package that needs another's new version (sdk
  `^1.16` needs api `1.11`, say) comes after it. The packages that need no other's new version
  follow, in `.gitsplit.yml` order.
- When a `require` or `#[PackageDependency]` excludes another package's new version, or a `conflict`
  matches it, it names the package. This is how a forced major shows up: the dependents that need
  their constraint widened.

Packages outside the run, such as the contrib packages that require the SDK, are not checked.

### Packages versioned from a file

Two generated packages take their version from a file the generator writes, not from their
changelog sections. Each is released only when that version is newer than its latest tag.

- `open-telemetry/sem-conv` takes the semantic conventions version from `src/SemConv/VERSION`.
- `open-telemetry/gen-otlp-protobuf` mirrors `proto/otel/VERSION` exactly, patch included, so proto
  `v1.11.1` is package `1.11.1`.

### Read the suggestions as JSON

With `--format=json`, stdout holds one JSON object and nothing else. The table, prompts, messages and
errors go to stderr. The object is printed however the prep ends.

```json
{
    "packages": [
        {"package": "open-telemetry/api", "repository": "opentelemetry-php/api", "latest": "1.10.1", "version": "1.11.0", "reason": "new features", "warnings": [], "undecided": false, "changes": {"Added": ["A new thing ([#12])."]}},
        {"package": "open-telemetry/sdk", "repository": "opentelemetry-php/sdk", "latest": "1.15.0", "version": "1.16.0", "reason": "breaking changes recorded", "warnings": ["Dropped X."], "undecided": false, "changes": {"Breaking changes": ["Dropped X."], "Fixed": ["A bug."]}},
        {"package": "open-telemetry/context", "repository": "opentelemetry-php/context", "latest": "1.4.0", "version": null, "reason": "no unreleased changes", "warnings": [], "undecided": false, "changes": {}}
    ],
    "order": ["open-telemetry/api", "open-telemetry/sdk"],
    "constraint_warnings": [],
    "release": true,
    "completed": true,
    "markdown": "| Package | Latest | Suggested | Reason |\n..."
}
```

- `version` is null for a package that is not released.
- `undecided` is true for a package with changes that got no suggestion and no version. Without
  interaction it is not released, and the run still succeeds, so check for it before tagging.
- `changes` holds the Unreleased entries by section, breaking changes first, as written in the
  changelog. It is empty for a package with no entries or no `CHANGELOG.md`.
- `order` lists every package to be released, in the order to tag them.
- `release` is true when anything is to be released.
- `completed` is false, and the exit status non-zero, when the prep failed. The reason is on stderr.
  `packages` and `order` are empty if it failed before the packages were assessed.
- `markdown` is the report `--format=markdown` prints: the table, warnings, tag order and changes.
  It is empty when the prep failed.

```shell
vendor/bin/otel release:prep -n --dry-run --format=json | jq '[.packages[].warnings[]] | length'
```

### Render a release dashboard issue

A pinned issue can show what the next release would hold, kept current by a workflow on each push to
the branch. `--format=dashboard` prints its body in markdown. It needs `--dry-run`, as it reports what
would be released rather than preparing it.

The body has:

- a line naming the monorepo, and saying a workflow rewrites the issue
- how many packages would be released, from which commit
- a table of the packages with changes: latest release, next version and a count of entries per
  section. Each package links to its `CHANGELOG.md` at the commit, and each latest release to its
  GitHub release.
- the tag order, and the packages with no changes or no `CHANGELOG.md`
- each package warning, such as a breaking entry, cut to its first sentence
- the constraint warnings, and the packages with no suggestion
- each package's entries, collapsed under `<details>`

References such as `[#12]` are made inline links, since the definitions at the foot of the changelog
don't come with the entries. A pull request or issue of the repository whose tracker holds the
issue becomes a bare `#12`, which GitHub links itself there. That is the monorepo, unless
`--tracker=<org>/<project>` names another. Contrib has issues turned off, so its dashboard is in
core's tracker:

```shell
vendor/bin/otel release:prep -n --dry-run --format=dashboard --tracker=open-telemetry/opentelemetry-php
```

If the body would be over the 65,536 characters an issue
holds, the entries are left out.

stdout holds the body and nothing else, and nothing at all when the prep fails. So a workflow can
replace the issue body only when the command succeeds, and never with a partial one.

```shell
vendor/bin/otel release:prep -n --dry-run --format=dashboard > body.md
gh issue edit "$ISSUE" --body-file body.md
```

## Open a release pull request from CI

`release:pr` runs `release:prep` on a checkout of main and opens a pull request with the result,
from the branch `otelbot/release`. If that pull request is open, it is rebuilt instead. A rebuild
starts again from main and replaces the branch, so the pull request never conflicts with main.

`release:pr:stale` marks the pull request once main has moved past the commit it was built on.
Nothing rebuilds the pull request when main moves.

`release:pr:check` fails while the pull request is not ready to merge, for a required check.

The commands work on the release pull request of core or contrib, named with `--repository`.
Only pull requests opened by `otelbot-php[bot]` from `otelbot/release` count. More than one open is
an error.

### What release:pr does

1. Reads the overrides from the open pull request's description, if there is one.
2. Runs `release:prep` once, without interaction, with `--format=json`, `--date` and one `--set`
   per override. It prepares the changelogs, and its `markdown` report goes in the description.
3. Closes the pull request and deletes its branch when there is nothing to release.
4. Commits the changes as `otelbot-php[bot]`, as `Release <date>` with one line per package in tag
   order, and the trailers below.
5. Writes the description, and updates it if the pull request is open.
6. Pushes to `otelbot/release`, with a lease on the branch as fetched. A push that would change
   nothing is skipped: the branch is built on the same commit of main, with the same content and
   the same trailers.
7. Opens the pull request, if none was open.

The checkout at `--path` is changed and committed, so use a fresh one. The date defaults to today in
UTC. With fragments, it needs the full history, to [find their pull requests](#compile-changelog-fragments),
so check out with `fetch-depth: 0`.

```shell
vendor/bin/otel release:pr --repository=open-telemetry/opentelemetry-php
```

The description is updated before the push. A check that runs on the new commit then reads the new
description. If the description was edited while the command ran, it fails without pushing. The
edit starts a run of its own. If the push fails, the old description is put back, as the branch is
unchanged.

If main moved while the command ran, the new description starts with the stale note, as
[release:pr:stale](#mark-the-pull-request-stale) may have run for that push and seen the old build.

The description ends with what happens on merge. By default, that is to tag the packages by hand
with [release:run](#tag-a-release). Pass `--tags-on-merge` when the monorepo's split workflow tags
them itself once a maintainer approves.

### Record the build in the commit

The commit message ends with trailers that record what the commit was built from:

```text
Release 2026-11-14

open-telemetry/sdk 2.0.0
open-telemetry/api 1.11.0

Built-On: 841cc9a1b2c3d4e5f60718293a4b5c6d7e8f9012
Breaking-Changes: 646ae93db4df7370
Override: sdk=2.0.0
```

`Built-On` is the commit of main. `Breaking-Changes` is the hash of the warnings, and is left out
when there are none. There is one `Override` per line of the overrides block.

Workflows read these rather than the description, as anyone with write access can edit it, and a
queued run's copy of it is out of date. A rebase or Update branch keeps the message but not the
parent, so `Built-On` then names a commit that is not the parent.

### Change a version with the overrides block

The description ends with a block of overrides, one `<package>=<version|skip>` per line. The package
is the composer name or the split repository name. Each line goes to `release:prep` as a `--set`
value.

````markdown
```overrides
sdk=1.16.0
open-telemetry/exporter-zipkin=skip
```
````

The description is untrusted text, so each line must match a strict pattern before it is used, and
it is passed as an argument, never through a shell. An invalid line fails the run and is named.

A workflow that runs on edits to the description passes `--rebuild-only`. The command then does
nothing unless the pull request is open and its head commit was not built with the overrides in its
description, or not on the tip of main. It reads the description when it runs, not as the edit left
it, so a run that was queued behind another edit still builds the latest overrides. Main is checked
too because a run queued behind it, such as a tick on the dashboard, may have been dropped. A head
without trailers, or whose parent is not the commit `Built-On` names, as after a rebase or a merge,
is rebuilt. Pass `--sender`
with the login of the user who made the edit or asked for the rebuild. They need write or admin
access to the monorepo.

```shell
vendor/bin/otel release:pr --repository=open-telemetry/opentelemetry-php \
  --rebuild-only --sender="$SENDER"
```

### Approve breaking changes

When a package has warnings, such as breaking entries or a new major version, or a constraint
between packages breaks, the description asks for a tick:

```markdown
- [ ] I have read the breaking changes
<!-- breaking: 646ae93db4df7370 -->
```

The marker is a hash of the warnings, the same as the `Breaking-Changes` trailer. A rebuild keeps
the tick while the hash is the same, and clears it when the warnings change. A tick typed by hand
counts too, such as `* [X]` or extra spaces, as GitHub renders those as ticked.

`release:pr:check` requires the tick. Deleting the box or the marker approves nothing.

### Check the pull request before merge

`release:pr:check` takes the pull request's number and its head commit, as the event gives them.
It reads the head commit's trailers and the description as it is when the check runs. A re-run of a
workflow repeats the event, so the event's copy of the description may be out of date. It fails,
naming each problem, when:

- the head commit has no trailers, or malformed ones.
- the commit's only parent is not the tip of main, or `Built-On` doesn't name it. A merge of main,
  a rebase and a release built before main moved all fail.
- the overrides block in the description is not the `Override` trailers, compared as `release:pr`
  reads the block. An edit whose rebuild is queued or failed fails until a rebuild succeeds.
- there is a `Breaking-Changes` trailer, and the description has no ticked box with the marker for
  that hash.

```shell
vendor/bin/otel release:pr:check --repository=open-telemetry/opentelemetry-php \
  --number="$NUMBER" --head="$HEAD_SHA"
```

The check edits nothing, so a token that can read the pull request is enough. Run it on edits to
the description as well as on pushes, so a tick or an override edit is judged again.

### Mark the pull request stale

`release:pr:stale` compares the parent of the pull request's head commit with the tip of main. When
they differ, it adds a note to the top of the description, ending in `<!-- stale -->`. A rebuild
replaces the description, so the note goes with it.

```shell
vendor/bin/otel release:pr:stale --repository=open-telemetry/opentelemetry-php
```

The note is an edit to the description, so it starts any workflow that runs on edits. In core, that
reruns the approval check. `release:pr` does not count the note as an edit made during its run.

Just before it writes the note, the command reads the description again. If it changed since the
pull request was listed, such as by a rebuild, it is left alone.

### Tokens and permissions

The commands take the token in `GITHUB_TOKEN` or `--token`. For `release:pr` and
`release:pr:stale` it authors the pull request, the commit push and the edits, so use a GitHub App
installation token where edits must start workflows. Edits made with a workflow's own
`GITHUB_TOKEN` start none. `release:pr:check` only reads, so a workflow's own `GITHUB_TOKEN` will do.

| Command | Permissions on the monorepo |
|---|---|
| `release:pr` | Contents: write, Pull requests: write |
| `release:pr:stale` | Contents: read, Pull requests: write |
| `release:pr:check` | Contents: read, Pull requests: read |

The same token goes to `release:prep`, which reads the latest release of each split repository. Those
reads are public. The push sends the token in a header, never in the URL, so it does not appear in
git's errors. It replaces any header `actions/checkout` left in the checkout's git config.

## Tag a release

`release:run` tags each package that has changed since its latest release, and creates a GitHub
release with notes from its `CHANGELOG.md`. Merge the `release:prep` pull request first.

```shell
bin/otel release:run --path=../opentelemetry-php --dry-run
```

| Option | Meaning |
|---|---|
| `--path` | Monorepo checkout at the commit being released, with `composer install` run. Required. |
| `--token` | GitHub token (default: `GITHUB_TOKEN`). Required. |
| `--branch` | Branch to tag from (default: `main`) |
| `--sha` | Monorepo commit to release, which must be on `--branch` (default: the tip of `--branch`) |
| `--repo` | `core` or `contrib` (default: the one `--path` is a checkout of) |
| `--filter` | Only packages whose prefix matches |
| `--dry-run` | Make no changes |
| `--format` | `text` (default) or `json` |
| `-n`, `--no-interaction` | Release without asking |
| `-v`, `-vv`, `-vvv` | More output |

Each package's version is the newest dated section of its `CHANGELOG.md`, when that is newer than its
latest release. The release notes are the body of that section, followed by a compare link. A package
with changes must have a `CHANGELOG.md` with a section for the version released. Otherwise the run
stops, or warns with `--dry-run`.

A package's latest release is its highest version, pre-releases included. A version Composer treats
as less than stable, such as `1.0.0-RC1` or `2.0.0-beta.1`, is released as a GitHub pre-release and is
never marked latest, so the latest badge stays on the last stable release.

Packages are tagged in the order `release:prep` prints, and the order is printed. When the
checkout's branch alias of a released package does not cover the version tagged, the run ends with a
reminder to run [update:branch-alias](#update-branch-aliases). After a prepared release there is no
reminder, as `release:prep` moved the aliases.

### Prepare the checkout

The packages, their commits, their changelogs and their tag order are all read from the checkout.
The run stops before any GitHub call when `--path`:

- is missing, is not a directory, or is not a checkout of the repo being released
- is a shallow clone, as each package's commits are read back to its latest release
- has uncommitted changes to tracked files
- has untracked files in a package's directory, such as a new `CHANGELOG.md`, which would be read as
  if they were in the release
- has no `vendor/`

The checkout's `HEAD` must be the commit being released:

- Without `--sha`, that is the tip of `--branch` when the run starts, so pull first.
- With `--sha`, the commit must be on `--branch` on GitHub, and the checkout must have the tip of
  `--branch`, so fetch first.

With `--dry-run` these checks warn instead, except for a shallow clone. `actions/checkout` makes a
shallow clone unless told not to:

```yaml
- uses: actions/checkout@v5
  with:
    fetch-depth: 0
```

### How the split commit is found

gitsplit rewrites every commit it pushes to a split repository, so the split commit to tag is found by
content. For each package with changes, the run reads the tree of the package's directory in the
commit being released. Then it walks the split's `--branch` history, back to the latest release, for
the commit with the same tree. That commit is tagged.

The same tree means the split's `CHANGELOG.md` is the checkout's. The run also checks that the
split's commits since its latest release match the monorepo's, so nothing is released that was pushed
to the split directly.

Nothing reads the moving branch tip after the run starts. A merge during the run is neither tagged
nor a reason to stop.

gitsplit updates the split repositories some time after a merge. If no split commit matches yet, the
run stops: wait for gitsplit and run it again. A rerun with the same `--sha` skips the packages
already tagged, as their latest release is then their changelog version. With `--dry-run`, it warns
instead.

### Release interactively

For each package with changes, the run lists the changes and the latest release, then asks:

- the version. Blank accepts the version in its `CHANGELOG.md`, and `skip` skips the package.
- whether the release should be marked latest. This isn't asked for a pre-release, which can't be.
- whether it should be a draft, so you can edit the notes before publishing

A failed release request stops the run, as later packages may need that one.

### Release without asking, as in CI

With `--no-interaction`, nothing is asked and nothing unexpected is let through:

- Each package with changes is released as its newest dated changelog version, as the latest release
  unless it is a pre-release, and not as a draft.
- A package with changes but no dated section newer than its latest release is skipped, and named,
  before its split is checked.
- A package with changes but no `CHANGELOG.md` stops the run before anything is tagged.
- Commits in a split that are not upstream stop the run before anything is tagged, as does a failed
  compare with the split.
- A `--branch` other than `main` is refused before any GitHub call. A backport must not take the
  latest badge, and its versions are checked against each split's latest release, which is main's.
  Run it interactively.

### Read the result as JSON

With `--format=json`, stdout holds one JSON object and nothing else. Progress, prompts, messages and
errors go to stderr. The object is printed however the run ends, so a workflow can always parse it.

```json
{
    "dry_run": false,
    "sha": "4f1c2e9",
    "releases": [
        {"repository": "opentelemetry-php/api", "version": "1.11.0", "target": "9b0d7a1", "latest": true, "prerelease": false, "draft": false, "url": "https://github.com/opentelemetry-php/api/releases/tag/1.11.0"}
    ],
    "skipped": [
        {"repository": "opentelemetry-php/context", "reason": "no CHANGELOG.md section newer than 1.4.0"}
    ],
    "problems": [],
    "completed": true
}
```

- `releases` are in the order they were made. With `--dry-run` they are the releases that would be
  made, and `url` is null.
- `target` is the split commit tagged. In a dry run that found no split commit, it is the branch.
- `skipped` holds the packages with changes that were not released, and why.
- `problems` holds what made the release unsafe, such as a split that gitsplit hasn't pushed yet or
  commits in a split that are not upstream. A real run stops at the first. A dry run carries on past
  each one and still reports `completed`, so check `problems` before trusting its `releases`.
- `completed` is false, and the exit status non-zero, when the run failed, a failed request included.
  `releases` then holds those made before it. The reason is on stderr.
- `sha` is null when the run failed before choosing the commit, on the checkout say.

```shell
bin/otel release:run -n --path=../opentelemetry-php --sha="$SHA" --format=json | jq -r '.releases[].url'
```

## Update branch aliases

Each package declares a [composer branch alias](https://getcomposer.org/doc/articles/aliases.md) in
its `composer.json`, which tells composer what version line the development branch belongs to:

```json
{
    "extra": {
        "branch-alias": {
            "dev-main": "1.10.x-dev"
        }
    }
}
```

Composer only applies a branch alias to a dev branch. A tag takes its version from the tag, and
ignores the alias committed in it. So aliases go stale after tagging, and are updated afterwards.
`release:prep` sets the aliases of the packages it prepares, so after a prepared release there is
usually nothing left to update.

`update:branch-alias` updates the packages in the checkout's own `.gitsplit.yml`, so it only touches
the monorepo you run it in:

```shell
cd opentelemetry-php
vendor/bin/otel update:branch-alias --dry-run
```

| Option | Meaning |
|---|---|
| `--path` | Monorepo checkout (default: working directory) |
| `--token` | GitHub token (default: `GITHUB_TOKEN`, optional) |
| `--branch` | Branch the alias applies to (default: `main`, the `dev-main` alias) |
| `--filter` | Only packages whose prefix matches |
| `--dry-run` | Report what would change, without writing anything |

For each package it finds the latest release of the split repository and works out the alias for it,
such as `1.10.x-dev` for `1.10.0`. Then it rewrites that one value in the package's `composer.json`,
leaving the rest of the file untouched.

These are reported but never changed:

- a package whose alias already covers the latest release, such as `1.x-dev` for `1.11.1`.
  gen-otlp-protobuf and sem-conv are versioned from upstream releases, so a minor-line alias
  would go stale on every regeneration.
- a package with no `branch-alias`, as most contrib packages are
- a package whose alias is ahead of its releases, such as `1.0.x-dev` with a latest release of
  `0.0.5`. That alias is aspirational rather than stale, and lowering it would break constraints that
  resolve against the branch.
- a package whose alias cannot be safely found in the raw file

Review the changes with `git diff`, and open a pull request against the monorepo.

## Check SPI package dependencies

[tbachert/spi](https://github.com/Nevay/spi) only loads a service provider when the packages named in
its `#[PackageDependency]` attributes are installed at a matching version. Its
`composer spi:show-outdated-package-dependencies` checks each constraint against the latest release on
Packagist. In a monorepo that fails during a release: a provider that needs a split package's next
version cannot say so until that version is tagged.

`packages:spi:check` replaces it in a monorepo. For each `#[PackageDependency]` on a split package, it
checks the constraint against the package's `dev-main` alias, which `release:prep` sets to the version
about to be released. It also checks the root `replace` entry that satisfies it at runtime. A
constraint the latest release doesn't meet is fine, as long as the alias does. Dependencies on other
packages are passed to `composer spi:show-outdated-package-dependencies`, with the split packages
ignored.

```shell
cd opentelemetry-php
vendor/bin/otel packages:spi:check
```

| Option | Meaning |
|---|---|
| `--path` | Monorepo checkout (default: working directory) |

The checkout needs `composer install`, as the attributes are read by a script run under its own PHP
and autoloader. It prints a row per attribute. It exits non-zero when:

- an alias or `replace` entry does not satisfy a constraint
- a provider registered in `extra.spi` does not load
- the outdated check fails

## Write the package badges

Each split package's README shows a CI badge and, where its coverage is measured, a Codecov badge. The
split repositories publish the same README, so the badges link to the monorepo, named by
`.gitsplit.yml`'s `project_url`. The root README has a table of every package with its badges.

`packages:badges` writes both between markers:

```markdown
<!-- package-badges:start -->
<!-- package-badges:end -->
```

in each package's `README.md`, and

```markdown
<!-- package-table:start -->
<!-- package-table:end -->
```

in the root `README.md`. A package is a `.gitsplit.yml` split with a `composer.json`, unless that sets
`extra.ci.skip`. Its name is its prefix without a leading `src/`.

Codecov tells the packages apart in one of two ways, chosen with `--coverage`:

- `flag`: each package's tests upload on their own, with the package's name as the flag. A package
  with its own `phpunit.xml.dist` gets a coverage badge.
- `component`: one upload, divided by path into the components in `codecov.yml`. A package gets a
  coverage badge when a component has its prefix followed by `/**` as a path. A component that
  matches no package fails the command.

```yaml
component_management:
  individual_components:
    - component_id: sdk
      paths:
        - "src/SDK/**"
```

```shell
cd opentelemetry-php-contrib
vendor/bin/otel packages:badges --workflow='project-{slug}.yml' --write

cd opentelemetry-php
vendor/bin/otel packages:badges --coverage=component --check
```

| Option | Meaning |
|---|---|
| `--path` | Monorepo checkout (default: working directory) |
| `--workflow` | The workflow file the CI badge shows (default: `php.yml`). `{slug}` is the package's name in lower case, with `/` as `-` |
| `--coverage` | `flag` (default) or `component` |
| `--write` | Write the badges and the table between the markers |
| `--check` | Fail if the text between the markers is out of date |

Without `--write` or `--check`, it lists the packages and how their coverage is measured. `--write`
and `--check` fail, and write nothing, when:

- a package or the root has no `README.md`
- a package's `composer.json` doesn't parse
- a README has no markers, or they aren't a pair
- a `codecov.yml` component matches no package, or two match the same one

## Check PHP version support

A project can support a PHP version until a number of months after its security support ends, 12 by
default. `php:support` and `php:support:issues` apply that rule to a checkout. The dates come from
[php.net](https://www.php.net/releases/states.php).

The minimum PHP version is the lowest one the `php` requirement of `composer.json` allows. The tested
versions are every `php-version` list in the `strategy.matrix` of a workflow. `include` entries are
not counted, so a version that CI only tries as experimental is not yet supported. A version such as
`8.2.1` counts as its branch, and a pre-release such as `8.5.0-dev` does not count. Quote the versions
in the workflow: YAML reads an unquoted `8.10` as the number 8.1, so the commands refuse a version
that is not quoted.

A released PHP version from the minimum up is supported when CI tests it. Two things are to be done:

- The minimum is to be dropped once its support ends within the notice period, even if CI no longer tests it.
- A released version that CI does not test, and whose support has not ended, is to be added.

Both commands take these options:

| Option | Meaning |
|---|---|
| `--path` | Project checkout (default: working directory) |
| `--workflow` | Workflow with the tested PHP versions, relative to `--path` (default: `.github/workflows/php.yml`) |
| `--months` | Months a version is supported after its security support ends, 1 to 1200 (default: `12`) |
| `--notice-days` | Days before the end of support to ask for dropping the minimum, 1 to 36500 (default: `60`) |
| `--date` | The date to evaluate, as `YYYY-MM-DD` (default: today) |

### Write the supported versions into the docs

```shell
cd opentelemetry-php
vendor/bin/otel php:support
vendor/bin/otel php:support --write --file=README.md --file=docs/versioning.md
```

It prints each version with its dates, whether CI tests it, and what is to be done. With `--write` it
also writes text between markers in the `--file` files:

```markdown
<!-- php-support-badges:start -->
<!-- php-support-badges:end -->
```

| Block | Text |
|---|---|
| `php-support-badges` | A badge per supported version |
| `php-support-summary` | The lowest supported version, and the date it is supported until |
| `php-support-table` | A table of the supported versions and their dates |

A file needs at least one block, and each block needs its start and end marker once, in that order, so
do not show the marker syntax in a file that has the blocks. Line endings are kept. Every file is updated before any is written, so a file that cannot be read or has
bad markers leaves the others alone.

| Option | Meaning |
|---|---|
| `--file` | File with markers, relative to `--path`. Repeatable (default: `README.md`) |
| `--write` | Write the text between the markers |
| `--check` | Write nothing, and exit non-zero when the text is out of date |
| `--policy-link` | Where the badges and the summary link to, relative to `--path` (default: `docs/versioning.md#php-version-support`). The link is made relative to each file. |

### Open issues to drop or add a version

```shell
export GITHUB_TOKEN=<token with issues: write>
vendor/bin/otel php:support:issues --repo=open-telemetry/opentelemetry-php --dry-run
```

For each version to drop or add, it opens an issue written as a Markdown template: `drop.md` or
`add.md` in `--templates`. Every template is read before any issue is opened. A template has front
matter with a `title` and its `labels`, then the body:

```markdown
---
title: "Drop support for PHP {{ version }} (support ends {{ supported_until }})"
labels: [php-version-support]
---
PHP {{ version }} stopped receiving security fixes on {{ security_support_end }}.

- [ ] Raise `require.php` in `composer.json`
```

The placeholders are `{{ version }}`, `{{ released }}`, `{{ security_support_end }}` and
`{{ supported_until }}`. Any other name is an error. The labels are created when they do not exist, and a
label that GitHub rejects is an error. A label cannot contain a comma.

The first label is used to find the issues that exist, which are listed once per run. An issue with the
same title, open or closed, is not opened again, so it is safe to run on a schedule.

| Option | Meaning |
|---|---|
| `--repo` | Repository to open the issues in, as `owner/name` (default: `GITHUB_REPOSITORY`) |
| `--token` | GitHub token (default: `GITHUB_TOKEN`). Needed unless `--dry-run` |
| `--templates` | Directory with `drop.md` and `add.md`, relative to `--path` (default: `.github/php-version-support`) |
| `--dry-run` | Print the issues without contacting GitHub |

## Validate each package's composer.json

`packages:composer:validate` runs `composer validate` on the `composer.json` of each package in
`.gitsplit.yml`, from the package's directory, and prints composer's output for any that fail. It runs
on the working directory.

```shell
cd opentelemetry-php
vendor/bin/otel packages:composer:validate
```

## List the latest releases

`release:list` prints a table of each split repository and its latest release.

```shell
vendor/bin/otel release:list --stable
```

| Option | Meaning |
|---|---|
| `--path` | Monorepo checkout (default: working directory) |
| `--token` | GitHub token (default: `GITHUB_TOKEN`, optional) |
| `--stable` | Only packages with a 1.0 release |
| `--unstable` | Only packages without a 1.0 release |

## Release the PECL extension

The opentelemetry extension is released to PECL from
[opentelemetry-php-instrumentation](https://github.com/open-telemetry/opentelemetry-php-instrumentation).
`release:pecl` writes the new `package.xml`, and `tag:pecl` tags the release.

`release:pecl` reads `ext/package.xml` and the commits since the latest release from a checkout. It
asks for the new version and its stability. Then it moves the current release into `<changelog>`, and
prints the updated XML.

It fails on a shallow clone, whose history may not reach the latest release. It also fails unless the
checkout is at the tip of `main` on GitHub.

```shell
bin/otel release:pecl --path=../opentelemetry-php-instrumentation
```

| Option | Meaning |
|---|---|
| `--path` | opentelemetry-php-instrumentation checkout, at the tip of `main` (default: working directory) |
| `--force` | Add a new version even with no changes |

Then:

1. Paste the XML into `ext/package.xml`, and check it in an editor for formatting and invalid XML.
2. Set `PHP_OPENTELEMETRY_VERSION` in `php_opentelemetry.h` to the new version.
3. Open a pull request with both files, and merge it once approved.
4. Tag the release with `bin/otel tag:pecl`. It asks for the tag, and tags the tip of `--branch`
   (default: `main`). It needs a [token](#create-a-github-token), and takes `--dry-run`.
5. Wait for the workflow to finish. It creates a draft release. Check it, then publish it.
6. Download and unzip the `opentelemetry-pecl` artifact from the release, which holds
   `opentelemetry-<version>.tar.gz`.
7. Upload `opentelemetry-<version>.tar.gz` at https://pecl.php.net/release-upload.php.
8. Check that it installs with `pecl install opentelemetry`.

## Develop dev-tools

The checks run in Docker, through the `Makefile`:

```shell
make install     # composer install
make all-checks  # style, phan, psalm, phpstan and the tests
make test        # unit and integration tests
make bash        # a shell in the PHP container
```

Psalm records existing issues in `psalm-baseline.xml`, so only new ones fail. After fixing one, drop
it from the baseline with `vendor-bin/psalm/vendor/bin/psalm --update-baseline`.
