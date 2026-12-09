# HelpHub tools

Five tools that produce and check a release's HelpHub version pages: preview,
credits, draft, check, push. Run in that order, they mirror the backport
pipeline in [the private toolkit](https://github.com/WordPress/private-security-utils):
scope, generate, validate, then a human edits and publishes. Four more check
live credits, keep the versions index current, and draft the published reply.

`push-helphub-drafts.php` is the only tool in this repository that writes to a
live public site. It cannot publish. It creates and edits drafts, and with
`--published` it corrects the content of live version pages you name.

## Without the manifest

Three tools need no manifest, checkout, or credential. They read only public
pages, so anyone on the Documentation team can run them:

- `check-helphub-index.php`: is every published version page in the index?
- `draft-helphub-index-rows.php`: draft the index rows that are missing.
- `draft-helphub-published-reply.php`: draft the Slack reply once pages are live.

The other tools read the manifest, which comes from the private toolkit (see below).

## Where the manifest comes from

The private toolkit's `export-helphub-manifest` reads the release scope and the
security checkout and writes `helphub-manifest-<release>.json`: the release,
each target branch line with its backport branch, commit, and base, the fixes
that reached each line, the authored credit lines, and the advisory for each
fix. It carries embargoed content before a release and is never committed
anywhere.

The tools that read a checkout refuse a branch whose tip differs from the
commit the manifest records. Fetch the checkout or regenerate the manifest
before retrying. A target the export could not resolve is `null`, and its file
list stays unverified.

Credits and advisories are authored in the private scope. Export again after
editing them.

## Scoping HelpHub version pages

On a release touching two dozen branches, the first question is which pages it
needs. Until this existed that list was typed by hand into the generator's
`--versions`, which is the same hand-transcription these tools exist to remove.

```sh
php helphub/preview-helphub-version-pages.php \
  --release=7.0.3 \
  --manifest=/path/to/helphub-manifest-7.0.3.json \
  --checkout=/path/to/wordpress-develop-security
```

```
  branch  would be     last tag     fixes  files   credits to write
  7.0     7.0.3        7.0.2        9      11      1066, 1231, 1242, ...
  6.9     6.9.6        6.9.5        9      11      1066, 1231, 1242, ...
  6.8     6.8.7        6.8.6        7      8       1066, 1231, 1245, ...
```

The version each branch would publish is read from its own `$wp_version`. A
branch still on its last release publishes the next patch number; one already
bumped to an alpha publishes the version that alpha names.
The derived version is checked against the line's newest public tag; a
mismatch, missing tag, or failed read is Unverified.
`--release-remote=<url>` overrides the default
`https://github.com/WordPress/wordpress-develop.git` remote.

It then prints the `--versions` argument for the generator. **Trim it to the
versions the release actually publishes.** Receiving a backport is not the same
as shipping a release: the July 2026 wave prepared sixteen branches and
published three, and only the release manager knows which.

### After the release

Run `check-helphub-credits.php` without a credential (see
[Checking live credits](#checking-live-credits)). It infers the release wave
from the live lead page and checks each manifest branch against it. A branch
with no page in that wave is reported unreadable. This preview can't do that
check, because a tagged branch already reads as its next version.

## Drafting HelpHub version pages

The documented process for these pages is to duplicate the previous release's
page and edit it. That is what produces the errors: a typo entered once and
copied onto all 23 pages of a wave, a credit corrected on one page and not its
siblings, a file list carried over from the release before.

This writes the drafts instead, so those errors cannot occur.

```sh
php helphub/draft-helphub-version-pages.php \
  --release=7.0.3 \
  --manifest=/path/to/helphub-manifest-7.0.3.json \
  --checkout=/path/to/wordpress-develop-security \
  --versions=7.0.3,6.9.6,6.8.7 \
  --date=2026-08-06 \
  --out=/path/to/drafts
```

Review each draft, then paste it into the HelpHub editor. The tool writes files
and nothing else—publishing stays a human action.

`--versions` names what actually shipped, and is an argument rather than a
derivation. A branch that received the backport did not necessarily ship a
release: the July 2026 wave prepared sixteen branches and released three.

Use `--security-issues=N` to check the release lead's announced issue count.
`N` must be a positive integer. A mismatch exits 2 before writing any page.
Add missing issues in the source scope, then export the manifest again.

Repeat `--note=<text>` to append escaped non-fix bullets after credits on every draft (or only on the versions named by an optional version prefix) without changing vulnerability counts or courtesy text.
Empty or duplicate notes are refused.
Prefix a note with `<X.Y.Z,X.Y.Z,...>:` to put it only on those versions' pages; a version outside `--versions` exits 2.
Text before the first colon that is not a version list, such as `Note:`, is plain note text.
A note that begins like a version list and a colon, such as `8.4: ...`, is read as scoped; rephrase it, for example `PHP 8.4: ...`.

```sh
php helphub/draft-helphub-version-pages.php \
  --release=99.8.7 --manifest=example-manifest.json --checkout=example-checkout \
  --versions=99.8.7,99.7.8 --date=2000-01-01 --out=example-drafts \
  --note="An update to the example widget library."
```

Scoped to two versions:

```sh
  --note="99.8.7,99.7.8:An update to the example widget library."
```

### Issues

Manifest format 1 accepts an optional `issues` object alongside `credits` and
`advisories`. Use it when fixes share an issue or one fix closes several issues.

```json
"issues": {
  "91001": ["example/repo#1"],
  "91002": ["example/repo#1", "example/repo#2"]
}
```

Keys follow the same fix-number rules as `credits` and `advisories`.
When present, `issues` must name every fix and no unknown fixes.
Each value is a non-empty list of unique `owner/repo#N` references.
Owner and repository names allow ASCII letters, digits, underscores, periods,
and hyphens. Issue numbers are positive integers without leading zeros.
References are compared exactly and never fetched.

Fixes sharing issues form one entry, including transitive joins.
The first fix in manifest order leads the entry.
A joined fix must have no `credits` value; the lead's credit line covers both.
Each page gets one bullet per reaching entry, using all member fixes' targets.
Missing credits name lead fixes. Counts follow distinct issues across reaching
entries; the total counts distinct issues across every entry.
Without `issues`, each fix remains one entry with one issue, preserving existing output.
`draft-helphub-credits` drafts each entry from its lead fix's advisory. When a joined fix adds an issue the lead does not close, it leaves a FILL IN and exits 2.

### Credit lines

Each entry needs one authored credit line in the manifest's `credits` block, keyed
by fix number and used verbatim:

```json
"credits": {
  "1314": "A login XSS leading to remote code execution reported by <a href=\"https://example.test\">Someone</a>"
}
```

A credit line is two halves joined:

```
A REST API batch-route confusion and SQL injection issue leading to Remote Code
Execution reported by Adam Kues at Assetnote / Searchlight Cyber
\_____________________ advisory summary ______________________/
                                          \____ attribution ____/
```

Draft the first half rather than retyping it. Record each fix's advisory in the
private toolkit’s scope, export the manifest, and run:

```sh
php helphub/draft-helphub-credits.php \
  --manifest=/path/to/helphub-manifest-7.0.3.json
```

```json
"advisories": {
  "1266": "GHSA-ff9f-jf42-662q"
}
```

It reads each advisory's summary and prints a `credits` block to paste into the
scope, with attribution left as a marker. On the published 7.0.2 page that summary is the
credit line word for word, so retyping it only creates a chance to get a correct
sentence wrong. Draft advisories are readable before publication, so this works
during an embargo.

It prints rather than edits. A tool that rewrites a release's own scope file
mid-release is a bad trade for the typing it saves.

**The attribution stays human.** Both 7.0.2 advisories carry an empty `credits`
array, because reporters arrive through HackerOne and are not GitHub users. No
field records whether researchers worked as a team or found an issue
independently, and getting that wrong misrepresents them. A fix with no authored
credit produces a visible `FILL IN` marker and a non-zero exit, never a guess and
never silence.

## Putting drafts into HelpHub

Every other tool here is read-only. This one writes, so it is the narrowest
thing that does the job.

```sh
export HELPHUB_APP_PASSWORD='…'   # a wordpress.org application password
php helphub/push-helphub-drafts.php \
  --site=https://wordpress.org/documentation \
  --user=<wporg login> \
  --release=7.0.3 \
  --create --pages=/path/to/drafts \
  --only=7.0.3          # start with one, look at it, then drop --only
```

Nothing is written without `--execute`. The default is a dry run.

### What it cannot do

**It cannot publish.** The status it sends is a constant, not an option. There
is no flag, and no code path that sets any other value. A draft is not public:
the REST API refuses a non-public status to an unauthenticated caller and there
is no preview URL that works without a session.

**It cannot overwrite a reviewed page.** Creating refuses a version that already
has a page in any status. After a create it compares the slug that came back
against the one requested, because a page appearing between the check and the
write gets a suffixed slug rather than overwriting—and that duplicate would
otherwise be invisible to every later run.

**It cannot leak the credential.** The application password is read from the
environment, never accepted as an argument, and held in a static rather than
passed between functions, because PHP prints scalar arguments in stack traces.
Redirects are refused: PHP's stream wrapper follows them by default and
re-sends the `Authorization` header to whatever host the `Location` names.
`--site` must be https.

### Editing after the fact

```sh
php helphub/push-helphub-drafts.php \
  --site=… --user=… --release=7.0.3 \
  --replace='On August 6, 2026' --with='On August 13, 2026'
```

Targeted, not regenerated, because regenerating destroys whatever a reviewer
changed after the page was created. The anchor must appear exactly once per
page: zero matches means the page is not what you think it is, several means
the edit is ambiguous. Both fail rather than guess. Each page's status is
re-read immediately before writing, so a page published mid-run is left alone.

### Correcting a published page

```sh
php helphub/push-helphub-drafts.php \
  --site=… --user=… --release=7.0.3 \
  --published=7.0.3,6.9.4 --only=7.0.3 \
  --replace="$(cat 7.0.3.files.old)" --with="$(cat 7.0.3.files.new)"
```

A page can go live before a mistake on it is found. `--published` is the only
way to edit one, and it is opt-in per version: it looks up each named version
by slug and refuses a page that is missing, duplicated, or not published. A
version left off the list is never read or written, and `--only` must name one
on the list; it is required when the list has more than one version. The
anchor rules are the same as for drafts, and an empty `--with` is refused, so a
missing input file cannot delete text from a live page.

The dry run prints the lines the replacement removes and adds. With
`--execute`, the page is re-read just before writing and left alone if its
status or content changed. The write sends content only, never a status, so
the page stays published. The page is then read back and must hold exactly the
new body; a write that reads back differently exits 3. Write the new text in
the markup WordPress saves (`<br>`, block comments without spaces in their
JSON), or the read-back fails. To confirm by hand, dry-run the reverse edit (swap `--replace` and
`--with`): it should match once, while the forward edit should now find no
anchor.

## Drafting the published reply

```sh
php helphub/draft-helphub-published-reply.php --versions=7.0.3,6.9.4
php helphub/draft-helphub-published-reply.php --pages=/path/to/drafts --title='Phase 2 HelpHub pages are published'
```

Once pages are live, this prints the Slack reply that says so: one line, each
version linked to its page, newest first. With no credential, it asks the
public REST API for the versions' published pages, then fetches each page the
way a reader would, refusing redirects. It drafts the reply only when every
version has exactly one published page at its expected address that returns
200. Otherwise it prints nothing to standard output, names each page that is
not live on standard error, and exits 2; run it again in a minute. It stops
at the first page that does not answer. A bad version, title or pages directory
also exits 2, as do more than 50 versions; an unknown option or a failed lookup
exits 1. It never posts anywhere.

## Checking live credits

Drafting and checking pages happens before a release ships. Once it does, a
human can still hand-edit a live page, and the 7.1.1 news post once credited
fix #1294 to a different reporter than all 25 HelpHub pages did—nothing
compared the two. This checks a release's published (and, with a credential,
drafted) version pages against the manifest's authored credits.

```sh
php helphub/check-helphub-credits.php \
  --release=7.0.3 \
  --manifest=/path/to/helphub-manifest-7.0.3.json
```

Run it right before publishing, against drafts, with `--user` and
`HELPHUB_APP_PASSWORD` set so it can read them. Run it again after, without a
credential, against what actually went live. Each version's credit lines are
compared as a set of plain text, not an ordered list, so reordering a page's
bullets is not a mismatch. A manifest credit still carrying a `FILL IN` marker is
always a mismatch, on every page it reaches, because there is nothing to
verify it against.

If the pages were drafted with `--note`, pass the same `--note=<text>` values here.
Each note is then expected once on every page, or only on the versions named by an optional prefix, like a credit line.
A note given as `<X.Y.Z,...>:<text>` is expected only on those versions' pages, and a version on a branch that is not a manifest target, or that resolved to a different version, exits 2.
A version on a target line the run never reached is not refused: that page shows as MISSING or UNREADABLE, and under `--only` nothing is reported for it.

Without a credential, a branch the release wave should have reached but this
run cannot find is reported unreadable, never missing and never a pass—it
might be a draft nobody can see yet.

A mismatch this tool finds is fixed by a human: push-helphub-drafts.php's
`--replace` for a draft, `--replace` with `--published` for a live page. A live-page writer was
deliberately left out of this credits checker until bullets can be located by exact
source span rather than a positional or search-string lookup.

Add `--news-post=<URL or file>` to check reporter names and GHSA IDs in a news
post against the required `--release` and `--manifest`. Supply an HTML/plain-text
file or an `https://wordpress.org/news/...` URL. This mode makes no HelpHub
requests, needs no credentials, and refuses `--only` and `--user`. Reporters are
searched only within the security section; a missing section makes every
reporter MISSING. GHSA IDs are searched across the whole post. Exit codes match
HelpHub mode: findings and manifest/validation errors exit 2; usage and runtime
read failures exit 1. Within a security section, manifest credits without “reported by”
are UNCHECKED; null advisories are skipped. Neither fails the check.
Each security-section bullet must name a manifest reporter, and no reporter may
have more bullets than manifest credits. An unmatched bullet, including one
without "reported by", is UNMATCHED and exits 2. This cannot detect a stale bullet
that replaces a current one for the same reporter, so a human still reads the bullets.

With `--news-post`, repeat `--note=<text>` to recognize each non-fix security bullet as NOTE once, using normalized, case-insensitive matching.
An absent note is MISSING and exits 2.
Here the news post is one page, so a version prefix is stripped, scoped copies of the same text count once, and a mistyped prefix exits 2.

```sh
php helphub/check-helphub-credits.php \
  --release=99.8.7 --manifest=example-manifest.json --news-post=example-post.html \
  --note="An update to the example widget library."
```

## Checking HelpHub version pages

Every release gets a "WordPress Version" page on wordpress.org, created by
duplicating the previous release's page and editing it. A security wave
produces one per supported branch—23 of them in March 2026—all drafted on
release day. Duplication is what produces the errors this tool looks for.

```sh
php helphub/check-helphub-version-pages.php \
  --release=7.0.3 \
  --manifest=/path/to/helphub-manifest-7.0.3.json \
  --checkout=/path/to/wordpress-develop-security \
  --pages=/path/to/pages
```

Or read the current HelpHub bodies:

```sh
php helphub/check-helphub-version-pages.php \
  --release=7.0.3 \
  --manifest=/path/to/helphub-manifest-7.0.3.json \
  --checkout=/path/to/wordpress-develop-security \
  --live --site=https://wordpress.org/documentation --user=<login>
```

- `--live` reads each target page's raw body in any status using `HELPHUB_APP_PASSWORD`; it sends GET requests only, through `helphub_get()`, with its own user agent. A rejected credential (HTTP 401 or 403) exits 2.
- A target branch's page version is its next patch. Once `refs/tags/<release>` exists in the checkout, the release has landed and it is the branch's current version instead.
- The package check compares the published package section with the branch's changed `@wordpress/*` pins.

`--pages` is a directory of page bodies, one file per version, named for the
version it documents: `7.0.3.txt`, `6.9.6.txt`. Either shape works. Paste a
draft out of the HelpHub editor, or save the published body:

```sh
curl -s "https://wordpress.org/documentation/wp-json/wp/v2/wordpress-versions?slug=version-7-0-2" \
  | php -r 'echo json_decode(stream_get_contents(STDIN), true)[0]["content"]["rendered"];' \
  > pages/7.0.2.txt
```

Exit codes match the rest of this repository: `0` clean, `1` operational
failure, `2` needs human attention.

### What it checks

1. **Credit lines shared across the release are identical everywhere.** Two
   pages carrying near-identical credit lines is a correction that reached one
   page and not the others.
2. **No branch has two pages, and no page is a stray.** A manifest target is a
   branch that received the backport, which is not the same as a branch that
   shipped a release: the July 2026 wave prepared sixteen branches and released
   three. So a target with no page is reported as unverified, not as a defect.
   It still reaches you—a page nobody created is silence rather than an
   error—but it is stated as something the check could not confirm.
3. **Each page's revised-file list matches what that release shipped.** The tool
   diffs the previous release tag against the recorded backport branch head.
   This includes non-security commits made directly on the release branch after
   the previous release. It names the tag `X.Y.0` for an `X.Y.1` page, and it
   refuses a branch that predates that tag. A directory path still matches
   nothing and surfaces here too.

   The branch is the source, not the fixes' pinned references, because a fix
   does not keep the same shape on every branch. On 4.7 the Quick Edit fix lives
   in `src/wp-admin/js/inline-edit-post.js` where trunk has
   `src/js/_enqueues/admin/inline-edit-post.js`, and comparing against the
   trunk-side reference reports that one file as both missing and unexpected.

   **Fetch the checkout before running.** A stale backport branch produces a
   confidently wrong file list. The output names the branch and commit used.
   A different tip is refused.

   The previous release tag must also exist in the checkout. If it is missing,
   draft stops, check and preview mark the page unverified, and each prints this command:

   ```sh
   git -C <checkout> fetch https://github.com/WordPress/wordpress-develop refs/tags/<tag>:refs/tags/<tag>
   ```

   The tools never fetch the tag themselves.

4. **Each package section matches what that release shipped.** The tool compares
   changed production `@wordpress/*` pins using the same branch and base as the
   draft generator, including a verified "No package was revised." result.

5. **Repeated words, known misspellings, and copied-forward facts.** Checks 1
   to 4 compare pages against each other or against the release, so all four
   are blind to a mistake copied identically everywhere. "overridding" reached all 23 March
   2026 pages and is still published; "this is is not" is live on 6.9.3. This is
   the only check that sees a consistent error.

   It also flags a page whose opening sentence names another version, and a
   "features N security fixes" count that differs from the page's own credit
   lines. A page copied from the previous release keeps both: on 7.1.3, 24 pages
   said "one security fix" and two named the version before.

6. **Links resolve.** Opt-in with `--check-links`, because everything else here
   is offline and deterministic, and release day is the wrong time to find out a
   checker needs the network. A link that cannot be reached at all is reported
   as unresolved, not broken: a network problem is not evidence a link is dead.

### What it does not check

Check 5 is a curated list, not a spellchecker. A dictionary would flag every
function name, path, and researcher's name in this prose, and this repository
takes no external dependencies. Anything that gets through belongs on the list
in `check-helphub-version-pages-lib.php` afterwards.

Use `--pages` for saved bodies or authenticated `--live` reads for current
draft, pending, private, future, and published bodies.

Nothing here writes to wordpress.org. `--live` loads the shared REST library, but the check calls only its GET wrapper, `helphub_get()`, which fixes the method to GET.

A generated page cannot carry a copy-propagated defect at all, which is a better
answer than detecting one. Prefer drafting over checking where you can.

## Keeping the versions index current

Two articles list every WordPress release ever shipped:

| Page | Post id | Covers |
|---|---|---|
| `/documentation/article/wordpress-versions/` | 14146007 | 5.0 onward |
| `/documentation/article/wordpress-versions-0-7-to-4-9/` | 16367941 | 0.7–4.9 |

They are the `articles` post type, not `helphub_version`, and nothing in the
release process updated them. On 2026-08-12 they were 74 rows behind, spanning
four security waves, and had been wrong in both directions for years.

Both tools here are read-only. Neither takes a credential and neither writes
anywhere. An editor pastes the rows, which is a minute per table.

### Check the index

Run this during a release, after the version pages are published and verified
and before the news post goes out.

```sh
php helphub/check-helphub-index.php --release=7.0.4
```

It exits non-zero only when a page from this wave is missing. Older drift and
rows pointing at pages that were never published are printed, because a check
scoped to one wave is exactly how the 74 stayed invisible—each wave looked fine
on its own day. They do not fail the run, because forty orphaned rows inherited
from years of history would make it red on every release forever, and a gate
that is always red is a gate nobody reads.

A wave is found from the lead page's courtesy block or its security credits.
A major release (`--release=7.2`) has neither, and is a wave of one page: its
version says so, because backports always ship as X.Y.Z releases. A minor
release with no credits still exits 2 rather than guess.

To reconcile the whole history instead, which fails on any finding:

```sh
php helphub/check-helphub-index.php --audit
```

### Generate the rows

```sh
php helphub/draft-helphub-index-rows.php --release=7.0.4 > rows.html
```

Every field comes from an authoritative source: the version from the published
page's slug, the date from that page's own opening sentence, the changelog from
its URL, and the announcement from a news post verified to name the version. The
DB version is left blank, matching every row added since 2026.

A field that cannot be verified is left blank with a note on stderr. A blank
cell is wrong in a way a reader can see; a wrong link is not.

### Paste them

Open the article, click the table, and choose **Edit as HTML** on that block
rather than the whole post, so a mistake is scoped to one table. Rows go
directly under the header row: every table is newest first.

Two rows sort mid-table rather than at the top (`4.2.26.2`, `3.9.36.2`), and
`1.6` has no table at all.

## Requirements

PHP 8.1 or later and git. `draft-helphub-credits.php` also needs an authenticated
`gh`. Push and authenticated reads need `HELPHUB_APP_PASSWORD` and `--user`.
HTTP reads and writes require `allow_url_fopen` on.

## Tests

```sh
php tests/helphub-tests.php
```

Offline: no network, no git, no subprocesses, no disk fixtures.

## License

Free software, like WordPress: GNU General Public License version 2 or (at your option) any later version. See [LICENSE](LICENSE).
