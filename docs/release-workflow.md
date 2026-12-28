# Release workflow

One milestone = one release. Versions follow
[Semantic Versioning](https://semver.org/) and the changelog follows
[Keep a Changelog](https://keepachangelog.com/). Tags are `vX.Y.Z`.

Everything is written in **English**, including release notes.

## 1. Release gate

A release is ready when the milestone has **no open issues**:

```bash
gh api repos/{owner}/{repo}/milestones --jq '.[] | select(.title=="vX.Y.Z") | {title, open_issues, closed_issues}'
```

- Open issues that will not make it: move them to the next milestone
  (`gh issue edit <N> --milestone vX.Y.(Z+1)`).
- The default branch must have a green `ci-ok`.

## 2. Choose the version

| Change | Bump |
|---|---|
| Bug fixes only | patch (`1.2.3` → `1.2.4`) |
| New, backward compatible features | minor (`1.2.3` → `1.3.0`) |
| Breaking changes | major (`1.2.3` → `2.0.0`) |

From `1.0.0`, [What a minor release can change](../README.md#what-a-minor-release-can-change)
lists changes that do not need a major release.

Before `1.0.0`, breaking changes bump the minor version. The milestone title
already holds the planned version. Change the milestone title if the plan changed.

## 3. Prepare the CHANGELOG (pull request)

```bash
git switch -c chore/release-vX.Y.Z
```

In `CHANGELOG.md`:

- Rename `## [Unreleased]` to `## [X.Y.Z] - YYYY-MM-DD`.
- Add a fresh empty `## [Unreleased]` above it.
- Group entries under Added, Changed, Deprecated, Removed, Fixed, Security.
- Update the compare links at the bottom, if the file has them.
- Bump the version in files that carry it (`composer.json` does not need it, but
  `package.json`, `version.go`, extension headers do). See `AGENTS.md`.
- Set `V=X.Y.Z` in the prebuilt binary example of `README.md`. Set the tag `vX.Y.Z` in the
  `curl` URL of the "PIE" section of `README.md`. The tag does not exist yet; this is correct.
  `tests/Unit/InstallCommandsTest` fails until both match the CHANGELOG. The mirror README needs
  no change: `tools/build-ext-mirror.sh` takes its tag from `PHP_LADYBUG_VERSION`.

Open a PR titled `chore: release vX.Y.Z`, wait for `ci-ok`, squash merge.

### Manual macOS check

CI covers Linux only. Before you tag, run these commands on a Mac (arm64), on the commit that
you will tag:

```bash
composer install
make liblbug
composer test:unit
composer test:ffi
make ext
make test-ext
make ext-test
make ext-asan
make test-asan
```

All commands must pass. AddressSanitizer cannot run on Linux with a distribution PHP (see the
`Makefile`), so this is the only AddressSanitizer run. Run `make ext` afterwards to get an
uninstrumented extension back.

## 4. Tag

Tag the merge commit on the default branch with an **annotated** tag:

```bash
git switch <default-branch> && git pull --ff-only
git tag -a vX.Y.Z -m "Release vX.Y.Z"
git push origin vX.Y.Z
```

## 5. GitHub Release

Pushing the tag starts `.github/workflows/release.yaml`. GitHub runs the workflow
file from the **tagged commit**, so the release PR with the `## [X.Y.Z]` section
must be **merged before** you tag.

Tag only when the CI run on the default branch for that commit is green. The tag without `v`
must be equal to `PHP_LADYBUG_VERSION` in `ext/php_ladybug.h` (also for a pre-release such as
`X.Y.Z-rc.1`), or every build fails.

The workflow builds the static prebuilt binaries (5 PHP versions x 2 Linux platforms = 10
`.tar.gz` files), verifies each one (export set and a clean-room check with no liblbug on
the machine). The publish job then checks that a `ci.yml` run on `main` for the tagged commit
succeeded, writes a `SHA256SUMS` file and creates the GitHub Release with `gh release create`,
using the notes from the matching `CHANGELOG.md` section. It fails when the section is missing
or empty. Tags with a `-` (for example `v0.9.0-rc.1`) become pre-releases.

### When a release does not appear

Nothing is published unless all ten builds succeed. If one fails or is cancelled (for example
GitHub has no runner for it), the publish job fails. Open the run and select **Re-run failed
jobs**, or run `gh run rerun <run-id> --failed`. The artifacts of the successful builds are used
again. The same command repeats a publish job that failed, for example because CI was not green
yet.

GitHub allows a re-run only up to 30 days after the first run. This applies to every kind of
re-run. After that, make a new patch release. Do not move the tag.

The publish job treats an existing release as follows:

- **Draft**: it uploads all files again and publishes the draft. This applies to **any** draft
  for the tag, also one that you made by hand. A draft for a tag with `-` becomes a pre-release.
- **Published** (for example created by hand): it adds only the missing files. It never replaces
  a file. `SHA256SUMS` describes the files that are attached.
- **Published, but its `SHA256SUMS` does not match** the attached files, or it has an unknown
  `.tar.gz` file: the job fails. Repair the release by hand.

GitHub rejects release notes longer than 125000 characters. The workflow cuts the notes
below 120000 characters at a line boundary and adds a link to `CHANGELOG.md` at the tag.

```bash
gh run watch
gh release view vX.Y.Z
```

## 6. Publish the extension mirror

`crazy-goat/ladybug-ext` is the PIE package. The release workflow does not update it. You publish
it from your computer. You need `gh` with write access to that repository.

Do these steps after the GitHub Release exists:

1. Make sure that your checkout has no uncommitted or untracked files.
2. Switch to the tag:

   ```bash
   git fetch --tags
   git switch --detach vX.Y.Z
   ```

3. Publish the mirror:

   ```bash
   make mirror-ext PUSH=vX.Y.Z
   ```

4. Return to the default branch with `git switch <default-branch>`.

The script stops if `HEAD` is not the commit of the tag. It also stops if the tag does not agree
with `PHP_LADYBUG_VERSION` in `ext/php_ladybug.h`.

Step 2 runs the script of the tag. Thus, these rules apply only to releases tagged after v0.7.0.
An older script does not have these checks.

The script pushes `main` and the tag atomically. You can run it again after a failure:

- **The mirror does not have the tag**: the script publishes it.
- **The mirror has the tag with the same content**: the script reports that there is nothing to do.
- **The mirror has the tag with different content**: the script stops. A published tag never moves.
  Make a new patch release.

If the mirror has a tag with a higher version, the script pushes only the new tag. `main` stays on
the content of the newer release.

## 7. Close the milestone

```bash
gh api -X PATCH repos/{owner}/{repo}/milestones/<number> -f state=closed
```

Make sure the next milestone `vX.Y.(Z+1)` (or the next minor) exists.

## 8. After the release

- Check that install instructions work with the new version (Packagist, Go proxy, ...).
- If something is wrong, do not move the tag. Fix forward with a patch release.

## Checklist

- [ ] Milestone has no open issues, CI is green
- [ ] CHANGELOG section `[X.Y.Z] - date` written, `[Unreleased]` is empty
- [ ] Release PR merged
- [ ] Test suite, `make ext-asan` and `make test-asan` passed on a Mac
- [ ] Annotated tag `vX.Y.Z` pushed
- [ ] GitHub Release exists with the CHANGELOG notes
- [ ] `ladybug-ext` mirror published with `make mirror-ext PUSH=vX.Y.Z`
- [ ] Milestone closed, next milestone exists
