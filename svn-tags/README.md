# svn-tags

Generates or verifies WordPress release tag commands using the version on each SVN branch, and prepares the post-release version bump. Dry-run by construction: it never runs `svn cp` or `svn commit`.

## Usage

```sh
php svn-tags.php --generate --branches=6.5,6.4,6.3
php svn-tags.php --generate --branch-start=6.5 --branch-end=6.3
php svn-tags.php --verify --branches=6.5,6.4,6.3 --file=commands.txt
php svn-tags.php --verify < commands.txt
php svn-tags.php --audit --branches=6.5,6.4,6.3 --file=commands.txt
php svn-tags.php --audit --branch-start=6.5 --branch-end=6.3 --file=commands.txt
php svn-tags.php --audit < commands.txt
php svn-tags.php --audit --branch-start=6.5 --branch-end=6.3 --tags=6.5.12,6.4.9,6.3.8
php svn-tags.php --post-bump --branches=7.1 > post-bump.diff
```

Options: `--branches=X.Y,...`, `--file=path` (verify or audit), `--svn=URL` (default `https://develop.svn.wordpress.org`), and `--min-age=60s`. Durations accept whole seconds or a number with `s`, `m`, or `h`.

`--branch-start=X.Y --branch-end=X.Y` replaces `--branches` with every branch in between, inclusive and in start-to-end order. Ranges follow WordPress numbering, so `5.1` to `4.8` expands to `5.1,5.0,4.9,4.8`. Both bounds are required, `Y` must be a single digit, and ranges cannot be combined with `--branches`.

Generation requires branches and preserves their order. Verification reads stdin unless `--file` is given. Blank lines and lines starting with `#` are ignored.

Each input line must be `svn cp <branch> <tag> -m "<message>"`. Paths accept the configured repository URL or `^/`:

```sh
svn cp https://develop.svn.wordpress.org/branches/6.5 https://develop.svn.wordpress.org/tags/6.5.12 -m "Tag 6.5.12"
svn cp ^/branches/6.4 ^/tags/6.4.9 -m "Tagging WordPress 6.4.9."
```

Messages accept `Tag VERSION` and `Tagging WordPress VERSION`, each with an optional trailing period. Single or double quotes are accepted. Extra options and shell commands are rejected.

Generation and verification print a table to stderr: branch, exact version read, proposed tag, whether it exists, last revision, age in seconds, and verdict. Verification also reports each line's message form. Mixed forms are a finding; the example above would need consistent wording to pass.

Commands reach stdout only when the entire list passes. Generation uses `Tag VERSION`; verification rebuilds every accepted command with the checked absolute URLs and its original message. Findings and tool errors suppress all commands.

Exit 0 when all checks pass. Exit 2 for findings, including mixed message forms. Exit 1 for malformed input, an unreadable file, or a tool failure.

## How it works

- Reads `branches/X.Y/src/wp-includes/version.php` with `svn cat`, without executing PHP. The branch is the source of truth.
- Strips one final `-src` and requires `X.Y` or `X.Y.Z` belonging to that branch. Alpha, beta, RC, and revision suffixes fail.
- Reads the proposed tag with `svn info`. An existing tag fails because copying into it could nest the branch inside the tag.
- Treats only SVN path-not-found errors as absence. Authentication, connection, and server errors fail the tool.
- Reads `svn log --xml -q -l 1` for each branch and parses its revision and date with SimpleXML. Its last revision must be at least 60 seconds old by default, in both modes.
- Verification compares each destination with the branch version, checks messages, and rejects duplicate branches or tags. With `--branches`, it names missing and extra branches.

An unbumped version prevents generation of a tag name; its existence cell shows `-`. Branch checks still report the version and last commit. List-wide findings appear below the table.

These are point-in-time checks, not a repository lock. Branches or tags can change after checking. Rerun immediately before tagging; only the operator runs the copy commands. Relative `^/` paths are interpreted against `--svn` during verification and printed as absolute URLs, independent of the operator's working copy.

## Audit

After tagging, `--audit` reads the same command list from stdin or `--file`, with the same blank-line, comment, and path handling.

Without the command list, pass `--tags=X.Y.Z,...` instead. Each tag's branch is its `X.Y`. With no command message to match, the audit checks the landed message's form and flags mixed forms.

- Requires each tag to exist with no changes after creation.
- Requires the creation revision to add exactly one path: the expected tag, copied from the expected branch at a numeric revision.
- Compares the landed message, after trimming trailing whitespace, with the command message exactly.
- Reads the tag's `version.php` and requires its release version to match the tag.
- Checks branch history at the copy revision: the branch's last change must be the version bump.
- Reports message forms, mixed forms, duplicate branches and tags, and missing or extra branches against an optional branch list or range.

The stderr table shows branch, tag, creation revision, copy source, bump revision, version read, and verdict. Unknown cells show `-`. Findings follow the table.

Audit also validates any post-release bump's next patch version, alpha revision, required JSON version updates, and absence of unrelated edits. The `Post bump` column shows its revision, `none` when the first branch change is absent or leaves `version.php` untouched, or `-` without a copy source.

Stdout always stays empty. The exit codes above also apply to audit: 0 for success, 2 for findings, and 1 for input or tool errors.

## Post-release bump

After the tag exists, `--post-bump` prepares the version bump of one branch as a patch. For example, after 7.1.5 ships, branch 7.1 moves from `7.1.5-src` to `7.1.6-alpha-65605-src`.

The number in the version must be the revision of the bump commit itself. The tool reads the newest revision of the whole repository and adds one. If another commit lands first, the patch is out of date and you need a new one. For this reason the mode accepts exactly one branch.

1. Run `php svn-tags.php --post-bump --branches=7.1 > post-bump.diff`.
2. Put `post-bump.diff` in the root of a clean working copy of the branch.
3. Run the command line that the tool printed to stderr. It checks that you are in the correct branch, that the patch is the one from this run, and that the files have no local changes. It applies the patch and checks that the changes are exactly those of the patch. Then it reads the newest revision of the repository that gets the commit, and commits only if that is still the one used. About one second remains in which another commit can take the number, or longer if `svn commit` asks for a password.
   - If the line prints nothing, it changed no files. Make sure that you are in the correct branch, that `post-bump.diff` is from this run, and that the files have no local changes. Do not revert your own changes to get past this check.
   - If it applied the patch but committed nothing, run the printed `svn revert` line and start again with a new patch.
   - If the commit got a different revision, the version on the branch is wrong. Correct the number in `version.php` by hand in a new commit. The tool cannot make that patch.
4. Run the audit command that the tool printed. It has the full path to `svn-tags.php`, so you can run it from the working copy. If the branch changed after the tag was made, the tool prints a command that shows the revision of the bump instead.

The patch changes `$wp_version` in `src/wp-includes/version.php`, `version` in `composer.json` and `package.json`, and `version` and `packages[""].version` in `package-lock.json`. Spacing stays as it is. A JSON file that the branch does not have is skipped.

These are findings, and suppress the patch:

- The branch does not read `X.Y.Z-src`: the bump landed already, or the release bump did not.
- The branch reads `X.Y-src`. The first bump after a major release is not supported.
- The tag `X.Y.Z` does not exist. A bump before the tag would put the alpha version into the tag.
- A `version` field in a JSON file does not read `X.Y.Z`. This includes branches 6.7 and older, where `composer.json` has no `version` or `package-lock.json` has no `packages[""]`, and the audit needs these fields.

If the branch changed after the tag was made, the tool warns but still prints the patch. The audit looks only at the first change after the tag, so it cannot check the bump in that case.

A file that contains a carriage return is a tool error, because `svn patch` would read its lines differently.

The exit codes above also apply: 0 for a patch, 2 for findings, and 1 for input or tool errors.

## Modes

Choose exactly one of `--generate`, `--verify`, `--audit`, or `--post-bump`. Explicit `--min-age` is rejected with audit and post-bump because commit age does not apply.

## Requirements

PHP 8.1 or later with SimpleXML, the `svn` command in PATH, and `proc_open` enabled for live reads. No PHP packages, GitHub access, or `allow_url_fopen` are needed. SVN runs non-interactively with English diagnostics.

## Tests

```sh
php tests/svn-tags-tests.php
php -l svn-tags.php
php -d allow_url_fopen=0 -d disable_functions=exec,passthru,shell_exec,system,proc_open,popen tests/svn-tags-tests.php
```

Offline: no network, no SVN, no subprocesses. Fake SVN readers return command status, stdout, and stderr; a fixed clock makes commit-age checks deterministic.

## License

Free software, like WordPress: GNU General Public License version 2 or (at your option) any later version. See [LICENSE](LICENSE).
