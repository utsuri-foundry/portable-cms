# Full-history export capacity

[Normalized export and isolated restore](conventional-cms-export.md) preserves
all retained record revisions. Export v2 changes transport, not the meaning of
records, history, relationships or private media. It never silently prunes history.

The installation's [record-history policy](conventional-cms-content.md#bounded-record-history)
keeps 50 historical revisions per record by default, additional to current and
published heads. Administrators may choose 10–500; confirmed reductions use
resumable batches. Export includes only retained revisions and restore preserves
gaps in their original numbers. Settings shows the live retained total against
the measured 100,000-revision capacity and warns at 90%; retention does not replace
the other export bounds or an installation backup.

## Supported envelope

Capacity is the intersection of these independent limits, the installed profile's
field limits, and the qualified host budget. Counts alone cannot guarantee export
of arbitrarily large bodies or media libraries.

| Resource | Legacy v1 | Chunked v2 |
| --- | --- | --- |
| Records, including drafts, archives, terms and settings | 500 | 10,000 |
| All retained record revisions | 5,000 | 100,000 |
| Current relationship projections | 16,000 | 100,000 |
| Media records | 5,000 | 20,000 |
| Media derivatives | 20,000 | 80,000 |
| Private files: originals, derivatives and uploaded fonts | 25,032 and 8 GiB | 100,032 and 64 GiB |
| Serialized content | 32 MiB envelope | 512 MiB aggregate JSONL |
| One serialized row, including newline | envelope bound | 1 MiB |
| One chunk | not applicable | 2 MiB and 128 rows |
| Manifest | part of envelope | 1 MiB and 4,096 chunks in total |
| Nested revision body | depth 8, 1,000 items per container | depth 16, 5,000 items per container |

The legacy depth bound counts scalar leaves too. A localized rich-text link can
exceed it even on a small site. The source download checks every retained
revision, not only current content, and returns the explanatory private-package
422 page for rows accepted by v2 but not v1. Restoring the current words does
not remove historical revisions. Neither the v1 reader nor its meaning is widened;
malformed rows or bodies beyond both formats still fail validation. The private
v2 workflow retains the complete marked text and history without pruning.

Source admission separately caps the combined stored revision/media JSON columns
at 512 MiB and each stored revision body below 1 MiB, before decoding. Raw stored
JSON and normalized JSONL need not have identical sizes (for example, Unicode
escaping can differ); both source admission and serialized transport limits apply.

`ExportCapacity` owns v2 limits. `tools/contracts/check-export-package-schema.php`
checks the derived schema. PHP additionally enforces aggregate bytes/counts and
complete graph integrity. The v1 constants and interpretation remain unchanged.

These are installation-wide counts across all types and languages, not a budget
per visible list or published page. One ordinary save retains another full body,
not a diff. Drafts, archived records, terms and settings contribute even if they
never appear on the public website. The administrator's `/exports` page has a
native **Export and restore limits** disclosure, available without JavaScript
even before the first record exists. It uses the enforced PHP limits for both
paths; live usage notices are advisory, not permission to exceed a bound.

The private file inventory is bounded separately for each format: a legacy
envelope keeps 20,000 derivatives, 25,032 files and 8 GiB; a chunked package
admits four raster widths for each of its 20,000 media records, so 80,000
derivatives, 100,032 files and 64 GiB. Each blob is at most 128 MiB, except
prepared video, whose existing 256 MiB cap still obeys the narrower profile rule.
These ceilings are not a claim that a host copies 64 GiB in one invocation: files
are copied in bounded, checkpointed batches (see the measured budget below).

The website preview keeps its own measured bounds, which this package tier does
not widen: 2,000 selected records, 5,000 media records, 20,000 derivatives and
32,000 selected relationships. An installation above them can still be exported,
restored and imported, but its preview preflight refuses until the preview tier
is measured for it.

Preview accepts 2,000 selected records and 4 MiB serialized frozen input with
250,000 validation nodes. Artifact/search validation accepts 8 MiB/250,000 nodes.
Its pre-allocation check also caps raw current bodies plus ready-media text at
4 MiB before constructing the selected projection.
Ordinary form/profile validation remains 1 MiB/50,000 nodes; v1 export remains
32 MiB/500,000 nodes. Existing compiler caps still apply, including 40 MiB normal
artifact bytes, 10,000 routes, 20,000 artifact files and 200,000 search tokens.
The CMS preview inventory permits those 20,000 files plus `artifact.json`,
instead of imposing the older independent 2,000-file ceiling.
Profiles can hit these before the record cap. A safe capacity preflight refuses
an oversized current projection rather than queueing an impossible build.
That preflight includes aggregate ready-media text before allocating it, and
checks media, derivative and relationship counts before loading collections.
The release reader uses the same artifact-specific limit as the compiler.

## Resource budgets and measured limits

Every number below is one observed run on a developer laptop (20 threads, NVMe
behind full-disk encryption, MariaDB 11.4 with its default 128 MiB buffer pool,
PHP 8.3 with 256 MiB). They are pinned local observations, not hosting latency
promises. Each operator invocation ran in its own PHP process, as the CLI tools
do, with the default 120-second budget and 64 logical files per batch, and was
repeated until the operation completed.

### The chunked tier at its count limits

```sh
CMS_TEST_CAPACITY_ONLY=1 nix develop -c sh tests/php/run-mariadb-integration.sh
```

The `limit` fixture holds exactly 10,000 records (4,000 published projects and
6,000 taxonomy terms), 100,000 retained revisions (257,762,400 stored body bytes,
about 2.5 KiB each), 100,000 current and published relationship projections and
20,000 media records with four widths each: 80,000 derivatives and 100,000 small
generated files (756 MB). It proves export, restore and normalized equivalence of
every row at every count limit, and that content import of that much current
content is refused before allocation. The `import` fixture (1,200 projects,
2,000 terms, 8,000 media records) proves a content import near its plan bound.

| Operation | Invocations | Total | Slowest | Peak PHP | Peak resident |
| --- | --- | --- | --- | --- | --- |
| Export: capture and packaging, `limit` | 13 | 1,516 s | 120 s | 170 MiB | 216 MiB |
| Restore dry run, `limit` | 1 | 30 s | 30 s | 170 MiB | 216 MiB |
| Restore apply, `limit`, then a replay | 14 | 1,574 s | 120 s | 170 MiB | 216 MiB |
| Content import refused before allocation, `limit` | 1 | 5 s | 5 s | 72 MiB | 119 MiB |
| Export, `import` | 4 | 471 s | 120 s | 75 MiB | 123 MiB |
| Restore apply, `import` | 6 | 469 s | 120 s | 73 MiB | 123 MiB |
| Content import, `import`: eight reviews and eight applies | 16 | 306 s | 44 s | 222 MiB | 275 MiB |

The package at every count limit holds 361 MB of chunks (below the 512 MiB
transport bound) and a 202 KB manifest beside its blobs. Capture took 49 s:
7.6 s of admission queries, 29.5 s reading 100,000 revisions in index order
(random reads through MariaDB's default 128 MiB buffer pool), 5.8 s of graph
validation and the rest for the other collections. A completed replay took 34 s.

Capture is one repeatable-read transaction and cannot be split. The invocation
that commits a restore validates the whole package, checks every file's presence
and writes every row in one transaction: 107 s here, and it always starts with a
whole budget (see restore below). Each of these two transactions is bounded by
the package limits rather than by the invocation's budget: capture starts the
export, a commit starts at the beginning of an invocation, and each runs to
completion within ten minutes instead of failing at the 120-second deadline and
starting over. On a host two to three times slower they make their invocations
last a few minutes; every other invocation resumes within its budget.

### A site with about 6,000 images

The `site` fixture is shaped like a real photo-heavy site: 695 projects with
galleries, 1,001 tags, six revisions per project and two per tag (1,696 records,
6,172 revisions, 11.3 MiB of stored bodies), and 5,891 photographic JPEG
originals in four sizes from 1600 by 1067 (about 400 KB) to 4000 by 2667 (about
3.6 MB), averaging 0.83 MiB, with their 21,796 WebP widths: 27,687 files and
9.2 GB in all.

```sh
CMS_TEST_CAPACITY_ONLY=1 CMS_TEST_CAPACITY_SHAPES=site nix develop -c sh tests/php/run-mariadb-integration.sh
```

| Operation | Invocations | Total | Slowest | Peak PHP | Peak resident |
| --- | --- | --- | --- | --- | --- |
| Export: capture and packaging | 7 | 818 s | 120 s | 56 MiB | 110 MiB |
| Restore dry run | 1 | 2 s | 2 s | 56 MiB | 105 MiB |
| Restore apply, including the 89 s commit | 7 | 809 s | 120 s | 56 MiB | 110 MiB |
| Content import: six reviews and six applies | 12 | 449 s | 84 s | 142 MiB | 195 MiB |

The package holds 174 chunks (30.3 MB) and a 22 KB manifest beside its 9.2 GB of
blobs. Content import planned 8.5 MiB of current content in 3 to 13 seconds and
transferred 1,024 originals per apply in 66 to 84 seconds.

Copying is bound by one `fsync` per file (about 12 ms on the measuring disk),
then by bytes: a library moves at roughly 3,500 to 9,600 files per 120-second
invocation. Plan for about two invocations per thousand typical images, per
copy. Each copy needs the library's bytes again in the account: source media,
package and destination, so about three times 9.2 GB for this site.

### The large-body tier

The required growth fixture keeps the previous tier: exactly 2,000 records and
20,000 full revisions with 433,775,706 raw historical body bytes, 3,989
relationships and three raster originals, Catalan/Spanish/English text including
emoji, rich text, typed blocks and composition. It proves capture against a
concurrent edit, interrupted staging, SQL rollback and recovery, and fresh
previews of a restored installation.

```sh
CMS_TEST_GROWTH_ONLY=1 nix develop -c sh tests/php/run-mariadb-integration.sh
```

One observed run with this tier's changes (before them, the same fixture took
62.71 s to capture, 54.32 s of it in the snapshot, and 36.90 s to commit):

| Phase | Elapsed | Peak PHP allocation |
| --- | --- | --- |
| Capture and first byte batch | 25.47 s | 34 MiB |
| Source snapshot transaction, included above | 19.28 s | included above |
| Resume private packaging | 6.52 s | 40 MiB |
| Complete semantic validation | 4.30 s | 34 MiB |
| Atomic destination commit | 22.44 s | 40 MiB |
| Destination transaction, included above | 22.42 s | included above |
| Fresh CMS preview and release-reader verification | 1.86 s | 100 MiB |
| Fresh draft-inclusive CMS preview, above 3,000 files | 2.61 s | 110 MiB |

### What made the tier fit

Higher count tiers are not qualified by simply changing constants. Before this
tier, keyset pages compared row constructors that MariaDB cannot use as an index
range, so each page scanned and sorted the whole collection and capturing
100,000 revisions alone exceeded three minutes. Pages now seek their range from
the previous key; a revision page holds at most 64 rows and 8 MiB of stored
bodies. The second full verification of packaging and restore resumes from its
own checkpoint instead of restarting in the completing invocation. Restore writes
multi-row statements, and validation keeps the last 1 MiB of reference targets
decoded. Content import reads originals' headers to plan, indexes relationships
once and transfers up to 1,024 originals per invocation. Only one revision body
is decoded at a time; identity indexes and current-revision offsets do not retain
body histories.

Qualify a host with PHP CLI memory of at least 256 MiB, invocations of 120
seconds, and room for one capture and one restore commit of up to ten minutes
each near the count limits.
Smaller packages may pass the reader's adaptive pre-allocation check on smaller
hosts; this does not qualify that host for the measured tier. Customer hosts need
no Node, Composer, shell execution, daemon or external service; a hosting control
panel can invoke the PHP CLI tool.

Check account quota and inodes, not only filesystem free space. Allow for source
history, the private package, destination copies/imports, previews and independent
backups. No universal disk promise follows from a record count. Preserve an
independent verified backup before migration.

### Preparing images after a content import

Content import transfers originals only. The destination's ordinary media worker
prepares each original's 960-pixel image (it is then ready) and afterwards the
480, 1600 and 2400 widths it is large enough for, as separate jobs, oldest first.
For this site that is 5,891 preparation jobs and 15,906 width jobs. Measured with
the real processor on this machine, a preparation job took 175 ms (median, 265 ms
mean, database and file commit included) and a width job about 0.36 s on
average; a shared host core is typically two to four times slower.

| Worker schedule | Every image ready | Every width |
| --- | --- | --- |
| Default Cron: every 5 minutes, `--max-jobs=3` (864 jobs a day) | about 7 days | about 25 days |
| Every 5 minutes, `--max-jobs=10` | about 2 days | about 8 days |
| Every minute, `--max-jobs=10 --max-seconds=50` | about 10 hours | about 1.5 days |
| Worker repeated from a shell until the queue is empty | 1 to 2 hours | 4 to 8 hours |

The job count, not processor time, bounds the Cron schedules. A CLI import sends
no web request, so on-demand wakes do not help it. Run the worker more often
while a large import's images are prepared. Images that are not ready are left
out of previews and block "Mark as ready" for records that select them, but each
file's pending line still promises minutes, and the Overview describes only the
newest job, not the size of the queue.

## Capacity, host capability and incomplete work

| Report or condition | Meaning and next action |
| --- | --- |
| A count, serialized byte, row or graph limit rejects | No export has been truncated. Use v2 if only the v1 envelope is too small; review the supported envelope if v2 also rejects. Do not prune history or raise constants to disguise the limit. |
| Insufficient available PHP memory | The count tier alone does not qualify the process. V1 restore needs free memory of at least `max(64 MiB, 16 × JSON file bytes)` before decoding, in addition to memory already in use. A 32 MiB file therefore needs at least 512 MiB **free**, not merely a 512 MiB configured limit. The source download also reserves row and metadata overhead. Use the qualified v2 workflow rather than disabling checks. |
| A required host capability is absent | This is not content capacity. For example, restore needs permitted private-filesystem `link()` for atomic no-replace commits, writable private storage and working database transactions. Qualify or change the host; a larger limit does not repair missing capability. |
| `packaging` or `preparing`, exit 2 | Work is incomplete and resumable, not failed content and not a completed backup/restore. Repeat the identical bounded intent as described below. |
| `blocked` or `rejected`, exit 1 | Investigate the safe reason first. Missing or changed chunks/blobs, profile incompatibility, occupied destinations and denied storage must not be retried blindly or treated as incomplete success. |

V2 checks available memory per bounded unit rather than multiplying the whole
history size by sixteen; the measured tier still requires the qualified
256 MiB CLI budget above. File preparation defaults to eight logical files per
invocation (configurable from one to 64), and checksum streaming uses 128 KiB
buffers. Final complete-inventory verification and the database commit are not
split into arbitrary unbounded work. Resource and time limits remain enforced.

Both formats exclude private media/font bytes from JSON. A portable package
must carry the referenced originals, derivatives and uploaded fonts, while
packaged fonts and executable renderers come from the independently verified
profile. Normalized migration excludes accounts, secrets, sessions, old audit
history, job recovery and release activation. Keep an independent verified
installation backup for disaster recovery; a content package is not its replacement.

## Limit ownership and drift checks

The table is a summary, not another configurable limit registry. Verify changes
against all of these sources together:

- [V1 PHP constants and validation](../../engine/src/cms/conventional/export/normalized-export-contract.php),
  [v1 schema](../../schemas/portable-cms-export-v1.schema.json) and the
  [source repository](../../engine/src/cms/conventional/export/maria-db-export-repository.php).
- [V2 capacity constants](../../engine/src/cms/conventional/export/export-capacity.php),
  [generated v2 schema](../../schemas/portable-cms-export-v2.schema.json) and its
  [drift check](../../tools/contracts/check-export-package-schema.php).
- [Keyset source queries](../../engine/src/cms/conventional/export/maria-db-export-rows.php)
  (index-range pages of up to 64 revisions and 8 MiB of bodies, with whole-collection
  admission checks, not a silent SQL truncation).
- [Available-memory qualification](../../engine/src/cms/conventional/export/export-memory.php),
  [file reader and bounded staging](../../engine/src/cms/conventional/restore/filesystem-restore-store.php)
  and [semantic restore/file inventory](../../engine/src/cms/conventional/restore/restore-plan.php).

The measured expansion from v1 to v2 and then to this tier is recorded above. Any
higher tier needs fresh measurements and acceptance;
this disclosure changes no runtime bounds or retention policy and makes no
unmeasured claim about how many years a client can keep editing.

## Capture and resume

The [portable handover operators](portable-handover.md) drive these same bounded
services to completion with one source command and one confirmed destination
invocation, within finite overall budgets. Their exact package/profile proof
does not expand any capacity below.

The native `/exports` page shows live record/history counts and an approaching
warning at 80% of v2 count, body-byte, row or current-body budgets. These are
advisory: capture independently checks one consistent snapshot. Raw SQL body
totals, including media text and derivative recipe JSON, exclude serialization overhead, so the writer may reject a serialized
byte cap earlier. Above legacy limits the page directs administrators to private
v2 capture instead of a doomed download; a crossing POST returns explanatory 422.
Legacy memory qualification additionally allows for collection rows, metadata
and derivative overhead before loading arrays. It may conservatively route a
smaller download to v2 when PHP has insufficient available memory; it never
omits metadata to make the legacy download fit.

Create a new owner-only empty directory outside the document root. Paths below
are illustrative, not hosting defaults:

```sh
php -d memory_limit=256M tools/conventional-export-package.php \
  --config=/account/private/cms.json \
  --public-root=/account/public_html \
  --output=/account/private/export-package \
  --administrator=admin@example.test \
  --maximum-files=64
```

Repeat the identical command until `packaged`. `packaging` exits 2 (incomplete),
`packaged` exits 0, rejection exits 1. Default eight logical files per invocation;
allowed range 1 to 64. Larger batches avoid repeating content validation for every
small file. Shared checksums are copied once and logical entries verify separately.

Capture reads metadata, all rows and the site-sequence high-water mark inside
one repeatable-read transaction. A concurrent ordinary edit can succeed without
entering that snapshot. The attributed audit commits before `capture.json` seals
the resumable intent. Failure before that seal needs a fresh empty output directory.
After sealing, retries validate the captured chunks, not newer source content.

Retain every captured original, derivative and uploaded font until completion.
CMS paths are immutable and owned media blocks record deletion. Do not prune
files out of band during packaging. Missing/changed source bytes reject; new
derivatives or substitute bytes are never silently adopted.

`capture.json`, `packaging-progress.json` and `packaging-verified.json` are
working files, not completion receipts. A checkpoint avoids rehashing the
prepared prefix on each small batch. New files verify individually; then the
full inventory verifies again in resumable steps (a library of thousands of
images does not fit one invocation), and at completion every blob must still be
present at its size before `export.json` commits atomically without replacement. Only that manifest with
its chunks and blobs is a portable complete package.

## Restore authority and recovery

The root manifest has `formatVersion: 2`, `metadata` and `collections`. Metadata
retains the v1 header, including `formatVersion: 1`, without hidden collections.
Each chunk descriptor contains only SHA-256, byte size and row count. Files live
at `chunks/<sha256>.jsonl` and `blobs/<sha256>`; no imported paths or credentials.

The installed reader automatically recognizes v1 and v2. Use the
[existing dry-run/apply commands](conventional-cms-export.md#isolated-restore-workflow)
with `php -d memory_limit=256M`. It validates every chunk, the entire identity/
reference graph, every historical body through ordinary content rules, matching
profile/locales and private inventory. No rows become authoritative before the
final empty-destination serializable transaction. A v2 dry run checks that every
blob is present at its exact size; it does not read a whole library. Apply
verifies each blob's checksum, type and geometry before copying it.

`preparing` exits 2 for either format. Repeat the confirmed intent until `restored`
(0); investigate `blocked` or rejection (1). V2 stage checkpoints skip prepared
prefixes but cannot authorize bytes: the whole destination inventory verifies
again before SQL, in resumable steps of its own (`verified.json` beside the
stage cursor), and every file must still be present at its size in the
invocation that commits. An invocation that finishes preparing commits only while
half its budget is left; otherwise it reports `preparing` and the next invocation
commits from the start of its budget, so a small package still completes in one
invocation and a large one's commit transaction never starts late. Once started,
the commit runs to completion within ten minutes rather than rolling back at the
invocation's deadline. A missing file rewinds progress and rejects that invocation;
a retry can recopy. Corrupt immutable files reject without replacement. Owned
partial copies recover. SQL failure rolls back all imported rows and retains the
matching journal and stage. Completed replay verifies (for v2, presence and size of every file, so a
replay stays within one invocation) and returns `already_restored`.

Restore imports no accounts, authentication, configuration or public activation.
Source URLs remain provenance, never destination authority. Create a fresh verified
preview using destination configuration; publishing remains separate. Do not remove
the journal or reuse partial destinations for another intent. Occupied-installation
import is a different workflow. V1 packages retain their established meaning.

## Required proof

`tests/php/chunked-export-test.php` covers hostile/missing inventories, traversal,
symlinks, changed chunks, cross-chunk duplicates/references, count/row/aggregate
limits, deadlines, memory refusal and untrusted progress. The large integration
proves complete normalized equivalence, live-source consistency, interrupted
staging, SQL rollback/recovery, idempotency and a fresh destination preview. The
same large fixture also builds a draft-inclusive CMS preview above 3,000 files,
and passes the published preview through the ordinary release reader.
`tests/php/site-capacity-test.php` checks the tier's bounds with generated rows:
the legacy constants, derivative bounds per format, chunk and manifest room and
file cursors. `tests/php/site-capacity-integration.php` (the capacity lane above,
behind `CMS_TEST_CAPACITY_ONLY` so ordinary lanes stay fast) drives every operator
invocation in its own process at the count limits and near the import bound, and
with `CMS_TEST_CAPACITY_SHAPES=site` measures the site with about 6,000 images.
The full gate always runs it with isolated databases and fictional content. The
bundle ships both schemas and the same PHP code. This is not real-host throughput
acceptance or a deployment.
